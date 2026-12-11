<?php

use App\Events\ChatUpdate;
use App\Jobs\Chat\CheckChatConnection;
use App\Jobs\Chat\ProcessChatOperation;
use App\Jobs\Chat\SyncChatHistory;
use App\Models\ChatOperation;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Queue\Middleware\LowPriorityCapacity;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Chat\ChatHistory;
use App\Services\Chat\ChatOperations;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Chat\TransportContext;
use App\Services\Contacts\LeadDeletion;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use App\Services\Uazapi\UazapiGate;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['chat.history_capture_enabled' => true, 'chat.history_sync_enabled' => true, 'services.uazapi.base_url' => 'https://provider.test', 'broadcasting.default' => 'null']);
    Queue::fake();
    Event::fake([ChatUpdate::class]);
});

function localHistoryFixture(): array
{
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'status' => 'connected', 'activated_at' => now()->subDay()]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '5511998765432']);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'uazapi_connection_id' => $connection->id, 'external_chat_id' => '5511998765432@s.whatsapp.net', 'assigned_to_user_id' => $user->id, 'status' => 'in_progress']);

    return compact('user', 'workspace', 'connection', 'contact', 'thread');
}

it('opens and pages local history while disconnected without external calls in both modes', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    // Identical timestamps exercise the ID tie breaker; another tenant reuses the same IDs.
    foreach (range(1, 105) as $id) {
        $store->store($f['thread'], ['id' => 'message-'.$id, 'text' => 'body '.$id, 'messageTimestamp' => now()->timestamp * 1000]);
    }
    $other = localHistoryFixture();
    $store->store($other['thread'], ['id' => 'message-105', 'text' => 'private']);
    $f['connection']->update(['status' => 'disconnected']);
    Http::preventStrayRequests();
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user'])->getJson('/workspaces/'.$f['workspace']->id.'/chat-access')->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('send_allowed', false);
    $first = $this->getJson($url.'?sync=1')->assertOk()->assertJsonCount(50, 'data');
    $second = $this->getJson($url.'?cursor='.urlencode($first->json('next_cursor')))->assertOk()->assertJsonCount(50, 'data');
    $third = $this->getJson($url.'?cursor='.urlencode($second->json('next_cursor')))->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('next_cursor', null);
    expect(collect([...$first->json('data'), ...$second->json('data'), ...$third->json('data')])->unique('id'))->toHaveCount(105);
    $this->postJson(route('workspaces.conversations.notes', [$f['workspace'], $f['thread']]), ['body' => 'local note'])->assertSuccessful();
    $this->postJson(route('workspaces.conversations.finish', [$f['workspace'], $f['thread']]))->assertOk();
    $this->postJson(route('workspaces.conversations.send', [$f['workspace'], $f['thread']]), ['text' => 'blocked'])->assertStatus(409);
    Queue::assertNotPushed(SyncChatHistory::class);
    Http::assertNothingSent();
})->with([false, true]);

it('correlates all provider identities with pending sends and preserves receipt order', function () {
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $store->store($f['thread'], ['track_id' => 'track', 'fromMe' => true, 'text' => 'outgoing', 'status' => 'queued']);
    $store->receipts($f['thread'], ['whatsapp'], 'read');
    $store->store($f['thread'], ['id' => 'record', 'key' => ['id' => 'whatsapp', 'fromMe' => true], 'track_id' => 'track', 'status' => 'sent']);
    $store->store($f['thread'], ['messageid' => 'whatsapp', 'fromMe' => true, 'status' => 'delivered']);
    $store->receipts($f['thread'], ['record'], 'sent');
    expect(Message::count())->toBe(1);
    $message = Message::sole();
    expect($message->lifecycle_status)->toBe('read')->and($message->body)->toBe('outgoing')
        ->and($message->external_message_id)->toBe('whatsapp')->and($message->provider_message_id)->toBe('record');
    $store->store($f['thread'], ['id' => 'different', 'text' => 'outgoing', 'messageTimestamp' => $message->sent_at->getTimestampMs()]);
    expect(Message::count())->toBe(2);
});

it('does not store media bytes secrets temporary URLs or complete provider payloads', function () {
    $f = localHistoryFixture();
    $message = app(MessagePersistenceService::class)->store($f['thread'], [
        'id' => 'audio', 'messageType' => 'ptt', 'text' => 'caption', 'token' => 'secret',
        'fileURL' => 'https://temporary.test/file', 'base64' => 'bytes',
        'content' => ['audioMessage' => ['mediaKey' => 'secret-key', 'seconds' => 12, 'ptt' => true, 'mimetype' => 'audio/ogg']],
    ]);
    expect($message->metadata)->toBe(['mime_type' => 'audio/ogg', 'duration_seconds' => 12, 'is_voice' => true]);
    expect(json_encode($message->getAttributes()))->not->toContain('temporary.test')->not->toContain('secret')->not->toContain('bytes');
    expect($message->raw_payload)->toBeNull();
});

it('queues only explicit opens with cooldown and a Redis queue even with the sync driver', function () {
    $f = localHistoryFixture();
    config(['queue.default' => 'sync']);
    Http::preventStrayRequests();
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user'])->getJson($url)->assertOk();
    Queue::assertNotPushed(SyncChatHistory::class);
    $this->getJson($url.'?sync=1')->assertOk();
    $this->getJson($url.'?sync=1')->assertOk();
    Queue::assertPushed(SyncChatHistory::class, 1);
    Queue::assertPushed(SyncChatHistory::class, fn ($job) => $job->connection === 'redis' && $job->queue === 'history');
    $this->travel(61)->seconds();
    $this->getJson($url.'?sync=1')->assertOk();
    Queue::assertPushed(SyncChatHistory::class, 1); // The first job is still pending.
    $this->travel(61)->seconds();
    app(UniqueLock::class)->release(new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp));
    $this->getJson($url.'?sync=1')->assertOk();
    Queue::assertPushed(SyncChatHistory::class, 2);
    Http::assertNothingSent();
});

it('limits sync to the existing conversation and does not change operational state or run automations', function () {
    $f = localHistoryFixture();
    $before = $f['thread']->fresh()->getAttributes();
    Http::fake(['*/message/find' => function ($request) use ($f) {
        expect($request['limit'])->toBe(100)->and($request['chatid'])->toBe($f['thread']->external_chat_id)->and($request['offset'])->toBe(0);

        return Http::response(['messages' => [
            ['id' => 'good', 'chatid' => $f['thread']->external_chat_id, 'messageTimestamp' => now()->getTimestampMs(), 'text' => 'new'],
            ['id' => 'foreign', 'chatid' => 'other@s.whatsapp.net', 'text' => 'private'],
        ]]);
    }]);
    $job = new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp);
    app()->call([$job, 'handle']);
    expect(Message::count())->toBe(1)->and(Thread::count())->toBe(1)->and(Contact::count())->toBe(1)
        ->and($f['thread']->fresh()->getAttributes())->toBe($before);
    Queue::assertNothingPushed();
});

it('rechecks access before sync and yields when the workspace capacity is held', function () {
    $f = localHistoryFixture();
    Http::preventStrayRequests();
    $lock = Cache::lock('chat-history-workspace:'.$f['workspace']->id.':0', 90);
    $lock->get();
    $job = new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp);
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn ($delay) => $delay >= 3));
    $job->setJob($queueJob);
    app()->call([$job, 'handle']);
    $lock->release();
    $f['workspace']->memberships()->where('user_id', $f['user']->id)->delete();
    app()->call([new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp), 'handle']);
    Http::assertNothingSent();
});

it('deletes stored history and ignores a sync response arriving after deletion', function () {
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $store->store($f['thread'], ['id' => 'stored', 'text' => 'body']);
    Http::fake(['*/message/find' => function () use ($f) {
        app(LeadDeletion::class)->delete($f['workspace'], $f['contact'], $f['user']);

        return Http::response(['messages' => [['id' => 'late', 'chatid' => $f['thread']->external_chat_id, 'messageTimestamp' => now()->getTimestampMs(), 'text' => 'late']]]);
    }]);
    app()->call([new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp), 'handle']);
    expect(Message::count())->toBe(0)->and(Thread::count())->toBe(0)->and(Contact::count())->toBe(0);
    expect($store->store($f['thread'], ['id' => 'again']))->toBeNull();
});

it('tracks real activity without extending it through automatic requests', function () {
    $f = localHistoryFixture();
    $access = app(ChatConnectionAccess::class);
    $this->actingAs($f['user'])->getJson('/workspaces/'.$f['workspace']->id.'/chat-access')->assertOk();
    expect($access->active($f['workspace']->id))->toBeFalse();
    $this->postJson('/workspaces/'.$f['workspace']->id.'/activity')->assertNoContent();
    expect($access->active($f['workspace']->id))->toBeTrue();
    $this->travel(901)->seconds();
    $this->getJson('/workspaces/'.$f['workspace']->id.'/chat-access')->assertOk();
    expect($access->active($f['workspace']->id))->toBeFalse();
    $access->schedule();
    Queue::assertNotPushed(CheckChatConnection::class);
    $access->activity($f['workspace']->id);
    $access->schedule();
    $access->schedule();
    Queue::assertPushed(CheckChatConnection::class, 1);
});

it('preserves WhatsApp state on provider failure and backs off repeated checks', function (int $code) {
    $f = localHistoryFixture();
    Http::fake(['*/instance/status' => Http::response([], $code)]);
    $access = app(ChatConnectionAccess::class);
    $access->activity($f['workspace']->id);
    app()->call([new CheckChatConnection($f['connection']->id, now()->timestamp), 'handle']);
    expect($f['connection']->fresh()->status)->toBe('connected')->and($f['connection']->fresh()->provider_availability)->toBe('unavailable');
    $access->schedule();
    Queue::assertNotPushed(CheckChatConnection::class);
    Http::assertSentCount(1);
})->with([429, 500, 503]);

it('does not let a late check overwrite a newer webhook transition', function () {
    $f = localHistoryFixture();
    $access = app(ChatConnectionAccess::class);
    Http::fake(['*/instance/status' => function () use ($f, $access) {
        $access->webhook($f['connection'], 'disconnected', [], now()->addSecond());

        return Http::response(['status' => 'connected']);
    }]);
    $access->check($f['connection'], app(UazapiClient::class));
    expect($f['connection']->fresh()->status)->toBe('disconnected')->and($f['connection']->fresh()->provider_availability)->toBe('available');
});

it('captures human flow and AI transport through the same send boundary and preserves uncertain results', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = localHistoryFixture();
    app(TransportContext::class)->direct = true;
    Http::fake(['*/send/text' => Http::response(['id' => 'sent', 'messageid' => 'wa-sent', 'status' => 'Sent'])]);
    app(UazapiClient::class)->sendText($f['connection'], $f['thread']->external_chat_id, 'message', 'correlation');
    expect(Message::sole()->body)->toBe('message')->and(Message::sole()->lifecycle_status)->toBe('sent');
    // Simulate an echo, repeated job result and a delayed delivery receipt.
    app(MessagePersistenceService::class)->store($f['thread'], ['id' => 'sent', 'messageid' => 'wa-sent', 'track_id' => 'correlation', 'fromMe' => true, 'text' => 'message']);
    app(MessagePersistenceService::class)->receipts($f['thread'], ['wa-sent'], 'read');
    expect(Message::count())->toBe(1)->and(Message::sole()->lifecycle_status)->toBe('read');
})->with([false, true]);

it('reconciles an uncertain send by track id without ever sending it again', function () {
    $f = localHistoryFixture();
    app(TransportContext::class)->direct = true;
    Http::fake(['*/send/text' => fn () => throw new ConnectionException('network')]);
    expect(fn () => app(UazapiClient::class)->sendText($f['connection'], $f['thread']->external_chat_id, 'pending body', 'pending-track'))->toThrow(RuntimeException::class);
    expect(Message::sole()->lifecycle_status)->toBe('confirmation_pending');
    $operation = ChatOperation::where('kind', 'reconcile')->sole();
    Http::fake(['*/message/find' => Http::response(['messages' => [[
        'id' => 'confirmed-record', 'messageid' => 'confirmed-wa', 'track_id' => 'pending-track',
        'chatid' => $f['thread']->external_chat_id, 'fromMe' => true, 'status' => 'Delivered',
    ]]])]);
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':human');
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('completed')->and(Message::count())->toBe(1)
        ->and(Message::sole()->lifecycle_status)->toBe('delivered')->and(Message::sole()->body)->toBe('pending body');
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/message/find') && $request['track_id'] === 'pending-track');
});

it('caps uncertain send reconciliation without converting it into a retry', function (int $code) {
    $f = localHistoryFixture();
    $operation = ChatOperation::create([
        'workspace_id' => $f['workspace']->id, 'thread_id' => $f['thread']->id, 'uazapi_connection_id' => $f['connection']->id,
        'kind' => 'send', 'status' => 'confirmation_pending', 'track_id' => 'unknown', 'expires_at' => now()->addHour(),
    ]);
    Http::fake(['*/message/find' => Http::response(['messages' => []], $code)]);
    foreach (range(1, 7) as $_) {
        Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
        app()->call([new ProcessChatOperation($operation->id), 'handle']);
    }
    expect($operation->fresh()->status)->toBe('confirmation_pending')->and($operation->fresh()->read_attempts)->toBe(5);
    Http::assertSentCount(5);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/send/'));
})->with([200, 400, 503]);

it('limits direct calls in both realtime modes and leaves local reads available', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = localHistoryFixture();
    app(TransportContext::class)->direct = true;
    app(UazapiGate::class)->cooldown('connection:'.$f['connection']->id, 7);
    expect(fn () => app(UazapiClient::class)->messages($f['connection'], $f['thread']->external_chat_id))
        ->toThrow(UazapiDeferredException::class);
    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]))->assertOk();
    expect($f['connection']->fresh()->status)->toBe('connected');
    Http::assertNothingSent();
})->with([false, true]);

it('reports an unsent direct message as deferred rather than uncertain', function () {
    config(['chat.enabled' => false]);
    $f = localHistoryFixture();
    app(UazapiGate::class)->cooldown('connection:'.$f['connection']->id, 7);
    $this->actingAs($f['user'])->postJson(route('workspaces.conversations.send', [$f['workspace'], $f['thread']]), ['text' => 'message', 'track_id' => 'deferred-track'])
        ->assertStatus(429)->assertHeader('Retry-After', '7')->assertJsonPath('data.status', 'deferred');
    expect(Message::sole()->lifecycle_status)->toBe('deferred');
    expect(ChatOperation::count())->toBe(0);
    Http::assertNothingSent();
});

it('reuses pending operations after quota deferral without duplicating sends in either mode', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = localHistoryFixture();
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'message', 'track_id' => 'queued-track']);
    $bucket = 'connection:'.$f['connection']->id;
    app(UazapiGate::class)->cooldown($bucket, 7);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('pending')->and($operation->fresh()->read_attempts)->toBe(0);
    Http::assertNothingSent();
    Cache::forget('chat-provider:'.$bucket.':cooldown');
    Http::fake(['*/send/text' => Http::response(['id' => 'provider-send', 'status' => 'sent'])]);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('completed')->and(Message::sole()->lifecycle_status)->toBe('sent');
    Http::assertSentCount(1);
})->with([false, true]);

it('does not consume confirmation attempts while quota blocks a provider read', function () {
    $f = localHistoryFixture();
    $operation = ChatOperation::create(['workspace_id' => $f['workspace']->id, 'thread_id' => $f['thread']->id,
        'uazapi_connection_id' => $f['connection']->id, 'kind' => 'reconcile', 'status' => 'confirmation_pending',
        'track_id' => 'uncertain', 'expires_at' => now()->addHour()]);
    app(UazapiGate::class)->cooldown('connection:'.$f['connection']->id, 7);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->read_attempts)->toBe(0)->and($operation->fresh()->status)->toBe('confirmation_pending');
    Http::assertNothingSent();
});

it('recovers media after a temporary provider error without losing local history', function () {
    config(['chat.enabled' => false]);
    $f = localHistoryFixture();
    app(MessagePersistenceService::class)->store($f['thread'], ['id' => 'local-image', 'messageType' => 'image']);
    Http::fake([
        '*/message/find' => Http::response(['messages' => [['id' => 'local-image', 'chatid' => $f['thread']->external_chat_id]]]),
        '*/message/download' => Http::sequence()->push([], 503)->push(['fileURL' => 'https://cdn.test/recovered.jpg']),
    ]);
    $url = route('workspaces.conversations.media', [$f['workspace'], $f['thread'], 'local-image']);
    $this->actingAs($f['user'])->getJson($url)->assertStatus(429);
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    $this->getJson($url)->assertStatus(503)->assertJsonPath('data.status', 'deferred');
    expect(Message::count())->toBe(1);
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    $this->getJson($url)->assertOk()->assertJsonPath('data.url', 'https://cdn.test/recovered.jpg');
    Http::assertSentCount(3);
});

it('distinguishes an empty local history from pending completed limited and failed syncs', function (bool $realtime) {
    config(['chat.enabled' => $realtime, 'chat.history_sync_limit' => 2]);
    $f = localHistoryFixture();
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user'])->getJson($url)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('history_sync_status', 'not_requested');
    $this->getJson($url.'?sync=1')->assertOk()->assertJsonPath('history_sync_status', 'pending');
    $job = new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp);
    Http::fake(['*/message/find' => Http::sequence()->push(['messages' => []])->push(['messages' => [
        ['id' => 'recent-1', 'chatid' => $f['thread']->external_chat_id, 'text' => 'one'],
        ['id' => 'recent-2', 'chatid' => $f['thread']->external_chat_id, 'text' => 'two'],
    ]])->push([], 400)]);
    app()->call([$job, 'handle']);
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('history_sync_status', 'synced')->assertJsonPath('history_limited', false);
    if ($realtime) {
        Event::assertDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'history.sync_status');
        Event::assertNotDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'history.synced');
    }
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    app()->call([$job, 'handle']);
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('history_limited', true)->assertJsonPath('next_cursor', null);
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    app()->call([$job, 'handle']);
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('history_sync_status', 'failed')->assertJsonPath('history_limited', true);
})->with([false, true]);

it('reports disabled disconnected and expired syncs without fetching the provider', function () {
    $f = localHistoryFixture();
    $history = app(ChatHistory::class);
    $history->requestSync($f['thread'], $f['user']->id);
    $this->travel(181)->seconds();
    expect($history->page($f['thread'])['history_sync_status'])->toBe('failed');
    config(['chat.history_sync_enabled' => false]);
    expect($history->page($f['thread'])['history_sync_status'])->toBe('disabled');
    config(['chat.history_sync_enabled' => true]);
    $f['connection']->update(['status' => 'disconnected']);
    $f['thread']->unsetRelation('uazapiConnection');
    expect($history->page($f['thread'])['history_sync_status'])->toBe('disconnected');
    Http::assertNothingSent();
});

it('uses a shared global limit and releases a worker instead of waiting', function () {
    config(['chat.low_priority_concurrency' => 2]);
    $locks = [Cache::lock('chat-low-priority:0', 120), Cache::lock('chat-low-priority:1', 120)];
    foreach ($locks as $lock) {
        $lock->get();
    }
    $job = new class
    {
        public ?int $released = null;

        public function release($delay): void
        {
            $this->released = $delay;
        }
    };
    $ran = false;
    (new LowPriorityCapacity)->handle($job, function () use (&$ran) {
        $ran = true;
    });
    expect($ran)->toBeFalse()->and($job->released)->toBeGreaterThanOrEqual(3);
    $locks[0]->release();
    (new LowPriorityCapacity)->handle($job, function () use (&$ran) {
        $ran = true;
    });
    expect($ran)->toBeTrue();
    $locks[1]->release();
});

it('captures new sends after a contact reset while rejecting old provider timestamps', function () {
    $f = localHistoryFixture();
    DB::table('contact_resets')->insert(['workspace_id' => $f['workspace']->id, 'external_id' => $f['thread']->external_chat_id, 'reset_at' => now()->subMinute()]);
    Http::fake(['*/send/text' => Http::response(['id' => 'new-send', 'messageid' => 'new-wa'])]);
    app(TransportContext::class)->direct = true;
    app(UazapiClient::class)->sendText($f['connection'], $f['thread']->external_chat_id, 'new body', 'new-track');
    expect(Message::count())->toBe(1);
    $persistence = app(MessagePersistenceService::class);
    $persistence->receipts($f['thread'], ['new-wa'], 'read');
    $persistence->store($f['thread'], ['id' => 'new-wa', 'status' => 'delivered']);
    expect(Message::sole()->provider_message_id)->toBe('new-send')->and(Message::sole()->lifecycle_status)->toBe('read');
    expect($persistence->store($f['thread'], ['id' => 'old', 'messageTimestamp' => now()->subHour()->getTimestampMs()]))->toBeNull();
});

it('rejects malformed cursors without passing invalid dates into PostgreSQL', function () {
    $f = localHistoryFixture();
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user'])->getJson($url.'?cursor=invalid')->assertUnprocessable();
    $invalid = base64_encode(json_encode(['at' => '2026-99-99 12:00:00', 'id' => 1]));
    $this->getJson($url.'?cursor='.urlencode($invalid))->assertUnprocessable();
});

it('keeps local history available when Redis cannot accept an optional sync', function () {
    $f = localHistoryFixture();
    app(MessagePersistenceService::class)->store($f['thread'], ['id' => 'local-during-outage', 'text' => 'available']);
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache offline'));
    Cache::shouldReceive('forget')->once()->andThrow(new RuntimeException('cache offline'));
    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]).'?sync=1')
        ->assertOk()->assertJsonPath('data.0.text', 'available');
    Queue::assertNotPushed(SyncChatHistory::class);
});

it('does not treat a menu response without a message identity as a confirmed send', function () {
    $f = localHistoryFixture();
    app(TransportContext::class)->direct = true;
    Http::fake(['*/send/menu' => Http::response(['success' => true])]);
    app(UazapiClient::class)->sendMenu($f['connection'], $f['thread']->external_chat_id, 'button', 'Choose', ['One'], null, 'menu-track');
    expect(Message::sole()->lifecycle_status)->toBe('confirmation_pending')->and(Message::sole()->external_message_id)->toBeNull();
    expect(ChatOperation::where('kind', 'reconcile')->count())->toBe(1);
    Http::assertSentCount(1);
});

function runMeasuredHistorySync(array $fixture): Collection
{
    Event::fake([ChatUpdate::class]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        app()->call([new SyncChatHistory($fixture['thread']->id, $fixture['workspace']->id, $fixture['connection']->id, $fixture['user']->id, now()->timestamp), 'handle']);

        return collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

it('batches 100 new messages and publishes only one history notification per authorized attendant', function () {
    config(['chat.enabled' => true]);
    $f = localHistoryFixture();
    foreach (range(1, 4) as $_) {
        WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'role' => 'agent', 'can_view_all' => true]);
    }
    // This attendant cannot see the assigned conversation.
    WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'role' => 'agent', 'can_view_all' => false, 'can_view_own' => true, 'can_view_unassigned' => false]);
    $f['thread']->update(['unread_count' => 7, 'unread_version' => 12]);
    $before = $f['thread']->fresh()->getAttributes();
    $items = array_map(fn ($id) => [
        'id' => 'batch-'.$id, 'chatid' => $f['thread']->external_chat_id,
        'text' => 'body '.$id, 'fromMe' => $id % 2 === 0,
        ...($id % 2 === 0 ? ['messageid' => 'wa-'.$id, 'track_id' => 'track-'.$id, 'messageTimestamp' => now()->subMinutes($id)->getTimestampMs()] : []),
    ], range(1, 100));
    Http::fake(['*/message/find' => Http::response(['messages' => $items])]);
    $queries = runMeasuredHistorySync($f);
    expect(Message::count())->toBe(100)
        ->and($queries->filter(fn ($sql) => str_starts_with($sql, 'insert into "messages"')))->toHaveCount(1)
        ->and($queries->filter(fn ($sql) => str_starts_with($sql, 'select * from "messages"')))->toHaveCount(1)
        ->and($queries->filter(fn ($sql) => str_contains($sql, 'pg_advisory_xact_lock')))->toHaveCount(1)
        ->and($f['thread']->fresh()->getAttributes())->toBe($before);
    Event::assertDispatchedTimes(ChatUpdate::class, 5);
    foreach (Event::dispatched(ChatUpdate::class) as [$event]) {
        expect($event->broadcastWith())->toBe([
            'type' => 'history.synced', 'workspace_id' => $f['workspace']->id,
            'thread_id' => $f['thread']->id, 'data' => ['history_sync_status' => 'synced', 'history_limited' => true],
        ]);
    }
    Queue::assertNothingPushed();

    // No timestamp in half the provider rows: fallback timestamps must still be idempotent.
    $stored = Message::orderBy('id')->get()->map->getAttributes()->all();
    $this->travel(61)->seconds();
    Event::fake([ChatUpdate::class]);
    $queries = runMeasuredHistorySync($f);
    expect($queries->filter(fn ($sql) => preg_match('/^(insert into|update|delete from) "messages"/', $sql)))->toBeEmpty()
        ->and(Message::orderBy('id')->get()->map->getAttributes()->all())->toBe($stored)
        ->and($f['thread']->fresh()->getAttributes())->toBe($before);
    Event::assertNotDispatched(ChatUpdate::class);
});

it('writes only actual history changes in one batch and never regresses message status', function () {
    config(['chat.enabled' => true]);
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $items = [];
    foreach (range(1, 100) as $id) {
        $items[] = $data = ['id' => 'existing-'.$id, 'chatid' => $f['thread']->external_chat_id, 'text' => 'body '.$id, 'fromMe' => true, 'status' => 'read'];
        $store->store($f['thread'], $data);
    }
    $before = Message::orderBy('id')->get()->keyBy('external_message_id');
    $this->travel(61)->seconds();
    $items[0]['text'] = 'edited body';
    $items[1]['status'] = 'played';
    $items[2]['status'] = 'sent'; // An older provider receipt is not a change.
    Http::fake(['*/message/find' => Http::response(['messages' => $items])]);
    $queries = runMeasuredHistorySync($f);
    $writes = $queries->filter(fn ($sql) => preg_match('/^(insert into|update|delete from) "messages"/', $sql));
    expect($writes)->toHaveCount(1)->and($writes->first())->toContain('on conflict ("id") do update');
    $after = Message::orderBy('id')->get()->keyBy('external_message_id');
    expect($after['existing-1']->body)->toBe('edited body')
        ->and($after['existing-2']->lifecycle_status)->toBe('played')
        ->and($after['existing-3']->lifecycle_status)->toBe('read');
    foreach (range(3, 100) as $id) {
        expect($after['existing-'.$id]->getAttributes())->toBe($before['existing-'.$id]->getAttributes());
    }
    Event::assertDispatchedTimes(ChatUpdate::class, 1);
    Event::assertDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'history.synced');
    Event::assertNotDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'message.received');
    Event::fake([ChatUpdate::class]);
    $queries = runMeasuredHistorySync($f);
    expect($queries->filter(fn ($sql) => preg_match('/^(insert into|update|delete from) "messages"/', $sql)))->toBeEmpty();
    Event::assertNotDispatched(ChatUpdate::class);
});

it('merges pending sends receipts and repeated identities within the same history batch', function () {
    config(['chat.enabled' => true]);
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $pending = $store->store($f['thread'], ['track_id' => 'pending-track', 'fromMe' => true, 'text' => 'pending body', 'status' => 'queued']);
    $store->receipts($f['thread'], ['pending-wa'], 'read');
    $items = [
        ['id' => 'pending-record', 'messageid' => 'pending-wa', 'track_id' => 'pending-track', 'status' => 'sent'],
        ['id' => 'pending-wa', 'status' => 'delivered'],
        ['id' => 'new-record', 'messageid' => 'new-wa', 'track_id' => 'new-track', 'fromMe' => true, 'text' => 'new body', 'messageType' => 'ptt', 'content' => ['audioMessage' => ['seconds' => 12, 'ptt' => true, 'mimetype' => 'audio/ogg', 'mediaKey' => 'secret']]],
        ['id' => 'new-wa', 'status' => 'read'],
    ];
    $items = array_map(fn ($data) => [...$data, 'chatid' => $f['thread']->external_chat_id], $items);
    Http::fake(['*/message/find' => Http::response(['messages' => $items])]);
    runMeasuredHistorySync($f);
    expect(Message::count())->toBe(2)->and($pending->fresh()->lifecycle_status)->toBe('read')
        ->and($pending->fresh()->body)->toBe('pending body')->and($pending->fresh()->provider_message_id)->toBe('pending-record');
    $new = Message::where('track_id', 'new-track')->sole();
    expect($new->direction)->toBe('outbound')->and($new->lifecycle_status)->toBe('read')
        ->and($new->provider_message_id)->toBe('new-record')->and($new->external_message_id)->toBe('new-wa')
        ->and($new->body)->toBe('new body')->and($new->metadata)->toBe(['mime_type' => 'audio/ogg', 'duration_seconds' => 12, 'is_voice' => true]);
    expect(json_encode($new->getAttributes()))->not->toContain('secret');
    Event::assertDispatchedTimes(ChatUpdate::class, 1);
    Event::fake([ChatUpdate::class]);
    $queries = runMeasuredHistorySync($f);
    expect($queries->filter(fn ($sql) => preg_match('/^(insert into|update|delete from) "messages"/', $sql)))->toBeEmpty();
    Event::assertNotDispatched(ChatUpdate::class);
});

it('rolls back every history write and publishes nothing if a batch fails', function () {
    config(['chat.enabled' => true]);
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $store->store($f['thread'], ['id' => 'stored', 'text' => 'original']);
    $before = Message::sole()->getAttributes();
    Http::fake(['*/message/find' => Http::response(['messages' => [
        ['id' => 'stored', 'text' => 'edited', 'chatid' => $f['thread']->external_chat_id],
        ['id' => 'new', 'text' => 'new', 'chatid' => $f['thread']->external_chat_id],
    ]])]);
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert into "messages"') && ! str_contains($query->sql, 'on conflict')) {
            throw new RuntimeException('Simulated failure after the bulk insert');
        }
    });
    runMeasuredHistorySync($f);
    expect(Message::sole()->getAttributes())->toBe($before)
        ->and(Cache::get('chat-history-failures:'.$f['workspace']->id))->toBe(1)
        ->and(app(TransportContext::class)->background)->toBeFalse();
    $lease = Cache::lock('chat-history-workspace:'.$f['workspace']->id.':0', 90);
    expect($lease->get())->toBeTrue();
    $lease->release();
    Event::assertNotDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'history.synced');
    Event::assertDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'history.sync_status' && $event->broadcastWith()['data']['history_sync_status'] === 'failed');
});

it('does not restore pre-reset history or touch another tenant with reused identities', function () {
    config(['chat.enabled' => true]);
    $f = localHistoryFixture();
    $other = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $foreign = $store->store($other['thread'], ['id' => 'shared', 'text' => 'private']);
    $before = $foreign->fresh()->getAttributes();
    DB::table('contact_resets')->insert(['workspace_id' => $f['workspace']->id, 'external_id' => $f['thread']->external_chat_id, 'reset_at' => now()->subMinute()]);
    $items = [
        ['id' => 'old', 'messageTimestamp' => now()->subHour()->getTimestampMs()],
        ['id' => 'unknown-time'],
        ['id' => 'shared', 'text' => 'current', 'messageTimestamp' => now()->getTimestampMs()],
        ['id' => 'wrong-chat', 'chatid' => $other['thread']->external_chat_id.'different'],
        ['text' => 'without identity'],
    ];
    $items = array_map(fn ($data) => ['chatid' => $f['thread']->external_chat_id, ...$data], $items);
    Http::fake(['*/message/find' => Http::response(['messages' => $items])]);
    runMeasuredHistorySync($f);
    expect(Message::count())->toBe(2)->and($foreign->fresh()->getAttributes())->toBe($before)
        ->and(Message::where('thread_id', $f['thread']->id)->sole()->body)->toBe('current');
    Event::assertDispatchedTimes(ChatUpdate::class, 1);
});

it('reconciles loaded history including backfills between pages in one read request', function () {
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $base = now()->startOfSecond()->subHours(6);
    $items = array_map(fn ($id) => ['id' => 'window-'.$id, 'chatid' => $f['thread']->external_chat_id,
        'text' => 'body '.$id, 'messageTimestamp' => $base->copy()->addMinutes($id)->getTimestampMs()], range(1, 120));
    foreach (array_chunk($items, 100) as $batch) {
        $store->storeHistory($f['thread'], $batch);
    }
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user']);
    $first = $this->getJson($url)->assertOk()->assertJsonCount(50, 'data');
    $second = $this->getJson($url.'?cursor='.urlencode($first->json('next_cursor')))->assertOk()->assertJsonCount(50, 'data');
    $store->storeHistory($f['thread'], [
        ['id' => 'between-pages', 'chatid' => $f['thread']->external_chat_id, 'text' => 'recovered inside', 'messageTimestamp' => $base->copy()->addMinutes(70)->addSeconds(30)->getTimestampMs()],
        ['id' => 'older-than-window', 'chatid' => $f['thread']->external_chat_id, 'text' => 'recovered older', 'messageTimestamp' => $base->copy()->addMinutes(10)->addSeconds(30)->getTimestampMs()],
        ['id' => 'latest-window', 'chatid' => $f['thread']->external_chat_id, 'text' => 'latest', 'messageTimestamp' => $base->copy()->addMinutes(121)->getTimestampMs()],
        ['id' => 'window-40', 'chatid' => $f['thread']->external_chat_id, 'text' => 'edited existing'],
    ]);
    $before = $f['thread']->fresh()->getAttributes();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $refresh = $this->getJson($url.'?window_cursor='.urlencode($second->json('window_cursor')))->assertOk()->assertJsonCount(102, 'data')->assertJsonPath('window_shifted', false);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect($queries->filter(fn ($sql) => str_contains($sql, 'from "messages"')))->toHaveCount(2)
        ->and($queries->filter(fn ($sql) => preg_match('/^(insert into|update|delete from) "messages"/', $sql)))->toBeEmpty()
        ->and($refresh->json('next_cursor'))->toBe($second->json('window_cursor'))
        ->and(collect($refresh->json('data'))->pluck('id'))->toContain('between-pages', 'latest-window')
        ->and(collect($refresh->json('data'))->firstWhere('id', 'window-40')['text'])->toBe('edited existing');
    $older = $this->getJson($url.'?cursor='.urlencode($refresh->json('next_cursor')))->assertOk()->assertJsonCount(21, 'data')->assertJsonPath('next_cursor', null);
    $ids = collect([...$refresh->json('data'), ...$older->json('data')])->pluck('id');
    expect($ids->unique())->toHaveCount(123)->and($ids)->toContain('older-than-window')
        ->and($f['thread']->fresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('tops up a short refreshed window and reopens pagination after history was exhausted', function () {
    $f = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $base = now()->startOfSecond()->subHours(2);
    $items = array_map(fn ($id) => ['id' => 'short-'.$id, 'chatid' => $f['thread']->external_chat_id,
        'text' => 'body '.$id, 'messageTimestamp' => $base->copy()->addMinutes($id)->getTimestampMs()], range(1, 100));
    $store->storeHistory($f['thread'], array_slice($items, -10));
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $initial = $this->actingAs($f['user'])->getJson($url)->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('next_cursor', null);
    expect($initial->json('window_cursor'))->toBeString();
    $store->storeHistory($f['thread'], $items);
    $refresh = $this->getJson($url.'?window_cursor='.urlencode($initial->json('window_cursor')))->assertOk()->assertJsonCount(50, 'data');
    expect($refresh->json('next_cursor'))->toBeString();
    $older = $this->getJson($url.'?cursor='.urlencode($refresh->json('next_cursor')))->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('next_cursor', null);
    expect(collect([...$refresh->json('data'), ...$older->json('data')])->unique('id'))->toHaveCount(100);
    Http::assertNothingSent();
});

it('bounds reconciliation to 1000 messages while preserving the older end of the displayed window', function () {
    $f = localHistoryFixture();
    $base = now()->startOfSecond()->subDay();
    $items = array_map(fn ($id) => ['workspace_id' => $f['workspace']->id, 'thread_id' => $f['thread']->id,
        'uazapi_connection_id' => $f['connection']->id, 'external_message_id' => 'bounded-'.$id,
        'direction' => 'inbound', 'message_type' => 'text', 'lifecycle_status' => 'sent', 'body' => 'body '.$id,
        'sent_at' => $base->copy()->addSeconds($id)->toDateTimeString()], range(1, 1100));
    Message::insert($items);
    $cursor = base64_encode(json_encode(['at' => $base->copy()->addSecond()->format('Y-m-d H:i:s.u'), 'id' => Message::where('external_message_id', 'bounded-1')->value('id')]));
    $response = $this->actingAs($f['user'])->getJson(route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]).'?window_cursor='.urlencode($cursor))
        ->assertOk()->assertJsonCount(1000, 'data')->assertJsonPath('window_shifted', true)->assertJsonPath('next_cursor', null)
        ->assertJsonPath('data.0.id', 'bounded-1')->assertJsonPath('data.999.id', 'bounded-1000');
    expect($response->json('window_cursor'))->toBe($cursor);
    Http::assertNothingSent();
});

it('validates window cursors and retains workspace isolation during reconciliation', function () {
    $f = localHistoryFixture();
    $other = localHistoryFixture();
    $store = app(MessagePersistenceService::class);
    $store->store($f['thread'], ['id' => 'local', 'text' => 'local']);
    $store->store($other['thread'], ['id' => 'private', 'text' => 'private']);
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $initial = $this->actingAs($f['user'])->getJson($url)->assertOk();
    $cursor = urlencode($initial->json('window_cursor'));
    $this->getJson($url.'?window_cursor=invalid')->assertUnprocessable();
    $this->getJson($url.'?window_cursor='.$cursor.'&cursor='.$cursor)->assertUnprocessable();
    $this->getJson($url.'?window_cursor='.$cursor.'&track_id=track')->assertUnprocessable();
    $this->getJson($url.'?window_cursor='.$cursor)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'local');
    Queue::assertNotPushed(SyncChatHistory::class);
    $this->getJson($url.'?window_cursor='.$cursor.'&sync=1')->assertOk()->assertJsonCount(1, 'data');
    Queue::assertPushed(SyncChatHistory::class, 1);
    Http::assertNothingSent();
});
