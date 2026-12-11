<?php

namespace App\Jobs\Chat;

use App\Http\Controllers\Workspace\UazapiChatController;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\UazapiInbox;
use App\Queue\Middleware\WorkspaceCapacity;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Chat\ChatProjection;
use App\Services\Chat\ChatPublisher;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Chat\WhatsAppHumanControl;
use App\Services\Chat\WhatsAppJid;
use App\Services\Contacts\InternationalPhone;
use App\Services\Flows\FlowInboundProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessInboundEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 0;

    public int $timeout = 30;

    public function __construct(public int $inboxId)
    {
        $this->onQueue('inbound');
    }

    public function middleware(): array
    {
        return [new WorkspaceCapacity('inbound')];
    }

    public function workspaceId(): ?int
    {
        return UazapiInbox::whereKey($this->inboxId)->value('workspace_id');
    }

    public function handle(ChatProjection $projection, ChatPublisher $publisher, FlowInboundProcessor $flows): void
    {
        $inbox = UazapiInbox::find($this->inboxId);
        if (! $inbox || $inbox->status !== 'pending') {
            return;
        }
        if ($inbox->expires_at->isPast()) {
            $inbox->update(['status' => 'expired', 'decision' => 'expired', 'payload' => null]);

            return;
        }
        $lock = Cache::lock('chat-inbound:'.$inbox->uazapi_connection_id.':'.hash('sha256', $inbox->chat_id), 40);
        if (! $lock->get()) {
            $this->release(1);

            return;
        }
        try {
            // Enforce acceptance order even when a later job acquires the lock first.
            if (UazapiInbox::where('uazapi_connection_id', $inbox->uazapi_connection_id)->where('chat_id', $inbox->chat_id)->where('id', '<', $inbox->id)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
                $this->release(1);

                return;
            }
            if ($inbox->event_type === 'messages' && UazapiInbox::where('uazapi_connection_id', $inbox->uazapi_connection_id)->where('event_type', 'connection')->where('id', '<', $inbox->id)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
                $this->release(1);

                return;
            }
            $publisher->begin();
            DB::transaction(function () use ($inbox, $projection, $publisher, $flows): void {
                $inbox = UazapiInbox::whereKey($inbox->id)->lockForUpdate()->firstOrFail();
                if ($inbox->status !== 'pending') {
                    return;
                }
                $connection = UazapiConnection::findOrFail($inbox->uazapi_connection_id);
                $payload = $inbox->payload ?? [];
                $decision = 'ignored';
                if ($inbox->event_type === 'connection') {
                    $raw = strtolower((string) (data_get($payload, 'instance.status') ?? (is_string($payload['status'] ?? null) ? $payload['status'] : '')));
                    if (in_array($raw, ['connected', 'open', 'online', 'disconnected', 'close', 'offline', 'connecting'], true)) {
                        $connected = in_array($raw, ['connected', 'open', 'online'], true);
                        $phone = app(InternationalPhone::class)->normalize($payload['owner'] ?? data_get($payload, 'instance.phone'));
                        app(ChatConnectionAccess::class)->webhook(
                            $connection, $connected ? 'connected' : ($raw === 'connecting' ? 'connecting' : 'disconnected'),
                            ['phone' => $phone ?? $connection->phone], $inbox->accepted_at ?? $inbox->created_at,
                        );
                        $decision = 'connection_updated';
                    }
                } elseif ($inbox->event_type === 'messages' || $inbox->event_type === 'chats') {
                    $message = $inbox->event_type === 'messages' ? ($payload['message'] ?? []) : null;
                    $timestamp = $message ? $projection->timestamp($message['messageTimestamp'] ?? null) : null;
                    $rawTimestamp = $message['messageTimestamp'] ?? null;
                    $milliseconds = (is_int($rawTimestamp) || is_string($rawTimestamp)) && preg_match('/^[0-9]{13}$/D', (string) $rawTimestamp);
                    $fromMe = $message['fromMe'] ?? data_get($message, 'key.fromMe');
                    $messageChat = $message['chatid'] ?? data_get($message, 'key.remoteJid');
                    $eligible = $message && $connection->activated_at && $milliseconds && $timestamp && $timestamp->gte($connection->activated_at)
                        && is_bool($fromMe) && is_string($messageChat) && $messageChat === $inbox->chat_id && ! ($message['isGroup'] ?? false) && ! ($payload['chat']['wa_isGroup'] ?? false);
                    $decision = match (true) {
                        ! $message && $inbox->event_type === 'chats' => 'chat_unknown',
                        ! $message => 'message_missing',
                        ! $connection->activated_at => 'not_activated',
                        ! $milliseconds || ! $timestamp => 'invalid_timestamp',
                        $timestamp->lt($connection->activated_at) => 'before_activation',
                        ! is_bool($fromMe) => 'invalid_direction',
                        ! is_string($messageChat) || $messageChat !== $inbox->chat_id => 'invalid_chat',
                        ($message['isGroup'] ?? false) || ($payload['chat']['wa_isGroup'] ?? false) => 'group_message',
                        ! $fromMe && ! app(WhatsAppJid::class)->isIndividual($messageChat) => 'unsupported_jid',
                        default => 'unprojectable',
                    };
                    $thread = null;
                    if (! $message || $eligible) {
                        $thread = $projection->sync($connection, $payload['chat'] ?? [], $message, (bool) ($eligible && ! $fromMe));
                    }
                    if ($thread) {
                        $decision = ! $message ? 'chat_updated' : ($fromMe ? 'outbound_known' : 'inbound_projected');
                    } elseif ($eligible && $fromMe) {
                        $decision = 'outbound_unknown';
                    }
                    if ($thread && $message) {
                        $persistence = app(MessagePersistenceService::class);
                        $stored = $persistence->store($thread, $message);
                        $serialized = $stored ? $persistence->serialize($stored, $thread) : app(UazapiChatController::class)->transientMessage($message, $connection->workspace, $thread);
                        $publisher->send($connection->workspace_id, 'message.received', $serialized, $thread->id);
                        if ($fromMe) {
                            app(WhatsAppHumanControl::class)->handle($thread, $message, $stored);
                        } else {
                            $flows->handle($connection, $thread, $message, $inbox->id);
                        }
                    }
                } elseif ($inbox->event_type === 'messages_update') {
                    $ids = data_get($payload, 'event.MessageIDs', []);
                    $state = strtolower((string) ($payload['state'] ?? data_get($payload, 'event.Type') ?? ''));
                    $thread = Thread::where('uazapi_connection_id', $connection->id)->where('external_chat_id', $inbox->chat_id)->first();
                    $decision = $thread ? 'receipt_known' : 'receipt_unknown';
                    if ($thread && is_array($ids) && in_array($state, ['sent', 'delivered', 'read', 'played', 'failed'], true)) {
                        app(MessagePersistenceService::class)->receipts($thread, $ids, $state);
                        $publisher->send($connection->workspace_id, 'message.status', ['ids' => array_values(array_filter($ids, 'is_string')), 'status' => $state], $thread->id);
                    }
                }
                $connection->update(['chat_last_webhook_at' => now()]);
                $inbox->refresh();
                $inbox->update(['status' => 'processed', 'decision' => $decision, 'payload' => $inbox->consumers > 0 ? $inbox->payload : null]);
            }, 3);
            // Publish only after durable domain work and downstream job dispatches have committed.
            $lock->release();
            $publisher->flush();
        } catch (\Throwable $error) {
            // Do not let queue exceptions capture decrypted arguments or provider content.
            $inbox->update(['status' => 'failed', 'decision' => 'processing_failed']);
            Log::error('Inbound processing failed.', ['inbox_id' => $inbox->id, 'exception_type' => $error::class]);
        } finally {
            $publisher->discard();
            $lock->release();
        }
    }
}
