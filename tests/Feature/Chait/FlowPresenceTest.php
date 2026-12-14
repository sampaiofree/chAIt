<?php

use App\Jobs\RetryFlowPresence;
use App\Jobs\StopFlowPresence;
use App\Models\AiSession;
use App\Models\Contact;
use App\Models\FlowMessageBatch;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Flows\FlowCapabilities;
use App\Services\Flows\FlowGraphValidator;
use App\Services\Flows\FlowMessageGrouping;
use App\Services\Flows\FlowPresence;
use App\Services\Flows\FlowRuntime;
use App\Services\Flows\FlowTransportContract;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiGate;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
    presenceHttpFake(['presence.test/message/presence' => Http::response([], 500), 'presence.test/send/text' => Http::response(['id' => 'sent'])]);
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

test('a real provider gate rejection is retried instead of being marked as sent', function () {
    $f = presenceFixture();
    app()->instance(UazapiGate::class, new UazapiGate);
    $prefix = 'chat-provider:connection:'.$f['connection']->id;
    $release = app(UazapiGate::class)->acquire('connection:'.$f['connection']->id, true);
    $release();
    $service = app(FlowPresence::class);
    $token = $service->begin($f['execution'], 'turn', 'composing', now()->addSeconds(10));
    Http::assertNothingSent();
    Queue::assertPushed(RetryFlowPresence::class, fn ($job) => $job->token === $token);
    $key = "flow-presence:{$f['execution']->workspace_id}:{$f['connection']->id}:{$f['contact']->id}";
    expect(Cache::get($key)['sent'])->toBeFalse();
    // Free the real limiter without waiting or changing any production rate settings.
    Cache::forget($prefix.':pace');
    Cache::forget($prefix.':human');
    $this->travel(1)->seconds();
    (new RetryFlowPresence($f['execution']->id, $token))->handle($service);
    expect(Cache::get($key)['sent'])->toBeTrue();
    Http::assertSent(fn ($request) => $request['presence'] === 'composing' && $request['delay'] === 9000);
    $service->retry($f['execution'], $token);
    Http::assertSentCount(1);
});

test('renewal versions invalidate both old cleanup and old retry jobs', function () {
    $f = presenceFixture();
    $service = app(FlowPresence::class);
    presenceHttpFake(['presence.test/*' => Http::response([], 503)]);
    $old = $service->begin($f['execution'], 'same', 'composing', now()->addSeconds(5));
    $this->travel(2)->seconds();
    presenceHttpFake(['presence.test/*' => Http::response(['ok' => true])]);
    $new = $service->begin($f['execution'], 'same', 'composing', now()->addSeconds(5));
    expect($new)->not->toBe($old);
    $count = Http::recorded()->count();
    $this->travel(3)->seconds();
    $service->retry($f['execution'], $old);
    (new StopFlowPresence($f['execution']->id, $old))->handle($service);
    expect(Http::recorded())->toHaveCount($count);
});

test('presence retries are bounded and expired or interrupted requests cannot reactivate typing', function () {
    $f = presenceFixture();
    presenceHttpFake(['presence.test/*' => Http::response([], 503)]);
    $service = app(FlowPresence::class);
    $token = $service->begin($f['execution'], 'turn', 'composing', now()->addSeconds(10));
    $service->retry($f['execution'], $token);
    $service->retry($f['execution'], $token);
    $service->retry($f['execution'], $token);
    Http::assertSentCount(3);
    Queue::assertPushed(RetryFlowPresence::class, 2);
    $this->travel(11)->seconds();
    $service->retry($f['execution'], $token);
    Http::assertSentCount(3);

    $token = $service->begin($f['execution'], 'next', 'composing', now()->addSeconds(10));
    $f['thread']->update(['status' => 'open', 'human_opened_at' => now()]);
    presenceHttpFake(['presence.test/*' => Http::response(['ok' => true])]);
    $service->retry($f['execution'], $token);
    $count = Http::recorded()->count();
    $service->retry($f['execution'], $token);
    expect(Http::recorded())->toHaveCount($count);
    Http::assertSent(fn ($request) => $request['presence'] === 'paused');
});

function groupingPresenceFixture(): array
{
    $f = presenceFixture();
    $graph = $f['graph'];
    $graph['nodes'][1] = ['id' => 'content', 'type' => 'ai', 'data' => [...FlowCapabilities::aiDefaults(), 'ai_prompt' => 'Atenda.']];
    $f['execution']->version->update(['graph' => $graph]);
    $f['execution']->update(['status' => 'waiting_ai', 'current_node_id' => 'content']);
    $f['execution']->refresh();
    $f['session'] = AiSession::create([
        'workspace_id' => $f['workspace']->id, 'flow_execution_id' => $f['execution']->id,
        'flow_version_id' => $f['execution']->flow_version_id, 'contact_id' => $f['contact']->id,
        'thread_id' => $f['thread']->id, 'uazapi_connection_id' => $f['connection']->id,
        'node_id' => 'content', 'model' => 'gpt-6.2-sol', 'expires_at' => now()->addHour(),
    ]);

    return $f;
}

test('AI grouping starts typing after commit and renews the deadline up to the existing cutoff', function () {
    $this->freezeSecond();
    $f = groupingPresenceFixture();
    $grouping = app(FlowMessageGrouping::class);
    $receive = fn ($id) => DB::transaction(fn () => $grouping->receive($f['execution'], $f['session'], null, null, 'text', $id));
    $receive('first');
    Http::assertSent(fn ($request) => $request['presence'] === 'composing' && $request['delay'] === 5000);
    $this->travel(3)->seconds();
    $receive('second');
    expect(FlowMessageBatch::sole()->due_at->getTimestamp())->toBe(now()->addSeconds(5)->timestamp);
    expect(Http::recorded(fn ($request) => $request['presence'] === 'composing'))->toHaveCount(2);
    foreach (['third', 'fourth', 'fifth'] as $id) {
        $this->travel(3)->seconds();
        $receive($id);
    }
    $batch = FlowMessageBatch::sole();
    expect($batch->due_at->eq($batch->cutoff_at))->toBeTrue();
    Http::assertNotSent(fn ($request) => $request['presence'] === 'paused');
});

test('grouping never replaces recording or processing and resumes after they end', function () {
    $f = groupingPresenceFixture();
    $service = app(FlowPresence::class);
    $token = $service->begin($f['execution'], 'audio', 'recording', now()->addSeconds(28), $f['session']->id);
    DB::transaction(fn () => app(FlowMessageGrouping::class)->receive($f['execution'], $f['session'], null, null, 'text', 'during-audio'));
    Http::assertNotSent(fn ($request) => $request['presence'] === 'composing');
    $service->end($f['execution'], $token);
    $service->grouping($f['session']);
    Http::assertSent(fn ($request) => $request['presence'] === 'composing');
    $token = $service->begin($f['execution'], 'processing', 'composing', now()->addSeconds(150), $f['session']->id);
    $count = Http::recorded()->count();
    $service->grouping($f['session']);
    expect(Http::recorded())->toHaveCount($count);
    $service->end($f['execution'], $token);
});

function presenceHttpFake(array $responses): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($responses);
}

test('typing ownership transfers to a send without another provider request', function () {
    $f = groupingPresenceFixture();
    $service = app(FlowPresence::class);
    $old = $service->begin($f['execution'], 'processing', 'composing', now()->addSeconds(150), $f['session']->id);
    $new = $service->begin($f['execution'], 'ai-send:response', 'composing', now()->addSeconds(125), $f['session']->id);
    expect($new)->not->toBe($old);
    $service->end($f['execution'], $old);
    $service->retry($f['execution'], $old);
    Http::assertSentCount(1);
    $service->end($f['execution'], $new);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request['presence'] === 'paused');
});

test('rolled back grouping never starts a presence or leaves a batch', function () {
    $f = groupingPresenceFixture();
    DB::beginTransaction();
    try {
        app(FlowMessageGrouping::class)->receive($f['execution'], $f['session'], null, null, 'text', 'rolled-back');
        Http::assertNothingSent();
    } finally {
        DB::rollBack();
    }
    Http::assertNothingSent();
    expect(FlowMessageBatch::count())->toBe(0);
});
