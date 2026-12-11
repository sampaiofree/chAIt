<?php

namespace App\Jobs\Chat;

use App\Models\Thread;
use App\Models\User;
use App\Queue\Middleware\LowPriorityCapacity;
use App\Services\Chat\ChatPublisher;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Chat\TransportContext;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class SyncChatHistory implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 20;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public int $threadId, public int $workspaceId, public int $connectionId, public int $userId, public int $requestedAt)
    {
        $this->onConnection('redis')->onQueue('history');
    }

    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->connectionId.':'.$this->threadId;
    }

    public function middleware(): array
    {
        return [new LowPriorityCapacity];
    }

    public function handle(UazapiClient $client, MessagePersistenceService $persistence): void
    {
        if (! config('chat.history_sync_enabled') || now()->timestamp - $this->requestedAt > 180) {
            return;
        }
        $thread = Thread::whereKey($this->threadId)->where('workspace_id', $this->workspaceId)->where('uazapi_connection_id', $this->connectionId)->first();
        $user = User::find($this->userId);
        if (! $thread || ! $user?->canAccessWorkspace($thread->workspace) || ! $user->membershipFor($thread->workspace)?->canSeeThread($thread) || $thread->uazapiConnection?->status !== 'connected') {
            return;
        }
        $lease = null;
        for ($slot = 0; $slot < max(1, config('chat.history_sync_concurrency', 1)); $slot++) {
            $candidate = Cache::lock('chat-history-workspace:'.$this->workspaceId.':'.$slot, 90);
            if ($candidate->get()) {
                $lease = $candidate;
                break;
            }
        }
        if (! $lease) {
            $this->release(random_int(3, 8));

            return;
        }
        $context = app(TransportContext::class);
        $context->background = true;
        try {
            // HTTP happens outside database transactions and never creates domain entities.
            $response = $client->messages($thread->uazapiConnection, $thread->external_chat_id, interactive: false, limit: max(1, min(100, config('chat.history_sync_limit', 100))));
            $items = $response['messages'] ?? $response['data'] ?? $response['items'] ?? (array_is_list($response) ? $response : []);
            foreach (array_slice(is_array($items) ? $items : [], 0, min(100, config('chat.history_sync_limit', 100))) as $item) {
                if (! is_array($item) || ($item['chatid'] ?? data_get($item, 'key.remoteJid')) !== $thread->external_chat_id) {
                    continue;
                }
                $message = $persistence->store($thread, $item);
                if ($message) {
                    app(ChatPublisher::class)->send($this->workspaceId, 'message.received', $persistence->serialize($message, $thread), $thread->id);
                }
            }
            Cache::add('chat-history-syncs:'.$this->workspaceId, 0, 3600);
            Cache::increment('chat-history-syncs:'.$this->workspaceId);
        } catch (UazapiDeferredException $error) {
            $this->release($error->reason === 'read_error' ? 30 : max(3, $error->delay));
        } catch (\Throwable) {
            Cache::add('chat-history-failures:'.$this->workspaceId, 0, 3600);
            Cache::increment('chat-history-failures:'.$this->workspaceId);
        } finally {
            $context->background = false;
            $lease->release();
        }
    }
}
