<?php

namespace App\Services\Chat;

use App\Jobs\Chat\SyncChatHistory;
use App\Models\Message;
use App\Models\Thread;
use Illuminate\Support\Facades\Cache;

class ChatHistory
{
    public function page(Thread $thread, ?string $cursor = null, ?string $track = null, ?string $windowCursor = null): array
    {
        $query = Message::where('workspace_id', $thread->workspace_id)->where('thread_id', $thread->id)
            ->where('uazapi_connection_id', $thread->uazapi_connection_id)->whereNotNull('sent_at');
        abort_if($windowCursor && ($cursor || $track), 422);
        if ($cursor) {
            $decoded = $this->decodeCursor($cursor);
            $query->whereRaw('(sent_at, id) < (?, ?)', [$decoded['at'], $decoded['id']]);
        }
        if ($track) {
            $query->where('track_id', $track);
        }
        $size = max(1, min(100, (int) config('chat.history_page_size', 50)));
        $shifted = false;
        if ($windowCursor) {
            $decoded = $this->decodeCursor($windowCursor);
            // Reconcile the displayed interval in one bounded read, including backfills
            // between earlier pages. Keep the older end when the window fills.
            $rows = (clone $query)->whereRaw('(sent_at, id) >= (?, ?)', [$decoded['at'], $decoded['id']])
                ->orderBy('sent_at')->orderBy('id')->limit(1001)->get();
            if ($rows->count() < $size) {
                return $this->page($thread);
            }
            $shifted = $rows->count() > 1000;
            $rows = $rows->take(1000);
            $oldest = $rows->first();
            $more = (clone $query)->whereRaw('(sent_at, id) < (?, ?)', [$oldest->sent_at->format('Y-m-d H:i:s.u'), $oldest->id])->exists();
        } else {
            $rows = $query->orderByDesc('sent_at')->orderByDesc('id')->limit($size + 1)->get();
            $more = $rows->count() > $size;
            $rows = $rows->take($size)->reverse()->values();
            $oldest = $rows->first();
        }
        $boundary = $oldest ? base64_encode(json_encode(['at' => $oldest->sent_at->format('Y-m-d H:i:s.u'), 'id' => $oldest->id])) : null;
        $persistence = app(MessagePersistenceService::class);

        return ['data' => $rows->map(fn ($message) => $persistence->serialize($message, $thread))->values(),
            'next_cursor' => $more ? $boundary : null, 'window_cursor' => $boundary, 'window_shifted' => $shifted,
            ...$this->syncState($thread), 'read_version' => (int) $thread->unread_version];
    }

    public function syncState(Thread $thread): array
    {
        try {
            $state = Cache::get($this->stateKey($thread), []);
            $status = $state['status'] ?? 'not_requested';
            if ($status === 'pending' && now()->timestamp - ($state['requested_at'] ?? 0) > 180) {
                $status = 'failed';
            }
        } catch (\Throwable) {
            $state = [];
            $status = 'unknown';
        }
        if (! config('chat.history_sync_enabled') || ! config('chat.history_capture_enabled')) {
            $status = 'disabled';
        } elseif ($thread->uazapiConnection?->status !== 'connected') {
            $status = 'disconnected';
        }

        return ['history_sync_status' => $status, 'history_limited' => (bool) ($state['limited'] ?? false)];
    }

    public function recordSync(Thread $thread, string $status, ?bool $limited = null): void
    {
        try {
            $previous = Cache::get($this->stateKey($thread), []);
            Cache::put($this->stateKey($thread), ['status' => $status,
                'limited' => $limited ?? ($previous['limited'] ?? false), 'requested_at' => now()->timestamp], 86400);
        } catch (\Throwable) {
            // Sync metadata is optional; Redis failure must not block local history.
        }
    }

    private function stateKey(Thread $thread): string
    {
        return 'chat-history-state:'.$thread->workspace_id.':'.$thread->uazapi_connection_id.':'.$thread->id;
    }

    private function decodeCursor(string $cursor): array
    {
        $decoded = json_decode(base64_decode($cursor, true) ?: '', true);
        abort_unless(is_array($decoded) && isset($decoded['at'], $decoded['id']) && is_int($decoded['id']) && $decoded['id'] > 0 && is_string($decoded['at']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/D', $decoded['at']), 422);
        validator(['at' => $decoded['at']], ['at' => ['required', 'date']])->validate();

        return $decoded;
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
            $this->recordSync($thread, 'pending');
            // Explicit Redis connection prevents QUEUE_CONNECTION=sync from blocking local reads.
            SyncChatHistory::dispatch($thread->id, $thread->workspace_id, $thread->uazapi_connection_id, $userId, now()->timestamp)->afterCommit();
        } catch (\Throwable) {
            $this->recordSync($thread, 'failed');
            try {
                Cache::forget($key);
            } catch (\Throwable) {
                // An unavailable cache must not turn a local read into an error.
            }
            // Local history remains available when the queue is unavailable.
        }
    }
}
