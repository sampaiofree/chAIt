<?php

namespace App\Services\Chat;

use App\Jobs\Chat\SyncChatHistory;
use App\Models\Message;
use App\Models\Thread;
use Illuminate\Support\Facades\Cache;

class ChatHistory
{
    public function page(Thread $thread, ?string $cursor = null, ?string $track = null): array
    {
        $query = Message::where('workspace_id', $thread->workspace_id)->where('thread_id', $thread->id)
            ->where('uazapi_connection_id', $thread->uazapi_connection_id)->whereNotNull('sent_at');
        if ($cursor) {
            $decoded = json_decode(base64_decode($cursor, true) ?: '', true);
            abort_unless(is_array($decoded) && isset($decoded['at'], $decoded['id']) && is_int($decoded['id']) && $decoded['id'] > 0 && is_string($decoded['at']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/D', $decoded['at']), 422);
            validator(['at' => $decoded['at']], ['at' => ['required', 'date']])->validate();
            $query->whereRaw('(sent_at, id) < (?, ?)', [$decoded['at'], $decoded['id']]);
        }
        if ($track) {
            $query->where('track_id', $track);
        }
        $size = max(1, min(100, (int) config('chat.history_page_size', 50)));
        $rows = $query->orderByDesc('sent_at')->orderByDesc('id')->limit($size + 1)->get();
        $more = $rows->count() > $size;
        $rows = $rows->take($size);
        $last = $rows->last();
        $next = $more && $last ? base64_encode(json_encode(['at' => $last->sent_at->format('Y-m-d H:i:s.u'), 'id' => $last->id])) : null;
        $persistence = app(MessagePersistenceService::class);

        return ['data' => $rows->reverse()->map(fn ($message) => $persistence->serialize($message, $thread))->values(),
            'next_cursor' => $next, 'history_limited' => false, 'read_version' => (int) $thread->unread_version];
    }

    public function requestSync(Thread $thread, int $userId): void
    {
        if (! config('chat.history_sync_enabled') || ! config('chat.history_capture_enabled') || $thread->uazapiConnection?->status !== 'connected') {
            return;
        }
        $key = 'chat-history-cooldown:'.$thread->workspace_id.':'.$thread->id;
        try {
            if (! Cache::add($key, true, max(1, config('chat.history_sync_cooldown', 60)))) {
                return;
            }
            // Explicit Redis connection prevents QUEUE_CONNECTION=sync from blocking local reads.
            SyncChatHistory::dispatch($thread->id, $thread->workspace_id, $thread->uazapi_connection_id, $userId, now()->timestamp)->afterCommit();
        } catch (\Throwable) {
            try {
                Cache::forget($key);
            } catch (\Throwable) {
                // An unavailable cache must not turn a local read into an error.
            }
            // Local history remains available when the queue is unavailable.
        }
    }
}
