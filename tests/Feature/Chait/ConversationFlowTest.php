<?php

use App\Jobs\ProcessFlowExecution;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Flow;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Flows\FlowRuntime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** @return array{User, Thread} */
function conversationFlowFixture(): array
{
    $operator = User::factory()->create()->fresh();
    $workspace = $operator->currentWorkspace;

    $thread = Thread::factory()->for($workspace)->create([
        'contact_id' => Contact::factory()->for($workspace),
        'uazapi_connection_id' => UazapiConnection::factory()->for($workspace),
        'status' => 'bot',
        'assigned_to_user_id' => null,
    ]);
    Cache::put('chat-access:'.$thread->uazapi_connection_id, ['allowed' => true, 'status' => 'connected'], 60);

    return [$operator, $thread];
}

function publishedConversationFlow(Workspace $workspace, string $name, bool $withStart = true): Flow
{
    $graph = ['nodes' => $withStart ? [['id' => 'start', 'type' => 'start']] : [], 'edges' => []];
    $flow = $workspace->flows()->create(['name' => $name, 'graph' => $graph]);
    $version = $flow->versions()->create([
        'workspace_id' => $workspace->id,
        'version' => 1,
        'graph' => $graph,
        'published_at' => now(),
    ]);
    $flow->update(['is_active' => true, 'published_version_id' => $version->id]);

    return $flow;
}

it('lists only the workspace’s active published flows for an attendant who can reply', function () {
    [, $thread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $agent = User::factory()->create(['current_workspace_id' => $workspace->id]);
    WorkspaceMembership::factory()->for($workspace)->for($agent)->create([
        'role' => 'agent', 'can_view_own' => true, 'can_view_unassigned' => true, 'can_manage_flows' => false,
    ]);
    $second = publishedConversationFlow($workspace, 'Boas-vindas');
    $first = publishedConversationFlow($workspace, 'Apresentação');
    $inactive = publishedConversationFlow($workspace, 'Inativo');
    $inactive->update(['is_active' => false]);
    $workspace->flows()->create(['name' => 'Rascunho', 'graph' => []]);
    publishedConversationFlow(Workspace::factory()->create(), 'Outro workspace');
    $route = [$workspace, $thread];

    $this->actingAs($agent)->getJson(route('workspaces.conversations.flows.index', $route))
        ->assertOk()->assertExactJson(['data' => [$first->only(['id', 'name']), $second->only(['id', 'name'])]]);

    Queue::fake([ProcessFlowExecution::class]);
    $this->postJson(route('workspaces.conversations.flows.store', $route), ['flow_id' => $first->id])->assertCreated();
    Queue::assertPushed(ProcessFlowExecution::class);
    expect($thread->fresh()->assigned_to_user_id)->toBeNull();
});

it('replaces the active flow and reuses the execution on a duplicate selection', function () {
    Queue::fake([ProcessFlowExecution::class]);
    [$operator, $thread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $previous = publishedConversationFlow($workspace, 'Anterior');
    $next = publishedConversationFlow($workspace, 'Próximo');
    $current = app(FlowRuntime::class)->start($previous->publishedVersion, $thread->contact_id, $thread->id, $thread->uazapiConnection, 'default');
    $current->update(['status' => 'waiting_reply']);
    $url = route('workspaces.conversations.flows.store', [$workspace, $thread]);

    $id = $this->actingAs($operator)->postJson($url, ['flow_id' => $next->id])->assertCreated()
        ->assertJsonPath('data.status', 'running')->assertJsonPath('data.already_running', false)->json('data.id');
    $this->postJson($url, ['flow_id' => $next->id])->assertOk()->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.already_running', true);

    expect($current->fresh())->status->toBe('interrupted')->terminal_reason->toBe('manual_flow');
    $this->assertDatabaseHas('flow_executions', [
        'id' => $id, 'thread_id' => $thread->id, 'contact_id' => $thread->contact_id,
        'flow_version_id' => $next->published_version_id, 'trigger_source' => 'manual', 'current_node_id' => 'start',
    ]);
    $audit = AuditLog::where('workspace_id', $workspace->id)->where('action', 'conversation.flow_started')->sole();
    expect($audit->user_id)->toBe($operator->id)
        ->and($audit->payload['replaced_execution_id'])->toBe($current->id);
    Queue::assertPushedTimes(ProcessFlowExecution::class, 2);
});

it('preserves the active flow when the chosen destination is unavailable or invalid', function () {
    Queue::fake([ProcessFlowExecution::class]);
    [$operator, $thread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $previous = publishedConversationFlow($workspace, 'Anterior');
    $current = app(FlowRuntime::class)->start($previous->publishedVersion, $thread->contact_id, $thread->id, $thread->uazapiConnection, 'default');
    $inactive = publishedConversationFlow($workspace, 'Inativo');
    $inactive->update(['is_active' => false]);
    $foreign = publishedConversationFlow(Workspace::factory()->create(), 'Outro workspace');
    $broken = publishedConversationFlow($workspace, 'Sem início', withStart: false);
    $url = route('workspaces.conversations.flows.store', [$workspace, $thread]);

    $this->actingAs($operator);
    foreach ([$inactive, $foreign] as $flow) {
        $this->postJson($url, ['flow_id' => $flow->id])->assertUnprocessable()->assertJsonValidationErrors('flow_id');
    }
    $this->postJson($url, ['flow_id' => $broken->id])->assertUnprocessable()
        ->assertJsonPath('message', 'O fluxo publicado não possui início.');

    expect($current->fresh()->status)->toBe('running');
    $this->assertDatabaseCount('flow_executions', 1);
    Queue::assertPushedTimes(ProcessFlowExecution::class, 1);
});

it('requires chat authority and the selected thread to belong to the workspace', function () {
    [$operator, $thread] = conversationFlowFixture();
    [, $foreignThread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $url = route('workspaces.conversations.flows.store', [$workspace, $thread]);
    $this->postJson($url)->assertUnauthorized();

    $agent = User::factory()->create(['current_workspace_id' => $workspace->id]);
    $member = WorkspaceMembership::factory()->for($workspace)->for($agent)->create([
        'role' => 'agent', 'can_view_own' => false, 'can_view_unassigned' => true, 'can_manage_flows' => true,
    ]);
    $this->actingAs($agent)->postJson($url)->assertForbidden();
    $this->getJson(route('workspaces.conversations.flows.index', [$workspace, $thread]))->assertForbidden();
    $this->postJson(route('workspaces.conversations.flows.store', [$workspace, $foreignThread]))->assertNotFound();

    $member->update(['can_view_all' => true]);
    $thread->update(['assigned_to_user_id' => $operator->id]);
    $this->postJson($url)->assertConflict()->assertJsonPath('message', 'Esta conversa já tem responsável.');
});

it('requires a valid flow selection and a connected WhatsApp', function () {
    [$operator, $thread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $flow = publishedConversationFlow($workspace, 'Boas-vindas');
    $url = route('workspaces.conversations.flows.store', [$workspace, $thread]);

    $this->actingAs($operator)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('flow_id');
    $thread->uazapiConnection->update(['status' => 'disconnected']);
    Cache::put('chat-access:'.$thread->uazapi_connection_id, ['allowed' => false, 'status' => 'disconnected'], 60);
    $this->postJson($url, ['flow_id' => $flow->id])->assertConflict()->assertJsonPath('code', 'whatsapp_disconnected');
    $this->assertDatabaseEmpty('flow_executions');
});

it('enforces human attendance and manual pauses and allows a flow after they are resolved', function () {
    Queue::fake([ProcessFlowExecution::class]);
    [$operator, $thread] = conversationFlowFixture();
    $workspace = $thread->workspace;
    $flow = publishedConversationFlow($workspace, 'Boas-vindas');
    $thread->update(['status' => 'in_progress', 'human_opened_at' => now(), 'assigned_to_user_id' => $operator->id]);
    $route = [$workspace, $thread];
    $url = route('workspaces.conversations.flows.store', $route);
    $payload = ['flow_id' => $flow->id];

    $this->actingAs($operator)->postJson($url, $payload)->assertConflict()
        ->assertJsonPath('message', 'Finalize o atendimento humano antes de executar um fluxo.');
    $this->postJson(route('workspaces.conversations.automations.pause', $route), ['mode' => 'indefinite'])->assertOk();
    $this->postJson(route('workspaces.conversations.finish', $route))->assertOk();
    $this->postJson($url, $payload)->assertConflict()->assertJsonPath('message', 'Retome a automação antes de executar um fluxo.');
    $this->assertDatabaseEmpty('flow_executions');

    $this->postJson(route('workspaces.conversations.automations.resume', $route))->assertOk();
    $this->postJson($url, $payload)->assertCreated();
    expect($thread->fresh()->status)->toBe('completed');
    expect(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(0);
    Queue::assertPushedTimes(ProcessFlowExecution::class, 1);
});
