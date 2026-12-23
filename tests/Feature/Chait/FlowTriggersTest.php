<?php

use App\Models\UazapiConnection;
use App\Models\User;

test('automation opens without a WhatsApp connection and still requires flow permissions', function () {
    $owner = User::factory()->create();
    $workspace = $owner->fresh()->currentWorkspace;
    $url = route('workspaces.flow-triggers.index', $workspace);

    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('flows/triggers')
        ->where('workspace.id', $workspace->id)
        ->where('connection', null)
        ->where('settings', null)
        ->has('keywords', 0));

    $this->assertDatabaseCount('uazapi_connections', 0);
});

test('automation loads saved triggers even when the configured WhatsApp is offline', function () {
    $owner = User::factory()->create();
    $workspace = $owner->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'status' => 'disconnected']);
    $flow = $workspace->flows()->create(['name' => 'Boas-vindas', 'graph' => [], 'is_active' => true]);
    $url = route('workspaces.flow-triggers.index', $workspace);

    $this->actingAs($owner)->putJson($url, [
        'welcome_flow_id' => $flow->id,
        'keywords' => [['term' => 'oi', 'operator' => 'exact', 'flow_id' => $flow->id, 'interrupt_active' => false]],
    ])->assertOk();

    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('flows/triggers')
        ->where('connection.id', $connection->id)
        ->missing('connection.instance_token')
        ->where('flows.0.id', $flow->id)
        ->where('settings.welcome_flow_id', $flow->id)
        ->where('keywords.0.term', 'oi'));
});
