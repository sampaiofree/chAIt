<?php

use App\Models\Contact;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Flows\FlowRuntime;
use Illuminate\Support\Facades\Queue;

function versionedFlowFixture(): array
{
    Queue::fake();
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $graph = [
        'schema_version' => 2,
        'nodes' => [
            ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Start', 'description' => '']],
            ['id' => 'content', 'type' => 'content', 'position' => ['x' => 0, 'y' => 100], 'data' => ['label' => 'Mensagem', 'description' => '', 'items' => [['id' => 'item', 'kind' => 'text', 'text' => 'Oferta antiga']]]],
        ],
        'edges' => [['id' => 'edge', 'source' => 'start', 'sourceHandle' => 'next', 'target' => 'content', 'targetHandle' => 'input']],
        'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 1],
    ];
    $flow = $workspace->flows()->create(['name' => 'Vendas', 'graph' => $graph, 'revision' => 1]);
    $token = (string) str()->uuid();
    test()->actingAs($user)->postJson(route('workspaces.flows.edit-lock.acquire', [$workspace, $flow]), ['token' => $token])->assertOk();
    test()->withHeader('X-Flow-Edit-Token', $token)->postJson(route('workspaces.flows.activate', [$workspace, $flow]), ['revision' => 1])->assertOk();

    return compact('user', 'workspace', 'flow', 'token', 'graph');
}

function versionedSave(array $f, array $graph, int $revision = 1)
{
    return test()->putJson(route('workspaces.flows.update', [$f['workspace'], $f['flow']]), [
        'name' => 'Vendas', 'graph' => $graph, 'revision' => $revision,
    ]);
}

test('saving active edits preserves old executions and new leads use the new immutable version', function () {
    $f = versionedFlowFixture();
    extract($f);
    $version = $flow->fresh()->publishedVersion;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $start = function () use ($workspace, $connection, $version) {
        $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
        $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id,
            'uazapi_connection_id' => $connection->id, 'status' => 'bot', 'human_opened_at' => null]);

        return app(FlowRuntime::class)->start($version, $contact->id, $thread->id, $connection, 'test');
    };
    $old = $start();
    $old->update(['status' => 'waiting_reply', 'current_node_id' => 'content']);
    $graph['nodes'][1]['id'] = 'replacement';
    $graph['nodes'][1]['data']['items'][0]['text'] = 'Oferta nova';
    $graph['edges'][0]['target'] = 'replacement';
    versionedSave($f, $graph)->assertOk();
    $new = $start();

    expect($flow->fresh()->is_active)->toBeTrue()
        ->and($flow->versions()->count())->toBe(2)
        ->and($old->fresh()->status)->toBe('waiting_reply')
        ->and($old->fresh()->flow_version_id)->toBe($version->id)
        ->and($old->version->graph['nodes'][1]['id'])->toBe('content')
        ->and($new->flow_version_id)->toBe($flow->fresh()->published_version_id)
        ->and($new->version->graph['nodes'][1]['data']['items'][0]['text'])->toBe('Oferta nova');
});

test('invalid active saves roll back and stale revisions or foreign leases cannot overwrite', function () {
    $f = versionedFlowFixture();
    $versionId = $f['flow']->fresh()->published_version_id;
    $invalid = $f['graph'];
    $invalid['nodes'][1]['data']['items'] = [];
    versionedSave($f, $invalid)->assertUnprocessable();
    expect($f['flow']->fresh()->revision)->toBe(1)
        ->and($f['flow']->fresh()->published_version_id)->toBe($versionId)
        ->and($f['flow']->versions()->count())->toBe(1);
    versionedSave($f, $f['graph'], 99)->assertConflict();
    $this->withHeader('X-Flow-Edit-Token', (string) str()->uuid());
    versionedSave($f, $f['graph'])->assertConflict();
});

test('saving canvas positions or the same content does not create runtime versions', function () {
    $f = versionedFlowFixture();
    $graph = $f['graph'];
    $graph['nodes'][1]['position'] = ['x' => 700, 'y' => 450];
    $graph['viewport'] = ['x' => 100, 'y' => 200, 'zoom' => 0.5];
    versionedSave($f, $graph)->assertOk();
    versionedSave($f, $graph, 2)->assertOk();
    expect($f['flow']->versions()->count())->toBe(1)
        ->and($f['flow']->fresh()->graph['nodes'][1]['position']['x'])->toBe(700);
});

test('editor synchronization and discard never change saved active behavior', function () {
    $f = versionedFlowFixture();
    $graph = $f['graph'];
    $graph['nodes'][1]['data']['items'][0]['text'] = 'Ainda não salvo';
    $session = $this->putJson(route('workspaces.flows.editor-state.update', [$f['workspace'], $f['flow']]), [
        'name' => 'Alterado', 'graph' => $graph, 'base_revision' => 1,
    ])->assertOk()->json('data.session');
    expect($f['flow']->fresh()->name)->toBe('Vendas')->and($f['flow']->versions()->count())->toBe(1);
    $this->deleteJson(route('workspaces.flows.editor-state.discard', [$f['workspace'], $f['flow']]), [
        'base_revision' => 1, 'generation' => $session['generation'], 'draft_revision' => $session['revision'],
    ])->assertOk()->assertJsonPath('data.session', null);
    expect($f['flow']->fresh()->graph['nodes'][1]['data']['items'][0]['text'])->toBe('Oferta antiga');
});
