<?php

use App\Jobs\StopFlowPresence;
use App\Models\Contact;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Flows\FlowGraphValidator;
use App\Services\Flows\FlowPresence;
use App\Services\Flows\FlowRuntime;
use App\Services\Flows\FlowTransportContract;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    $this->freezeTime();
    config(['services.uazapi.base_url' => 'https://presence.test', 'chat.enabled' => false]);
    $this->mock(UazapiGate::class)->shouldReceive('acquire')->andReturnUsing(fn () => fn () => null);
    Http::fake(['presence.test/*' => Http::response(['id' => 'sent'])]);
});

function presenceFixture(?string $presence = null): array
{
    $workspace = User::factory()->create()->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id,
        'uazapi_connection_id' => $connection->id, 'external_chat_id' => '5511999999999@s.whatsapp.net',
        'status' => 'completed', 'human_opened_at' => null]);
    $delay = ['id' => 'delay', 'kind' => 'delay', 'seconds' => 5];
    if ($presence !== null) {
        $delay['presence'] = $presence;
    }
    $graph = ['schema_version' => 2, 'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 1], 'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Start']],
        ['id' => 'content', 'type' => 'content', 'position' => ['x' => 0, 'y' => 150], 'data' => ['label' => 'Conteúdo', 'items' => [$delay]]],
        ['id' => 'next', 'type' => 'content', 'position' => ['x' => 0, 'y' => 300], 'data' => ['label' => 'Próximo', 'items' => [['id' => 'text', 'kind' => 'text', 'text' => 'Pronto']]]],
    ], 'edges' => [
        ['id' => 'a', 'source' => 'start', 'target' => 'content', 'sourceHandle' => 'next', 'targetHandle' => 'input'],
        ['id' => 'b', 'source' => 'content', 'target' => 'next', 'sourceHandle' => 'next', 'targetHandle' => 'input'],
    ]];
    $flow = $workspace->flows()->create(['name' => 'Presença', 'graph' => $graph]);
    $version = $flow->versions()->create(['workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $flow->update(['is_active' => true, 'published_version_id' => $version->id]);
    $execution = app(FlowRuntime::class)->start($version, $contact->id, $thread->id, $connection, 'test');

    return compact('workspace', 'connection', 'contact', 'thread', 'graph', 'execution');
}

test('delay preserves its original deadline and next block with optional presence', function (?string $phase) {
    $f = presenceFixture($phase);
    $runtime = app(FlowRuntime::class);
    $runtime->run($f['execution']->id);
    expect($f['execution']->fresh()->context['resume_at'])->toBe(now()->addSeconds(5)->toISOString());
    $runtime->run($f['execution']->id);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/send/text'));
    if (in_array($phase, ['composing', 'recording'], true)) {
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://presence.test/message/presence'
            && $request->data() === ['number' => '5511999999999', 'presence' => $phase, 'delay' => 5000]
            && $request->hasHeader('token', $f['connection']->instance_token) && ! $request->hasHeader('admintoken'));
    } else {
        Http::assertNothingSent();
    }
    $this->travel(5)->seconds();
    $runtime->run($f['execution']->id);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send/text') && $request['text'] === 'Pronto' && ! isset($request['delay']));
    $runtime->run($f['execution']->id);
    expect($f['execution']->fresh()->status)->toBe('completed');
})->with([null, 'none', 'composing', 'recording']);

test('leases are finite and duplicate or stale cleanup cannot cancel a successor', function () {
    $f = presenceFixture();
    $service = app(FlowPresence::class);
    $old = $service->begin($f['execution'], 'first', 'composing', now()->addSeconds(5));
    expect($old)->not->toBeNull();
    expect($service->begin($f['execution'], 'first', 'composing', now()->addSeconds(5)))->toBe($old);
    Http::assertSentCount(1);
    $new = $service->begin($f['execution'], 'second', 'recording', now()->addSeconds(10));
    $service->end($f['execution'], $old);
    (new StopFlowPresence($f['execution']->id, $old))->handle($service);
    (new StopFlowPresence($f['execution']->id, $new))->handle($service);
    Http::assertSentCount(2);
    $this->travel(10)->seconds();
    (new StopFlowPresence($f['execution']->id, $new))->handle($service);
    $service->end($f['execution'], $new);
    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => $request->data() === ['number' => '5511999999999', 'presence' => 'paused']);
    expect($service->begin($f['execution'], 'expired', 'composing', now()->subSecond()))->toBeNull();
});

test('presence failure cannot prevent continuation or cause another message send', function () {
    $f = presenceFixture('composing');
    Http::fake(['presence.test/message/presence' => Http::response([], 500), 'presence.test/send/text' => Http::response(['id' => 'sent'])]);
    app(FlowRuntime::class)->run($f['execution']->id);
    $this->travel(5)->seconds();
    app(FlowRuntime::class)->run($f['execution']->id);
    app(FlowRuntime::class)->run($f['execution']->id);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/send/text')))->toHaveCount(1);
    expect($f['execution']->fresh()->status)->toBe('completed');
});

test('human takeover stops the owned lease and prohibits another start', function () {
    $f = presenceFixture();
    $service = app(FlowPresence::class);
    $service->begin($f['execution'], 'first', 'composing', now()->addMinute());
    $f['thread']->update(['status' => 'open', 'human_opened_at' => now()]);
    (new StopFlowPresence($f['execution']->id))->handle($service);
    expect($service->begin($f['execution'], 'stale', 'recording', now()->addMinute()))->toBeNull();
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request['presence'] === 'paused');
});

test('unsupported LIDs and expired work never call presence', function () {
    $f = presenceFixture();
    $f['thread']->update(['external_chat_id' => '123456789@lid']);
    expect(app(FlowPresence::class)->begin($f['execution'], 'lid', 'composing', now()->addMinute()))->toBeNull();
    $f['thread']->update(['external_chat_id' => '5511999999999']);
    $f['execution']->update(['status' => 'interrupted']);
    expect(app(FlowPresence::class)->begin($f['execution'], 'old', 'composing', now()->addMinute()))->toBeNull();
    Http::assertNothingSent();
});

test('graph and portable contract reject invalid presence values', function (mixed $value) {
    $f = presenceFixture();
    $graph = $f['graph'];
    $graph['nodes'][1]['data']['items'][0]['presence'] = $value;
    expect(fn () => app(FlowGraphValidator::class)->validate($graph))->toThrow(ValidationException::class);
    expect(fn () => app(FlowTransportContract::class)->validateData('content', $graph['nodes'][1]['data'], 'content'))->toThrow(ValidationException::class);
})->with(['paused' => ['paused'], 'available' => ['available'], 'integer' => [1], 'null' => [null], 'array' => [['composing']]]);

test('a busy conversation lock suppresses optional presence without changing the execution', function () {
    $f = presenceFixture();
    $execution = $f['execution'];
    $lock = Cache::lock("flow-presence:{$execution->workspace_id}:{$execution->uazapi_connection_id}:{$execution->contact_id}:lock", 10);
    $lock->get();
    try {
        expect(app(FlowPresence::class)->begin($execution, 'contender', 'composing', now()->addMinute()))->toBeNull();
        expect($execution->fresh()->status)->toBe('running');
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

test('delayed start uses only the remaining lease and caps the provider duration', function () {
    $f = presenceFixture();
    $until = now()->addSeconds(5);
    $this->travel(3)->seconds();
    $service = app(FlowPresence::class);
    $service->begin($f['execution'], 'late', 'recording', $until);
    Http::assertSent(fn ($request) => $request['delay'] === 2000);
    $service->begin($f['execution'], 'long', 'composing', now()->addMinutes(10));
    Http::assertSent(fn ($request) => $request['delay'] === 300000);
});

test('delay rejects missing or invalid duration in the backend', function (mixed $seconds) {
    $f = presenceFixture('composing');
    $graph = $f['graph'];
    $graph['nodes'][1]['data']['items'][0]['seconds'] = $seconds;
    expect(fn () => app(FlowGraphValidator::class)->validate($graph))->toThrow(ValidationException::class);
})->with([null, 0, 2, 11, 3.5, 'invalid']);

test('missing connection credentials never fall back to administrative presence', function (mixed $token) {
    $f = presenceFixture();
    config(['services.uazapi.admin_token' => 'never-use-this']);
    $f['connection']->instance_token = $token;
    app(UazapiClient::class)->sendPresence($f['connection'], '5511999999999', 'composing', 5000);
    Http::assertNothingSent();
})->with([null, '', '0']);
