<?php

use App\Enums\WorkspaceRole;
use App\Jobs\ExportLeadConversations;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Contacts\LeadConversationExport;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('exports only local messages for applied lead filters and the optional message period', function () {
    Http::preventStrayRequests();
    Queue::fake();
    $owner = User::factory()->create()->fresh();
    $workspace = Workspace::findOrFail($owner->current_workspace_id);
    $workspace->update(['timezone' => 'America/Sao_Paulo']);
    $connection = UazapiConnection::factory()->for($workspace)->create(['status' => 'disconnected']);
    $included = Contact::factory()->for($workspace)->create(['created_at' => '2026-12-10 12:00:00']);
    $excluded = Contact::factory()->for($workspace)->create(['created_at' => '2026-12-09 12:00:00']);
    $otherOwner = User::factory()->create()->fresh();
    $otherWorkspace = Workspace::findOrFail($otherOwner->current_workspace_id);
    $otherConnection = UazapiConnection::factory()->for($otherWorkspace)->create();
    $otherLead = Contact::factory()->for($otherWorkspace)->create(['created_at' => '2026-12-10 12:00:00']);
    $thread = fn ($contact, $connection) => Thread::factory()->create([
        'workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id,
        'uazapi_connection_id' => $connection->id, 'assigned_to_user_id' => null,
    ]);
    $includedThread = $thread($included, $connection);
    $excludedThread = $thread($excluded, $connection);
    $otherThread = $thread($otherLead, $otherConnection);
    $message = function ($thread, string $text, string $at, string $status = 'sent') {
        return Message::create([
            'workspace_id' => $thread->workspace_id, 'contact_id' => $thread->contact_id,
            'thread_id' => $thread->id, 'uazapi_connection_id' => $thread->uazapi_connection_id,
            'direction' => 'outbound', 'message_type' => 'text', 'body' => $text,
            'sent_at' => $at, 'lifecycle_status' => $status,
        ]);
    };
    $message($includedThread, 'antes do período', '2026-12-14 02:59:59');
    $message($includedThread, 'primeira', '2026-12-14 03:00:00');
    $message($includedThread, 'última', '2026-12-15 02:59:59');
    $message($includedThread, 'depois do período', '2026-12-15 03:00:00');
    $message($includedThread, 'falhou', '2026-12-14 15:00:00', 'failed');
    $message($excludedThread, 'lead fora do filtro', '2026-12-14 15:00:00');
    $message($otherThread, 'outro workspace', '2026-12-14 15:00:00');

    $this->actingAs($owner);
    $root = "/workspaces/{$workspace->id}/leads/exports";
    $response = $this->postJson($root, [
        'from' => '2026-12-10', 'to' => '2026-12-10',
        'message_from' => '2026-12-14', 'message_to' => '2026-12-14',
    ])->assertAccepted();
    $id = $response->json('id');
    $path = LeadConversationExport::path($id);
    try {
        Queue::assertPushedOn('lead-exports', ExportLeadConversations::class);
        Queue::pushed(ExportLeadConversations::class)->first()->handle(app(LeadConversationExport::class));
        $this->getJson($root)->assertOk()->assertJsonPath('status', 'ready');
        $this->get("{$root}/{$id}/download")->assertOk()->assertDownload("conversas-leads-{$workspace->id}.json");
        $rows = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($rows, 'lead_id'))->toBe([$included->id]);
        expect(array_column($rows[0]['mensagens'], 'texto'))->toBe(['primeira', 'última']);
        Http::assertNothingSent();
        $this->actingAs($otherOwner)->getJson($root)->assertForbidden();
        $this->get("{$root}/{$id}/download")->assertForbidden();
    } finally {
        File::delete([$path, $path.'.part']);
    }
});

it('rejects invalid message periods and members without administrative permission', function () {
    Queue::fake();
    $owner = User::factory()->create()->fresh();
    $workspace = Workspace::findOrFail($owner->current_workspace_id);
    $root = "/workspaces/{$workspace->id}/leads/exports";
    $this->actingAs($owner)->postJson($root, ['message_from' => '2026-12-15', 'message_to' => '2026-12-14'])
        ->assertUnprocessable()->assertJsonValidationErrors('message_to');
    $this->postJson($root, ['message_from' => '2026-12-15'])
        ->assertUnprocessable()->assertJsonValidationErrors('message_to');
    $agent = User::factory()->create();
    $workspace->memberships()->create(['user_id' => $agent->id, 'role' => WorkspaceRole::Agent->value, 'can_view_all' => true]);
    $this->actingAs($agent)->postJson($root)->assertForbidden();
    Queue::assertNotPushed(ExportLeadConversations::class);
});

it('includes every matching lead beyond the view pagination without a message period', function () {
    $owner = User::factory()->create()->fresh();
    $workspace = Workspace::findOrFail($owner->current_workspace_id);
    $leads = Contact::factory()->count(26)->for($workspace)->create();
    $path = LeadConversationExport::path((string) \Illuminate\Support\Str::uuid());
    try {
        app(LeadConversationExport::class)->write($workspace, [], $path);
        $rows = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($rows, 'lead_id'))->toBe($leads->modelKeys());
        expect($rows[0]['mensagens'])->toBe([]);
    } finally {
        File::delete($path);
    }
});
