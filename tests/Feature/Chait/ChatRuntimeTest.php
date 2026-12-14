<?php

use App\Events\ChatUpdate;
use App\Http\Controllers\Chat\ChatController;
use App\Jobs\Chat\ImportChats;
use App\Jobs\Chat\PrepareAiInput;
use App\Jobs\Chat\ProcessChatOperation;
use App\Jobs\Chat\ProcessConnectionOperation;
use App\Jobs\Chat\ProcessInboundEvent;
use App\Jobs\Chat\SyncChatHistory;
use App\Jobs\ProcessAiTurn;
use App\Jobs\ProcessFlowMessageBatch;
use App\Models\AiSession;
use App\Models\AutomationContext;
use App\Models\ChatOperation;
use App\Models\Contact;
use App\Models\ContactChannel;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowMessageBatch;
use App\Models\Message;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\UazapiInbox;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Models\WorkspaceOpenAiIntegration;
use App\Queue\Middleware\WorkspaceCapacity;
use App\Services\Chat\ChatMaintenance;
use App\Services\Chat\ChatOperations;
use App\Services\Chat\ChatProjection;
use App\Services\Chat\ChatPublisher;
use App\Services\Chat\TransportContext;
use App\Services\Chat\WhatsAppJid;
use App\Services\Flows\AiSessionService;
use App\Services\Flows\FlowAutomationControl;
use App\Services\Flows\FlowExecutionManager;
use App\Services\Flows\FlowInboundProcessor;
use App\Services\Flows\FlowMessageGrouping;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use App\Services\Uazapi\UazapiGate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['chat.enabled' => true, 'services.uazapi.base_url' => 'https://provider.test', 'broadcasting.default' => 'null']);
    Queue::fake();
    Event::fake([ChatUpdate::class]);
});

function runtimeChat(): array
{
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'status' => 'connected', 'activated_at' => now()->subMinute()]);
    $secret = hash_hmac('sha256', 'uazapi-webhook:'.$connection->id, (string) config('app.key'));
    $connection->update(['webhook_secret_hash' => hash('sha256', $secret)]);
    Cache::put('chat-access:'.$connection->id, ['allowed' => true, 'status' => 'connected'], 15);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '5527999999999']);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id, 'contact_id' => $contact->id, 'external_chat_id' => '5527999999999@s.whatsapp.net', 'status' => 'in_progress', 'assigned_to_user_id' => $user->id, 'unread_count' => 0]);

    return compact('user', 'workspace', 'connection', 'thread', 'secret');
}

function runtimeWebhook(array $f, string $id = 'message-1', array $extra = []): array
{
    return array_replace_recursive(['EventType' => 'messages', 'token' => $f['connection']->instance_token, 'message' => ['id' => $id, 'messageid' => $id, 'chatid' => $f['thread']->external_chat_id, 'messageType' => 'text', 'text' => 'private message body', 'fromMe' => false, 'messageTimestamp' => now()->timestamp * 1000]], $extra);
}

function receiveRuntimeWebhook(array $f, array $payload)
{
    return test()->postJson(route('webhooks.uazapi', ['connection' => $f['connection'], 'secret' => $f['secret']]), $payload);
}

test('local list and connection never call the provider', function () {
    $f = runtimeChat();
    Http::fake();
    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.index', $f['workspace']))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(route('workspaces.uazapi.status', $f['workspace']))->assertOk()->assertJsonPath('data.status', 'connected');
    Http::assertNothingSent();
});

test('contact tag filters combine with search, assignment and open status in the local list', function () {
    $f = runtimeChat();
    $first = $f['workspace']->tags()->create(['name' => 'Primeira', 'color' => '#16a34a']);
    $second = $f['workspace']->tags()->create(['name' => 'Segunda', 'color' => '#0f766e']);
    $foreign = User::factory()->create()->fresh()->currentWorkspace->tags()->create(['name' => 'Privada', 'color' => '#16a34a']);
    $f['thread']->contact->update(['display_name' => 'Alfa']);
    $f['thread']->update(['last_inbound_at' => now()]);
    $f['thread']->contact->tags()->attach($first->id, ['workspace_id' => $f['workspace']->id]);
    $otherContact = Contact::factory()->create(['workspace_id' => $f['workspace']->id, 'display_name' => 'Beta']);
    $otherContact->tags()->attach($second->id, ['workspace_id' => $f['workspace']->id]);
    $other = Thread::factory()->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $otherContact->id, 'status' => 'completed', 'assigned_to_user_id' => null]);
    $url = route('workspaces.conversations.index', $f['workspace']);

    $both = $this->actingAs($f['user'])->getJson($url.'?'.http_build_query(['tag_ids' => [$first->id, $second->id]]))->assertOk();
    expect(collect($both->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$f['thread']->id, $other->id])->sort()->values()->all());
    $this->getJson($url.'?'.http_build_query(['tag_ids' => [$first->id, $second->id], 'assignment' => 'mine', 'status' => 'open', 'search' => 'Alfa', 'window_24h' => 'active']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $f['thread']->id);
    $this->getJson($url.'?'.http_build_query(['tag_ids' => [$foreign->id]]))->assertUnprocessable();
    $agent = User::factory()->create();
    WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'user_id' => $agent->id, 'role' => 'agent', 'can_view_unassigned' => false]);
    $this->actingAs($agent)->getJson($url.'?'.http_build_query(['tag_ids' => [$first->id, $second->id], 'window_24h' => 'active']))->assertOk()->assertJsonCount(0, 'data');
});

test('an empty workspace lists no provider chats in either mode', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $f['thread']->delete();
    $f['connection']->update(['chat_import_status' => 'not_started', 'chat_last_reconciled_at' => null]);
    Http::fake();

    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.index', $f['workspace']))
        ->assertOk()->assertJsonCount(0, 'data')->assertJsonMissingPath('import');
    Queue::assertNotPushed(ImportChats::class);
    Http::assertNothingSent();
})->with([true, false]);

test('disconnection preserves local API access and conversations', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $f['connection']->update(['status' => 'disconnected', 'chat_import_status' => 'failed', 'chat_last_reconciled_at' => now()->subDays(2)]);
    Http::fake(['*/instance/status' => Http::response(['status' => 'disconnected'])]);

    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.index', $f['workspace']))
        ->assertOk();
    expect($f['thread']->fresh())->not->toBeNull();
    app(ChatMaintenance::class)->recover();
    Queue::assertNotPushed(ImportChats::class);
    Http::assertNothingSent();
})->with([true, false]);

test('retired import endpoint and jobs never scan the provider', function () {
    $f = runtimeChat();
    Http::fake();
    $this->actingAs($f['user'])->postJson(route('workspaces.uazapi.import', $f['workspace']))->assertStatus(410);
    app()->call([(new ImportChats($f['connection']->id, 0)), 'handle']);
    Queue::assertNotPushed(ImportChats::class);
    Http::assertNothingSent();
});

test('only new inbound messages discover a conversation in either chat mode', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'activated_at' => now()->subMinute()]);
    $secret = hash_hmac('sha256', 'uazapi-webhook:'.$connection->id, (string) config('app.key'));
    $connection->update(['webhook_secret_hash' => hash('sha256', $secret)]);
    $url = route('webhooks.uazapi', [$connection, $secret]);
    $chatId = '5527999999999@s.whatsapp.net';
    $message = fn (string $id, array $changes = []) => ['EventType' => 'messages', 'token' => $connection->instance_token,
        'message' => ['id' => $id, 'messageid' => $id, 'chatid' => $chatId, 'fromMe' => false, 'messageType' => 'text', 'text' => 'Olá', 'messageTimestamp' => now()->timestamp * 1000, ...$changes]];
    Http::fake();

    $this->postJson($url, ['EventType' => 'chats', 'chat' => ['wa_chatid' => $chatId, 'wa_lastMsgTimestamp' => now()->timestamp]])->assertOk();
    $this->postJson($url, $message('sent', ['fromMe' => true]))->assertOk();
    $this->postJson($url, $message('old', ['messageTimestamp' => now()->subDay()->timestamp * 1000]))->assertOk();
    $this->postJson($url, $message('seconds', ['messageTimestamp' => now()->timestamp]))->assertOk();
    $this->postJson($url, $message('group', ['isGroup' => true]))->assertOk();
    $this->postJson($url, $message('lid', ['chatid' => '12345@lid']))->assertOk();
    $this->postJson($url, $message('invalid-phone', ['chatid' => '123@s.whatsapp.net']))->assertOk();
    $this->postJson($url, [...$message('wrong-chat'), 'chat' => ['chatid' => '5527888888888@s.whatsapp.net']])->assertUnprocessable();
    foreach (UazapiInbox::orderBy('id')->get() as $inbox) {
        app()->call([new ProcessInboundEvent($inbox->id), 'handle']);
    }
    expect(Thread::count())->toBe(0)->and(Contact::count())->toBe(0);
    expect(UazapiInbox::orderBy('id')->pluck('decision')->all())->toBe(['chat_unknown', 'outbound_unknown', 'before_activation', 'invalid_timestamp', 'group_message', 'unsupported_jid', 'unsupported_jid']);

    $this->postJson($url, $message('new'))->assertOk();
    $this->postJson($url, $message('provider-variant', ['messageid' => 'new']))->assertOk();
    expect(UazapiInbox::where('event_type', 'messages')->count())->toBe(7);
    expect(UazapiInbox::latest('id')->first()->delivery_count)->toBe(2);
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect(UazapiInbox::latest('id')->first()->status)->toBe('processed');
    expect(UazapiInbox::latest('id')->first()->decision)->toBe('inbound_projected');
    expect(Contact::count())->toBe(1)->and(Thread::count())->toBe(1)
        ->and(Thread::sole()->status)->toBe('bot')
        ->and(Thread::sole()->last_message_preview)->toBe('Olá')
        ->and(Thread::sole()->unread_count)->toBe(1);
    $this->postJson($url, $message('new'))->assertOk();
    expect(UazapiInbox::latest('id')->first()->delivery_count)->toBe(3)
        ->and(Thread::sole()->unread_count)->toBe(1);

    $this->postJson($url, $message('second', ['text' => 'Outra']))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect(Contact::count())->toBe(1)->and(Thread::count())->toBe(1)->and(Thread::sole()->unread_count)->toBe(2);
    Cache::put('chat-access:'.$connection->id, ['allowed' => true, 'status' => 'connected'], 15);
    $this->actingAs($user)->getJson(route('workspaces.conversations.index', $workspace))->assertOk()->assertJsonCount(1, 'data');
    Http::assertNothingSent();
})->with([true, false]);

test('incoming Brazilian WhatsApp JIDs keep their exact digits even when they are not a valid current phone', function (bool $realtime, string $jid, string $phone) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    Http::fake();

    receiveRuntimeWebhook($f, runtimeWebhook($f, 'first', ['message' => ['chatid' => $jid, 'sender' => $jid]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect(UazapiInbox::latest('id')->first()->decision)->toBe('inbound_projected')
        ->and(Contact::sole()->phone)->toBe($phone)
        ->and(ContactChannel::sole()->external_id)->toBe($jid)
        ->and(Thread::sole()->external_chat_id)->toBe($jid)
        ->and(Thread::sole()->status)->toBe('bot');

    receiveRuntimeWebhook($f, runtimeWebhook($f, 'second', ['message' => ['chatid' => $jid, 'sender' => $jid]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect(Contact::count())->toBe(1)->and(ContactChannel::count())->toBe(1)
        ->and(Thread::count())->toBe(1)->and(Thread::sole()->unread_count)->toBe(2);
    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.index', $f['workspace']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.contact.phone', $phone);
    Http::assertNothingSent();
})->with([
    [false, '5511987654321@s.whatsapp.net', '5511987654321'],
    [true, '5511987654321@s.whatsapp.net', '5511987654321'],
    [false, '551187654321@s.whatsapp.net', '5511987654321'],
    [true, '551187654321@s.whatsapp.net', '5511987654321'],
    [false, '556295772922@s.whatsapp.net', '5562995772922'],
    [true, '556295772922@s.whatsapp.net', '5562995772922'],
]);

test('incoming messages reuse the exact lead number in their own workspace without overwriting its data', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    $lead = Contact::factory()->create(['workspace_id' => $f['workspace']->id, 'phone' => '556295772922', 'display_name' => 'Nome cadastrado', 'email' => 'lead@example.test', 'observations' => 'Cadastro manual']);
    $tag = $f['workspace']->tags()->create(['name' => 'Interessado', 'color' => '#16a34a']);
    $lead->tags()->attach($tag, ['workspace_id' => $f['workspace']->id]);
    $foreign = Contact::factory()->create(['phone' => $lead->phone]);
    $jid = $lead->phone.'@s.whatsapp.net';
    Http::fake();

    foreach (['first-reply', 'second-reply'] as $id) {
        receiveRuntimeWebhook($f, runtimeWebhook($f, $id, ['message' => ['chatid' => $jid, 'senderName' => 'Nome no WhatsApp']]))->assertOk();
        app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    }

    expect(Contact::where('workspace_id', $f['workspace']->id)->count())->toBe(1)
        ->and(ContactChannel::sole()->contact_id)->toBe($lead->id)
        ->and(Thread::sole()->contact_id)->toBe($lead->id)
        ->and(Thread::sole()->unread_count)->toBe(2)
        ->and($lead->fresh()->only(['phone', 'display_name', 'email', 'observations']))->toBe($lead->only(['phone', 'display_name', 'email', 'observations']))
        ->and($lead->tags()->sole()->id)->toBe($tag->id)
        ->and($foreign->fresh()->phone)->toBe('556295772922');
    Http::assertNothingSent();
})->with([true, false]);

test('existing duplicate leads stay separate and display the WhatsApp digits without changing their stored phone', function (bool $realtime, ?string $storedPhone, bool $existingThread) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $jid = '556295772922@s.whatsapp.net';
    $f['thread']->contact->update(['phone' => $storedPhone]);
    $f['thread']->update(['external_chat_id' => $jid]);
    ContactChannel::factory()->create(['workspace_id' => $f['workspace']->id, 'contact_id' => $f['thread']->contact_id, 'type' => 'whatsapp', 'external_id' => $jid]);
    if (! $existingThread) {
        $f['thread']->delete();
    }
    $original = Contact::factory()->create(['workspace_id' => $f['workspace']->id, 'phone' => '556295772922']);
    Http::fake();

    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    $thread = Thread::sole();
    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.index', $f['workspace']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.contact.phone', '556295772922');
    $this->putJson(route('workspaces.conversations.contact', [$f['workspace'], $thread]), ['display_name' => 'Nome atualizado'])
        ->assertOk()->assertJsonPath('data.phone', '556295772922');

    expect(Contact::where('workspace_id', $f['workspace']->id)->count())->toBe(2)
        ->and($thread->contact_id)->toBe($f['thread']->contact_id)
        ->and($thread->contact_id)->not->toBe($original->id)
        ->and($thread->contact->fresh()->phone)->toBe($storedPhone);
    Http::assertNothingSent();
})->with([
    [true, null, true],
    [false, null, true],
    [true, null, false],
    [false, null, false],
    [true, '556295772922@s.whatsapp.net', true],
    [false, '556295772922@s.whatsapp.net', true],
    [true, '556295772922@s.whatsapp.net', false],
    [false, '556295772922@s.whatsapp.net', false],
]);

test('only structurally supported individual phone JIDs can create a contact', function (string $jid) {
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'bad-jid', ['message' => ['chatid' => $jid]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);

    expect(app(WhatsAppJid::class)->isIndividual($jid))->toBeFalse()
        ->and(UazapiInbox::sole()->decision)->toBe('unsupported_jid')
        ->and(Contact::count())->toBe(0)->and(ContactChannel::count())->toBe(0)->and(Thread::count())->toBe(0);
})->with([
    '123@s.whatsapp.net',
    '012345678901@s.whatsapp.net',
    '1234567890123456@s.whatsapp.net',
    '551187654321@g.us',
    '551187654321@lid',
    '551187654321:2@s.whatsapp.net',
    '55118765432a@s.whatsapp.net',
]);

test('history uses the original Brazilian WhatsApp JID even when its digits are not a valid current phone', function () {
    config(['chat.enabled' => false]);
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    $jid = '551187654321@s.whatsapp.net';
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'legacy-jid', ['message' => ['chatid' => $jid]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    $thread = Thread::sole();
    Http::fake(['*/message/find' => Http::response(['messages' => []])]);

    $this->actingAs($f['user'])->getJson(route('workspaces.conversations.messages', [$f['workspace'], $thread]))
        ->assertOk()->assertJsonPath('data.0.id', 'legacy-jid');
    Http::assertNothingSent();
});

test('a legacy WhatsApp JID reuses its ninth-digit contact', function () {
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    $registered = Contact::create(['workspace_id' => $f['workspace']->id, 'phone' => '5511987654321']);
    $jid = '551187654321@s.whatsapp.net';

    receiveRuntimeWebhook($f, runtimeWebhook($f, 'legacy-separate', ['message' => ['chatid' => $jid]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);

    expect(Contact::count())->toBe(1)
        ->and(ContactChannel::sole()->contact_id)->toBe($registered->id)
        ->and(Thread::sole()->contact_id)->toBe(ContactChannel::sole()->contact_id)
        ->and(Thread::sole()->contact->phone)->toBe('5511987654321');
});

test('message JID takes precedence over a provider-local chat record ID', function (bool $realtime) {
    config(['chat.enabled' => $realtime]);
    $f = runtimeChat();
    $f['thread']->delete();
    $f['thread']->contact->delete();
    $chatId = '5527999999998@s.whatsapp.net';
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'local-chat-id', [
        'message' => ['chatid' => $chatId],
        'chat' => ['id' => 'provider-local-chat-record'],
    ]))->assertOk();
    $inbox = UazapiInbox::sole();
    app()->call([new ProcessInboundEvent($inbox->id), 'handle']);

    expect($inbox->fresh()->decision)->toBe('inbound_projected')
        ->and(Thread::sole()->external_chat_id)->toBe($chatId)
        ->and(Thread::sole()->last_inbound_at)->not->toBeNull();
})->with([true, false]);

test('reconnection preserves the original activation cutoff', function () {
    $f = runtimeChat();
    $original = $f['connection']->activated_at;
    foreach (['disconnected', 'connected'] as $state) {
        receiveRuntimeWebhook($f, ['EventType' => 'connection', 'instance' => ['status' => $state]])->assertOk();
        app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    }
    expect($f['connection']->fresh()->activated_at->equalTo($original))->toBeTrue();
    expect(Thread::count())->toBe(1);
});

test('first connection confirmation records an activation cutoff only once', function () {
    $f = runtimeChat();
    $f['connection']->update(['status' => 'disconnected', 'activated_at' => null]);
    receiveRuntimeWebhook($f, ['EventType' => 'connection', 'instance' => ['status' => 'connected']])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    $original = $f['connection']->fresh()->activated_at;
    expect($original)->not->toBeNull();

    receiveRuntimeWebhook($f, ['EventType' => 'connection', 'instance' => ['status' => 'disconnected']])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    receiveRuntimeWebhook($f, ['EventType' => 'connection', 'instance' => ['status' => 'connected']])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect($f['connection']->fresh()->activated_at->equalTo($original))->toBeTrue();
});

test('webhook acceptance encrypts content and queues only a reference', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    $inbox = UazapiInbox::sole();
    expect($inbox->payload['message']['text'])->toBe('private message body')
        ->and($inbox->payload)->not->toHaveKey('token')
        ->and(DB::table('uazapi_inbox')->value('payload'))->not->toContain('private message body')
        ->and(serialize(new ProcessInboundEvent($inbox->id)))->not->toContain('private message body')
        ->and($f['thread']->fresh()->unread_count)->toBe(0);
    Queue::assertPushedOn('inbound', ProcessInboundEvent::class);
});

test('duplicate messages have one durable receipt and one state transition', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    expect(UazapiInbox::count())->toBe(1);
    $job = new ProcessInboundEvent(UazapiInbox::sole()->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect($f['thread']->fresh()->unread_count)->toBe(1)->and(UazapiInbox::sole()->consumers)->toBe(1)->and(UazapiInbox::sole()->payload['message']['text'])->toBe('private message body')->and(UazapiInbox::sole()->status)->toBe('processed')
        ->and($f['connection']->fresh()->chat_last_webhook_at)->not->toBeNull();
    Http::assertNothingSent();
});

test('failed inbound domain work rolls back projections and publishes no message', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    Event::fake([ChatUpdate::class]);
    $this->mock(FlowInboundProcessor::class, fn ($mock) => $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('simulated domain failure')));
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect($f['thread']->fresh()->unread_count)->toBe(0)
        ->and($f['thread']->fresh()->last_message_preview)->toBeNull()
        ->and(UazapiInbox::sole()->status)->toBe('failed')
        ->and(UazapiInbox::sole()->payload['message']['text'])->toBe('private message body');
    Event::assertNotDispatched(ChatUpdate::class);
});

test('newer jobs wait for previously accepted events of the same conversation', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'first'))->assertOk();
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'second'))->assertOk();
    $second = UazapiInbox::latest('id')->first();
    app()->call([new ProcessInboundEvent($second->id), 'handle']);
    expect($second->fresh()->status)->toBe('pending')->and($f['thread']->fresh()->unread_count)->toBe(0);
    app()->call([new ProcessInboundEvent(UazapiInbox::oldest('id')->first()->id), 'handle']);
    app()->call([new ProcessInboundEvent($second->id), 'handle']);
    expect($f['thread']->fresh()->unread_count)->toBe(2);
});

test('older events do not replace a recent preview and media never stores a text preview', function () {
    $f = runtimeChat();
    $projection = app(ChatProjection::class);
    $projection->sync($f['connection'], [], ['chatid' => $f['thread']->external_chat_id, 'id' => 'new', 'messageType' => 'text', 'text' => str_repeat('á', 250), 'messageTimestamp' => now()->timestamp]);
    $projection->sync($f['connection'], [], ['chatid' => $f['thread']->external_chat_id, 'id' => 'old', 'messageType' => 'text', 'text' => 'old', 'messageTimestamp' => now()->subMinute()->timestamp]);
    expect($f['thread']->fresh()->last_message_id)->toBe('new')->and(mb_strlen($f['thread']->fresh()->last_message_preview))->toBe(200);
    $projection->sync($f['connection'], [], ['chatid' => $f['thread']->external_chat_id, 'id' => 'image', 'messageType' => 'image', 'text' => 'private caption', 'messageTimestamp' => now()->addMinute()->timestamp]);
    expect($f['thread']->fresh()->last_message_type)->toBe('image')->and($f['thread']->fresh()->last_message_preview)->toBeNull();
});

test('connection events update known state without provider calls', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, ['EventType' => 'connection', 'event_id' => 'disconnect', 'instance' => ['status' => 'disconnected']])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect($f['connection']->fresh()->status)->toBe('disconnected');
    Http::assertNothingSent();
});

test('identical connection snapshots can represent a later reconnection', function () {
    $f = runtimeChat();
    foreach (['connected', 'disconnected', 'connected'] as $state) {
        receiveRuntimeWebhook($f, ['EventType' => 'connection', 'instance' => ['status' => $state]])->assertOk();
        app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
        expect($f['connection']->fresh()->status)->toBe($state);
    }
    expect(UazapiInbox::count())->toBe(3);
    Http::assertNothingSent();
});

test('receipt deduplication treats affected message IDs as a set', function () {
    $f = runtimeChat();
    foreach ([['a', 'b'], ['b', 'a', 'a']] as $ids) {
        receiveRuntimeWebhook($f, ['EventType' => 'messages_update', 'state' => 'Read', 'event' => ['Chat' => $f['thread']->external_chat_id, 'MessageIDs' => $ids, 'Type' => 'Read']])->assertOk();
    }
    expect(UazapiInbox::count())->toBe(1);
});

test('malformed webhook structures are rejected before durable acceptance', function () {
    $f = runtimeChat();
    foreach ([['EventType' => 'messages', 'message' => 'invalid'], ['EventType' => 'messages', 'message' => ['id' => ['invalid']]], ['EventType' => 'messages', 'message' => ['id' => 'without-chat']], ['EventType' => 'messages_update', 'event' => ['MessageIDs' => 'invalid']], ['EventType' => 'chats', 'chat' => ['wa_chatid' => ['invalid']]], ['EventType' => 'connection']] as $payload) {
        receiveRuntimeWebhook($f, $payload)->assertStatus(422);
    }
    expect(UazapiInbox::count())->toBe(0);
});

test('delivery and read notifications for the same message are distinct events', function () {
    $f = runtimeChat();
    foreach (['Delivered', 'Read'] as $state) {
        receiveRuntimeWebhook($f, ['EventType' => 'messages_update', 'state' => $state, 'event' => ['Chat' => $f['thread']->external_chat_id, 'MessageIDs' => ['a', 'b'], 'Type' => $state]])->assertOk();
    }
    expect(UazapiInbox::count())->toBe(2);
});

test('oversize and unauthorized webhooks are rejected before storing content', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f, extra: ['message' => ['text' => str_repeat('x', 262145)]]))->assertStatus(413);
    receiveRuntimeWebhook($f, runtimeWebhook($f, extra: ['token' => 'wrong']))->assertNotFound();
    expect(UazapiInbox::count())->toBe(0);
});

test('opening history returns local data immediately and queues an optional sync', function () {
    $f = runtimeChat();
    Http::fake(['*/message/find' => Http::response(['messages' => [['id' => 'history-message', 'chatid' => $f['thread']->external_chat_id, 'text' => 'history content', 'messageType' => 'text']]])]);
    $url = route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]);
    $this->actingAs($f['user'])->getJson($url.'?sync=1')->assertOk()->assertJsonCount(0, 'data');
    Http::assertNothingSent();
    Queue::assertPushed(SyncChatHistory::class, 1);
    app()->call([new SyncChatHistory($f['thread']->id, $f['workspace']->id, $f['connection']->id, $f['user']->id, now()->timestamp), 'handle']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.text', 'history content');
    Http::assertSentCount(1);
    expect(DB::table('chat_operations')->count())->toBe(0);
});

test('queued sends revalidate ownership and never send after transfer', function () {
    $f = runtimeChat();
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'do not send', 'track_id' => (string) Str::uuid()]);
    $f['thread']->update(['assigned_to_user_id' => null]);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    Http::assertNothingSent();
    expect($operation->fresh()->status)->toBe('failed');
});

test('first realtime send opens, assigns and queues each message type', function (string $kind) {
    $f = runtimeChat();
    $f['thread']->update(['status' => 'completed', 'assigned_to_user_id' => null, 'human_opened_at' => null, 'finished_at' => now()]);
    $payload = match ($kind) {
        'text' => ['text' => 'Primeira resposta', 'track_id' => (string) Str::uuid()],
        'image' => ['file' => UploadedFile::fake()->image('foto.jpg'), 'track_id' => (string) Str::uuid()],
        'voice' => ['file' => UploadedFile::fake()->create('voz.webm', 10, 'audio/webm'), 'media_type' => 'voice', 'track_id' => (string) Str::uuid()],
    };

    $this->actingAs($f['user'])->postJson(route('workspaces.conversations.send', [$f['workspace'], $f['thread']]), $payload)
        ->assertStatus(202)->assertJsonPath('data.status', 'pending');

    expect($f['thread']->fresh()->status)->toBe('in_progress')
        ->and($f['thread']->fresh()->assigned_to_user_id)->toBe($f['user']->id)
        ->and(ChatOperation::sole()->kind)->toBe($kind === 'text' ? 'send' : 'send_file')
        ->and(DB::table('automation_pauses')->where('thread_id', $f['thread']->id)->where('reason', 'human')->whereNull('released_at')->exists())->toBeTrue();
    Http::assertNothingSent();
})->with(['text', 'image', 'voice']);

test('realtime send cannot silently take a conversation from another user', function () {
    $f = runtimeChat();
    $other = User::factory()->create();
    WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'user_id' => $other->id, 'role' => 'agent', 'can_view_unassigned' => true, 'can_view_all' => true]);

    $this->actingAs($other)->postJson(route('workspaces.conversations.send', [$f['workspace'], $f['thread']]), ['text' => 'não tomar'])->assertConflict();
    expect(ChatOperation::count())->toBe(0);
    Http::assertNothingSent();
});

test('uncertain send is never replayed by operation recovery', function () {
    $f = runtimeChat();
    Http::fake(fn () => throw new ConnectionException('timeout with sensitive body'));
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'sensitive text', 'track_id' => (string) Str::uuid()]);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('confirmation_pending');
    app(ChatMaintenance::class)->recover();
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    // A fake which throws is not recorded as a response; the terminal state proves no replay.
    expect($operation->fresh()->status)->toBe('confirmation_pending');
});

test('temporary content expires without retaining plaintext or file references', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f))->assertOk();
    UazapiInbox::query()->update(['expires_at' => now()->subSecond()]);
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'temporary']);
    $operation->update(['expires_at' => now()->subSecond(), 'status' => 'failed']);
    app(ChatMaintenance::class)->prune();
    expect(UazapiInbox::sole()->payload)->toBeNull()->and(UazapiInbox::sole()->status)->toBe('expired')->and($operation->fresh()->payload)->toBeNull();
});

test('rate gate shares spacing and concurrent slots and releases capacity on errors', function () {
    $gate = app(UazapiGate::class);
    $bucket = 'connection:test-'.random_int(1, 999999);
    $first = $gate->acquire($bucket);
    expect(fn () => $gate->acquire($bucket))->toThrow(UazapiDeferredException::class);
    Cache::forget('chat-provider:'.$bucket.':pace');
    $second = $gate->acquire($bucket);
    Cache::forget('chat-provider:'.$bucket.':pace');
    expect(fn () => $gate->acquire($bucket))->toThrow(UazapiDeferredException::class);
    $first();
    $second();
    $release = $gate->acquire($bucket);
    $release();
});

test('429 defers until Retry-After without disconnecting the WhatsApp instance', function () {
    $f = runtimeChat();
    Http::fake(['*/message/find' => Http::response(['error' => 'rate limit exceeded'], 429, ['Retry-After' => '7'])]);
    try {
        app(UazapiClient::class)->messages($f['connection'], $f['thread']->external_chat_id);
        $this->fail('Expected deferral.');
    } catch (UazapiDeferredException $error) {
        expect($error->delay)->toBe(7);
    }
    expect($f['connection']->fresh()->status)->toBe('connected');
});

test('Retry-After accepts an HTTP date without retrying earlier than requested', function () {
    $f = runtimeChat();
    $this->freezeTime();
    Http::fake(['*/message/find' => Http::response([], 429, ['Retry-After' => now()->addSeconds(90)->toRfc7231String()])]);
    try {
        app(UazapiClient::class)->messages($f['connection'], $f['thread']->external_chat_id);
        $this->fail('Expected deferral.');
    } catch (UazapiDeferredException $error) {
        expect($error->delay)->toBe(90);
    }
    Http::assertSentCount(1);
});

test('an agent without thread access cannot queue history or see list previews', function () {
    $f = runtimeChat();
    $agent = User::factory()->create();
    WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'user_id' => $agent->id, 'role' => 'agent', 'can_view_unassigned' => false]);
    $this->actingAs($agent)->getJson(route('workspaces.conversations.index', $f['workspace']))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]))->assertNotFound();
    expect(ChatOperation::count())->toBe(0);
});

test('requesting a restricted thread does not select another accessible conversation', function () {
    $f = runtimeChat();
    $agent = User::factory()->create();
    WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'user_id' => $agent->id, 'role' => 'agent', 'can_view_unassigned' => false]);
    $accessible = Thread::factory()->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $f['thread']->contact_id, 'assigned_to_user_id' => $agent->id]);
    Cache::put('chat-access:'.$f['connection']->id, ['allowed' => true, 'status' => 'connected'], 15);
    Http::fake();

    $this->actingAs($agent)->getJson(route('workspaces.conversations.index', $f['workspace']).'?thread_id='.$f['thread']->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $accessible->id)->assertJsonPath('selected_thread', null);
    $this->getJson(route('workspaces.conversations.messages', [$f['workspace'], $f['thread']]))->assertNotFound();
    expect(ChatOperation::count())->toBe(0);
    Http::assertNothingSent();
});

test('list query count stays bounded as the number of conversations grows', function () {
    $f = runtimeChat();
    $this->actingAs($f['user']);
    $url = route('workspaces.conversations.index', $f['workspace']);
    DB::enableQueryLog();
    $this->getJson($url)->assertOk();
    $small = count(DB::getQueryLog());
    DB::disableQueryLog();
    Thread::withoutEvents(fn () => Thread::factory()->count(20)->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => Contact::factory()->state(['workspace_id' => $f['workspace']->id, 'phone' => null])]));
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson($url)->assertOk()->assertJsonCount(21, 'data');
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($small + 4);
    DB::disableQueryLog();
});

test('private realtime authentication accepts only the current user channel', function () {
    $f = runtimeChat();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app']);
    require base_path('routes/channels.php');
    $this->actingAs($f['user'])->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-chat.user.'.$f['user']->id])->assertOk()->assertJsonStructure(['auth']);
    $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-chat.user.'.($f['user']->id + 1000)])->assertForbidden();
});

test('message broadcasting recalculates current thread permissions for each recipient', function () {
    $f = runtimeChat();
    $agent = User::factory()->create();
    $membership = WorkspaceMembership::factory()->create(['workspace_id' => $f['workspace']->id, 'user_id' => $agent->id, 'role' => 'agent', 'can_view_unassigned' => false]);
    app(ChatPublisher::class)->send($f['workspace']->id, 'message.received', ['text' => 'authorized-only'], $f['thread']->id);
    Event::assertDispatched(ChatUpdate::class, fn ($event) => (string) $event->broadcastOn()[0] === 'private-chat.user.'.$f['user']->id && $event->broadcastWith()['type'] === 'message.received');
    Event::assertNotDispatched(ChatUpdate::class, fn ($event) => (string) $event->broadcastOn()[0] === 'private-chat.user.'.$agent->id && $event->broadcastWith()['type'] === 'message.received');
    $membership->update(['can_view_unassigned' => true, 'can_view_all' => true]);
    $membership->delete();
    app(ChatPublisher::class)->send($f['workspace']->id, 'message.received', ['text' => 'after-removal'], $f['thread']->id);
    Event::assertNotDispatched(ChatUpdate::class, fn ($event) => (string) $event->broadcastOn()[0] === 'private-chat.user.'.$agent->id && data_get($event->broadcastWith(), 'data.text') === 'after-removal');
});

test('accepted inbox survives a dispatch outage and can be recovered without calling UAZAPI', function () {
    $f = runtimeChat();
    $inbox = UazapiInbox::create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'event_type' => 'messages', 'chat_id' => $f['thread']->external_chat_id, 'dedupe_hash' => hash('sha256', 'recovery'), 'payload' => runtimeWebhook($f)['message'], 'status' => 'pending', 'expires_at' => now()->addDay()]);
    app(ChatMaintenance::class)->recover();
    Queue::assertPushed(ProcessInboundEvent::class, fn ($job) => $job->inboxId === $inbox->id);
    Http::assertNothingSent();
});

test('scheduled recovery dispatches inbound events with realtime disabled', function () {
    config(['chat.enabled' => false]);
    $f = runtimeChat();
    $inbox = UazapiInbox::create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'event_type' => 'messages', 'chat_id' => $f['thread']->external_chat_id, 'dedupe_hash' => hash('sha256', 'legacy-recovery'), 'payload' => runtimeWebhook($f)['message'], 'status' => 'pending', 'expires_at' => now()->addDay()]);
    $this->artisan('chat:recover')->assertExitCode(0);
    Queue::assertPushed(ProcessInboundEvent::class, fn ($job) => $job->inboxId === $inbox->id);
});

test('a successful human send uses its persisted tracking ID and updates the preview without a webhook', function () {
    $f = runtimeChat();
    Http::fake(['*/send/text' => Http::response(['id' => 'sent-text', 'status' => 'sent'])]);
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'human preview']);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('completed')->and($f['thread']->fresh()->last_message_preview)->toBe('human preview');
    Http::assertSent(fn ($request) => $request['track_id'] === $operation->track_id);
});

test('a provider quota rejection defers an accepted send without turning it into an uncertain send', function () {
    $f = runtimeChat();
    Http::fake(['*/send/text' => Http::response(['error' => 'rate limit exceeded'], 429, ['Retry-After' => '3'])]);
    $operation = app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => 'deferred']);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('pending')->and($operation->fresh()->payload['text'])->toBe('deferred');
});

function runtimeAi(array $f): array
{
    $data = ['ai_prompt' => 'Answer the contact.', 'ai_model' => 'gpt-6.1-sol', 'ai_inactivity_seconds' => 3600, 'ai_expiry_action' => 'end', 'ai_max_messages' => null, 'ai_media' => [], 'ai_tags' => [], 'ai_fields' => []];
    $graph = ['schema_version' => 2, 'nodes' => [['id' => 'ai', 'type' => 'ai', 'data' => $data]], 'edges' => []];
    $flow = Flow::create(['workspace_id' => $f['workspace']->id, 'name' => 'Runtime AI', 'revision' => 1, 'graph' => $graph]);
    $version = $flow->versions()->create(['workspace_id' => $f['workspace']->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $flow->update(['is_active' => true, 'published_version_id' => $version->id]);
    $execution = FlowExecution::create(['workspace_id' => $f['workspace']->id, 'flow_id' => $flow->id, 'flow_version_id' => $version->id, 'contact_id' => $f['thread']->contact_id, 'thread_id' => $f['thread']->id, 'uazapi_connection_id' => $f['connection']->id, 'status' => 'waiting_ai', 'trigger_source' => 'test', 'current_node_id' => 'ai', 'context' => [], 'started_at' => now()]);
    $session = AiSession::create(['workspace_id' => $f['workspace']->id, 'flow_execution_id' => $execution->id, 'flow_version_id' => $version->id, 'contact_id' => $f['thread']->contact_id, 'thread_id' => $f['thread']->id, 'uazapi_connection_id' => $f['connection']->id, 'node_id' => 'ai', 'model' => 'gpt-6.1-sol', 'remote_conversation_id' => 'remote-test', 'expires_at' => now()->addHour()]);
    WorkspaceOpenAiIntegration::create(['workspace_id' => $f['workspace']->id, 'api_key' => 'fake-ai-key']);
    $inbox = UazapiInbox::create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'event_type' => 'messages', 'chat_id' => $f['thread']->external_chat_id, 'dedupe_hash' => hash('sha256', 'ai-'.$session->id), 'payload' => ['message' => runtimeWebhook($f)['message']], 'status' => 'processed', 'consumers' => 1, 'expires_at' => now()->addDay()]);

    return compact('flow', 'execution', 'session', 'inbox');
}

test('AI input quota deferrals preserve the session and retry without consuming the message', function () {
    config(['chat.enabled' => false]);
    $f = runtimeChat();
    $a = runtimeAi($f);
    app(UazapiGate::class)->cooldown('connection:'.$f['connection']->id, 7);
    app(AiSessionService::class)->process($a['session']->id, 'legacy-input');
    expect($a['session']->fresh()->status)->toBe('active')->and($a['session']->fresh()->message_count)->toBe(0)
        ->and(DB::table('ai_session_inputs')->count())->toBe(0);
    Queue::assertPushed(ProcessAiTurn::class, fn ($job) => $job->providerMessageId === 'legacy-input');
    Http::assertNothingSent();
});

test('AI direct sends deferred by quota use a pending transport rather than losing the response', function () {
    config(['chat.enabled' => false]);
    $f = runtimeChat();
    $a = runtimeAi($f);
    app(UazapiGate::class)->cooldown('connection:'.$f['connection']->id, 7);
    Http::fake(['https://api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'AI answer']]]]])]);
    app(AiSessionService::class)->process($a['session']->id, 'message-1', $a['inbox']->id);
    expect(ChatOperation::where('kind', 'transport')->sole()->status)->toBe('pending')
        ->and($a['session']->fresh()->status)->toBe('active')
        ->and($a['execution']->fresh()->context)->toHaveKey('ai_pending_send');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/send/'));
});

test('AI consumes the accepted text by reference without fetching it from UAZAPI again', function () {
    $f = runtimeChat();
    $a = runtimeAi($f);
    Http::fake(['https://api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'AI answer']]]]])]);
    $job = new ProcessAiTurn($a['session']->id, 'message-1', $a['inbox']->id);
    (new WorkspaceCapacity('ai'))->handle($job, fn ($job) => app()->call([$job, 'handle']));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/responses') && data_get($request->data(), 'input.0.content.0.text') === 'private message body');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'provider.test'));
    expect($a['inbox']->fresh()->payload)->toBeNull()->and(ChatOperation::where('kind', 'transport')->count())->toBe(1);
});

test('a media message for AI is scheduled on media without downloading in inbound or AI', function () {
    $f = runtimeChat();
    $a = runtimeAi($f);
    $payload = $a['inbox']->payload;
    $payload['message']['messageType'] = 'image';
    $a['inbox']->update(['payload' => $payload]);
    app()->call([new ProcessAiTurn($a['session']->id, 'message-1', $a['inbox']->id), 'handle']);
    Queue::assertPushedOn('media', PrepareAiInput::class);
    Http::assertNothingSent();
    expect($a['inbox']->fresh()->payload)->not->toBeNull();
});

test('background transports revalidate interrupted executions and never send stale content', function () {
    $f = runtimeChat();
    $a = runtimeAi($f);
    app(TransportContext::class)->executionId = $a['execution']->id;
    app(ChatOperations::class)->transport($f['connection'], 'text', ['to' => $f['thread']->external_chat_id, 'text' => 'stale', 'track_id' => 'stale-transport']);
    $operation = ChatOperation::where('kind', 'transport')->sole();
    $a['execution']->update(['status' => 'interrupted']);
    app()->call([new ProcessChatOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('cancelled')->and($operation->fresh()->payload)->toBeNull();
    Http::assertNothingSent();
});

test('workspace capacity releases competing work while a different workspace can progress', function () {
    $make = fn ($workspace) => new class($workspace)
    {
        public ?int $released = null;

        public function __construct(private int $workspace) {}

        public function workspaceId(): int
        {
            return $this->workspace;
        }

        public function release(int $seconds): void
        {
            $this->released = $seconds;
        }
    };
    $first = $make(9001);
    $same = $make(9001);
    $other = $make(9002);
    $otherProgressed = false;
    $middleware = new WorkspaceCapacity('ai');
    $middleware->handle($first, function () use ($middleware, $same, $other, &$otherProgressed) {
        $middleware->handle($same, fn () => throw new RuntimeException('Same workspace exceeded its capacity.'));
        $middleware->handle($other, function () use (&$otherProgressed) {
            $otherProgressed = true;
        });
    });
    expect($same->released)->toBeGreaterThan(0)->and($otherProgressed)->toBeTrue();
});

test('background requests yield to human demand but get a reserved fairness opportunity', function () {
    $bucket = 'connection:priority-'.random_int(1, 999999);
    $prefix = 'chat-provider:'.$bucket;
    Cache::put($prefix.':human', true, 2);
    $gate = app(UazapiGate::class);
    expect(fn () => $gate->acquire($bucket))->toThrow(UazapiDeferredException::class);
    Cache::put($prefix.':pace', ['next' => 0, 'count' => 4], 60);
    $release = $gate->acquire($bucket);
    expect($release)->toBeCallable();
    $release();
});

test('literal text beginning with data is retained while embedded media credentials are stripped', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f, extra: ['message' => ['text' => 'data: a literal reference', 'content' => json_encode(['text' => 'literal', 'mediaKey' => 'sensitive-key', 'jpegThumbnail' => 'base64-thumbnail'])]]))->assertOk();
    $payload = UazapiInbox::sole()->payload;
    expect($payload['message']['text'])->toBe('data: a literal reference')->and($payload['message']['content'])->toBe(['text' => 'literal']);
});

test('connecting resumes the confirmed stage after quota deferral without recreating an instance', function () {
    $f = runtimeChat();
    config(['services.uazapi.admin_token' => 'fake-admin']);
    $f['connection']->update(['instance_token' => null, 'instance_id' => null]);
    Http::fake(['*/instance/create' => Http::response(['instance' => ['id' => 'new-instance', 'token' => 'new-token']]), '*/webhook' => Http::response(['ok' => true]), '*/instance/connect' => Http::response(['qrcode' => 'test-qr'])]);
    $response = $this->actingAs($f['user'])->postJson(route('workspaces.uazapi.connect', $f['workspace']))->assertStatus(202);
    $operation = ChatOperation::findOrFail($response->json('data.operation_id'));
    app()->call([new ProcessConnectionOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('pending')->and($operation->fresh()->payload['step'])->toBe('connect')->and($f['connection']->fresh()->instance_token)->toBe('new-token');
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    app()->call([new ProcessConnectionOperation($operation->id), 'handle']);
    expect($operation->fresh()->status)->toBe('completed');
    Http::assertSentCount(3);
});

test('local cursor pagination includes selected details outside the current page without UAZAPI calls', function () {
    $f = runtimeChat();
    $rows = [];
    for ($i = 0; $i < 202; $i++) {
        $rows[] = ['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $f['thread']->contact_id, 'channel' => 'whatsapp', 'external_chat_id' => 'pagination-'.$i, 'status' => 'bot', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    }
    DB::table('threads')->insert($rows);
    $url = route('workspaces.conversations.index', $f['workspace']);
    $page = $this->actingAs($f['user'])->getJson($url.'?thread_id='.$f['thread']->id)->assertOk()->assertJsonCount(200, 'data')->assertJsonPath('selected_thread.id', $f['thread']->id);
    $cursor = $page->json('next_cursor');
    expect($cursor)->not->toBeNull();
    $this->getJson($url.'?cursor='.urlencode($cursor))->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('next_cursor', null);
    $tag = $f['workspace']->tags()->create(['name' => 'Depois da primeira página', 'color' => '#16a34a']);
    $taggedContact = Contact::factory()->create(['workspace_id' => $f['workspace']->id]);
    $taggedContact->tags()->attach($tag->id, ['workspace_id' => $f['workspace']->id]);
    $taggedThread = Thread::factory()->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $taggedContact->id, 'last_message_at' => now()->subDay()]);
    $this->getJson($url.'?'.http_build_query(['tag_ids' => [$tag->id]]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $taggedThread->id);
    Http::assertNothingSent();
});

test('latest lead message releases replaced content and ignores outgoing messages', function () {
    $f = runtimeChat();
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'first'))->assertOk();
    $first = UazapiInbox::sole();
    app()->call([new ProcessInboundEvent($first->id), 'handle']);
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'second'))->assertOk();
    $second = UazapiInbox::latest('id')->first();
    app()->call([new ProcessInboundEvent($second->id), 'handle']);
    expect($first->fresh()->payload)->toBeNull();
    expect($second->fresh()->consumers)->toBe(1);
    expect($f['thread']->fresh()->metadata['last_lead_message']['message_id'])->toBe('second');
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'outbound', ['message' => ['fromMe' => true]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->value('id')), 'handle']);
    expect($f['thread']->fresh()->metadata['last_lead_message']['message_id'])->toBe('second');
});

test('AI groups accepted texts and keeps media ahead of later text', function () {
    $this->freezeSecond();
    $f = runtimeChat();
    runtimeAi($f);
    Http::fake(['https://api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'AI answer']]]]])]);
    $receive = function (string $id, array $message) use ($f): void {
        receiveRuntimeWebhook($f, runtimeWebhook($f, $id, ['message' => $message]))->assertOk();
        app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->value('id')), 'handle']);
    };
    $receive('group-1', ['text' => 'Primeira parte']);
    $this->travel(2)->seconds();
    $receive('group-2', ['text' => 'Segunda parte']);
    $receive('group-2', ['text' => 'Segunda parte']);
    $receive('group-media', ['messageType' => 'image']);
    $receive('group-3', ['text' => 'Depois da imagem']);

    $ids = FlowMessageBatch::orderBy('id')->pluck('id');
    expect($ids)->toHaveCount(3);
    $grouping = app(FlowMessageGrouping::class);
    $this->travel(6)->seconds();
    $grouping->process($ids[2]);
    Http::assertNothingSent();

    (new WorkspaceCapacity('ai'))->handle(new ProcessFlowMessageBatch($ids[0], true), fn ($job) => app()->call([$job, 'handle']));
    Http::assertSent(fn ($request) => data_get($request->data(), 'input.0.content.0.text') === "Primeira parte\nSegunda parte");
    expect(AiSession::sole()->message_count)->toBe(2);

    $transport = ChatOperation::where('kind', 'transport')->sole();
    Http::fake([
        '*/send/text' => Http::response(['id' => 'sent-group', 'status' => 'Sent']),
        '*/message/find' => Http::response(['messages' => [['id' => 'sent-group', 'status' => 'Sent', 'track_id' => $transport->track_id]]]),
    ]);
    app()->call([new ProcessChatOperation($transport->id), 'handle']);
    Cache::forget('chat-provider:connection:'.$f['connection']->id.':pace');
    app(AiSessionService::class)->reconcileSend(AiSession::sole()->id);
    expect(AiSession::sole()->execution->context)->not->toHaveKey('ai_pending_send');
    $grouping->process($ids[2]);
    $grouping->process($ids[1]);
    Queue::assertPushedOn('media', PrepareAiInput::class);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/responses'));
});

it('counts each assignment before pagination and independently of the selected tab', function () {
    $f = runtimeChat();
    Thread::factory()->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $f['thread']->contact_id, 'assigned_to_user_id' => null, 'status' => 'open']);
    $request = Request::create('/', 'GET', ['assignment' => 'mine', 'status' => 'open']);
    $request->setUserResolver(fn () => $f['user']);
    $response = app(ChatController::class)->index($request, $f['workspace'], app(ChatProjection::class));
    $data = $response->getData(true);
    expect($data['counts'])->toBe(['all' => 2, 'mine' => 1, 'unassigned' => 1]);
    expect($data['data'])->toHaveCount(1);
});

it('counts conversations beyond the page and applies the search to every tab', function () {
    $f = runtimeChat();
    $f['thread']->contact->update(['display_name' => 'BuscaUnica']);
    $otherContact = Contact::factory()->create(['workspace_id' => $f['workspace']->id, 'display_name' => 'Outro contato']);
    Thread::factory()->count(201)->create(['workspace_id' => $f['workspace']->id, 'uazapi_connection_id' => $f['connection']->id, 'contact_id' => $otherContact->id, 'assigned_to_user_id' => null]);
    $request = Request::create('/', 'GET');
    $request->setUserResolver(fn () => $f['user']);
    $controller = app(ChatController::class);
    $data = $controller->index($request, $f['workspace'], app(ChatProjection::class))->getData(true);
    expect($data['counts'])->toBe(['all' => 202, 'mine' => 1, 'unassigned' => 201]);
    expect($data['data'])->toHaveCount(200);
    $request->query->set('search', 'BuscaUnica');
    $data = $controller->index($request, $f['workspace'], app(ChatProjection::class))->getData(true);
    expect($data['counts'])->toBe(['all' => 1, 'mine' => 1, 'unassigned' => 0]);
});

test('phone replies open human attendance and hash releases human and manual pauses', function (string $text, array $content) {
    $f = runtimeChat();
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    $receive = function (string $id, array $message) use ($f): void {
        receiveRuntimeWebhook($f, runtimeWebhook($f, $id, ['message' => $message]))->assertOk();
        $inbox = UazapiInbox::latest('id')->first();
        app()->call([new ProcessInboundEvent($inbox->id), 'handle']);
        expect($inbox->fresh()->status)->toBe('processed');
    };
    $receive('phone-reply', ['fromMe' => true, 'wasSentByApi' => false, 'text' => '', 'messageType' => 'audio']);
    expect($f['thread']->fresh()->status)->toBe('open')
        ->and($f['thread']->fresh()->human_opened_at)->not->toBeNull();
    expect(DB::table('automation_pauses')->where('reason', 'human')->whereNull('released_at')->count())->toBe(1);
    $receive('phone-reply-again', ['fromMe' => true, 'wasSentByApi' => false, 'text' => 'Vou verificar']);
    expect(DB::table('automation_pauses')->where('reason', 'human')->whereNull('released_at')->count())->toBe(1);
    app(FlowAutomationControl::class)->pause($f['thread']->fresh(), $f['user']->id, null);
    $receive('customer-hash', ['text' => '#']);
    expect(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(2);
    $receive('phone-resume', ['fromMe' => true, 'wasSentByApi' => false, 'text' => $text, 'content' => $content]);
    expect($f['thread']->fresh()->status)->toBe('completed')
        ->and($f['thread']->fresh()->human_opened_at)->toBeNull()
        ->and(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(0);
    $context = AutomationContext::where('contact_id', $f['thread']->contact_id)->sole();
    expect(app(FlowExecutionManager::class)->blockers($context))->toBe([]);
})->with([
    'hash' => ['#', []],
    'embedded hash' => ['Finalizado # obrigado', []],
    'caption' => ['', ['caption' => 'Finalizado #']],
]);

test('API echoes leave human control unchanged', function (string $source, string $text) {
    $f = runtimeChat();
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    app(FlowAutomationControl::class)->pause($f['thread'], $f['user']->id, null);
    $extra = $source === 'provider' ? ['wasSentByApi' => true] : ['track_id' => 'known-send'];
    if ($source === 'tracked') {
        app(ChatOperations::class)->create($f['thread'], $f['user']->id, 'send', ['text' => $text, 'track_id' => 'known-send']);
    }
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'api-echo', ['message' => ['fromMe' => true, 'text' => $text, ...$extra]]))->assertOk();
    $inbox = UazapiInbox::sole();
    app()->call([new ProcessInboundEvent($inbox->id), 'handle']);
    expect($inbox->fresh()->status)->toBe('processed')
        ->and($f['thread']->fresh()->status)->toBe('bot')
        ->and($f['thread']->fresh()->human_opened_at)->toBeNull()
        ->and(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(1);
})->with(['provider', 'tracked'])->with(['Resposta', '#']);

test('ambiguous outgoing origins preserve attendance and automation pauses', function (array $origin) {
    $f = runtimeChat();
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    app(FlowAutomationControl::class)->pause($f['thread'], $f['user']->id, null);
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'ambiguous', ['message' => ['fromMe' => true, 'text' => '#', ...$origin]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect($f['thread']->fresh()->status)->toBe('bot')
        ->and($f['thread']->fresh()->human_opened_at)->toBeNull()
        ->and(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(1);
})->with([
    'missing' => [[]],
    'null' => [['wasSentByApi' => null]],
    'empty' => [['wasSentByApi' => '']],
    'invalid' => [['wasSentByApi' => 'unknown']],
    'unknown track' => [['wasSentByApi' => false, 'track_id' => 'unexplained']],
    'unknown alternate track' => [['wasSentByApi' => false, 'trackId' => 'unexplained']],
]);

test('persisted app sends recognize echoes without API flags or tracking IDs', function (string $identity) {
    $f = runtimeChat();
    app(TransportContext::class)->direct = true;
    Http::fake(['*/send/text' => Http::response(['id' => 'app-record', 'messageid' => 'app-whatsapp'])]);
    app(UazapiClient::class)->sendText($f['connection'], $f['thread']->external_chat_id, '#', 'app-track');
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    app(FlowAutomationControl::class)->pause($f['thread'], $f['user']->id, null);
    $extra = match ($identity) {
        'provider' => ['id' => 'app-record', 'messageid' => 'app-whatsapp'],
        'whatsapp' => ['id' => 'app-whatsapp', 'messageid' => 'app-whatsapp'],
        'track' => ['track_id' => 'app-track'],
        'alternate track' => ['trackId' => 'app-track'],
    };
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'echo', ['message' => ['fromMe' => true, 'wasSentByApi' => false, 'text' => '#', ...$extra]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect($f['thread']->fresh()->status)->toBe('bot')
        ->and(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(1)
        ->and(Message::sole()->metadata['sent_by_app'])->toBeTrue();
})->with(['provider', 'whatsapp', 'track', 'alternate track']);

test('an outgoing webhook arriving before the send response cannot take over attendance', function () {
    $f = runtimeChat();
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    app(FlowAutomationControl::class)->pause($f['thread'], $f['user']->id, null);
    app(TransportContext::class)->direct = true;
    Http::fake(['*/send/text' => function () use ($f) {
        receiveRuntimeWebhook($f, runtimeWebhook($f, 'early-echo', ['message' => ['fromMe' => true, 'wasSentByApi' => false, 'text' => '#']]))->assertOk();
        app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);

        return Http::response(['id' => 'early-echo', 'messageid' => 'early-echo', 'status' => 'sent']);
    }]);
    app(UazapiClient::class)->sendText($f['connection'], $f['thread']->external_chat_id, '#', 'early-track');
    expect($f['thread']->fresh()->status)->toBe('bot')
        ->and(DB::table('automation_pauses')->whereNull('released_at')->count())->toBe(1)
        ->and(Message::count())->toBe(1);
});

test('explicit phone replies work without history capture and payloads cannot claim app origin', function (bool $capture) {
    config(['chat.history_capture_enabled' => $capture]);
    $f = runtimeChat();
    $f['thread']->update(['status' => 'bot', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'phone', ['message' => [
        'fromMe' => true, 'wasSentByApi' => false, 'sent_by_app' => true, 'metadata' => ['sent_by_app' => true],
    ]]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect($f['thread']->fresh()->status)->toBe('open')
        ->and(DB::table('automation_pauses')->where('reason', 'human')->whereNull('released_at')->count())->toBe(1);
})->with([false, true]);

test('phone takeover interrupts active AI and resume preserves other contacts pauses', function () {
    $f = runtimeChat();
    $a = runtimeAi($f);
    $other = runtimeChat();
    app(FlowAutomationControl::class)->pause($other['thread'], $other['user']->id, null);
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'takeover', ['message' => ['fromMe' => true, 'wasSentByApi' => false]]))->assertOk();
    $inbox = UazapiInbox::latest('id')->first();
    app()->call([new ProcessInboundEvent($inbox->id), 'handle']);
    app()->call([new ProcessInboundEvent($inbox->id), 'handle']);
    expect($inbox->fresh()->status)->toBe('processed')
        ->and($a['execution']->fresh()->status)->toBe('interrupted')
        ->and($f['thread']->fresh()->assigned_to_user_id)->toBe($f['user']->id);
    receiveRuntimeWebhook($f, runtimeWebhook($f, 'release', ['message' => ['fromMe' => true, 'wasSentByApi' => false, 'text' => '#']]))->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->value('id')), 'handle']);
    expect($f['thread']->fresh()->assigned_to_user_id)->toBeNull()
        ->and($f['thread']->fresh()->last_assigned_to_user_id)->toBe($f['user']->id)
        ->and($a['execution']->fresh()->status)->toBe('interrupted');
    expect(DB::table('automation_pauses')->where('contact_id', $other['thread']->contact_id)->whereNull('released_at')->count())->toBe(1);
});

test('24h window uses inbound time at the exact boundary and filters counts', function () {
    $this->travelTo(now()->utc()->startOfSecond());
    $f = runtimeChat();
    $foreign = runtimeChat();
    $foreign['thread']->update(['last_inbound_at' => now()]);
    Http::fake();
    $url = route('workspaces.conversations.index', $f['workspace']);
    $this->actingAs($f['user']);
    foreach ([23 => 'active', 24 => 'inactive', 25 => 'inactive', 0 => 'inactive'] as $hours => $expected) {
        $f['thread']->update([
            'last_inbound_at' => $hours ? now()->subHours($hours) : null,
            'last_message_at' => now(),
            'last_message_direction' => 'outbound',
        ]);
        foreach (['all', 'active', 'inactive'] as $window) {
            $count = $window === 'all' || $window === $expected ? 1 : 0;
            $this->getJson($url.'?window_24h='.$window)->assertOk()
                ->assertJsonCount($count, 'data')
                ->assertJsonPath('counts.all', $count)
                ->assertJsonPath('counts.mine', $count);
        }
    }
    $this->getJson($url.'?window_24h=invalid')->assertUnprocessable();
    $this->getJson($url.'?window_24h[]=active')->assertUnprocessable();
    Http::assertNothingSent();
});

test('24h window renews only on inbound messages and is serialized in realtime', function () {
    $f = runtimeChat();
    $f['thread']->update(['last_inbound_at' => now()->subHours(25)]);
    $projection = app(ChatProjection::class);
    $message = ['chatid' => $f['thread']->external_chat_id, 'messageTimestamp' => now()->timestamp * 1000, 'id' => 'window-out', 'fromMe' => true];
    $projection->sync($f['connection'], [], $message);
    $url = route('workspaces.conversations.index', $f['workspace']).'?window_24h=active';
    $this->actingAs($f['user'])->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    $projection->sync($f['connection'], [], array_replace($message, ['id' => 'window-in', 'fromMe' => false]));
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('counts.all', 1);
    app(ChatPublisher::class)->thread($f['thread']->id);
    Event::assertDispatched(ChatUpdate::class, fn ($event) => $event->broadcastWith()['type'] === 'conversation.changed'
        && ! empty($event->broadcastWith()['data']['last_inbound_at']));
});
