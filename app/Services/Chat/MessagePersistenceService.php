<?php

namespace App\Services\Chat;

use App\Models\Message;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Services\Contacts\ContactReset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MessagePersistenceService
{
    private const STATES = ['draft' => 0, 'deferred' => 1, 'queued' => 1, 'pending' => 1, 'confirmation_pending' => 1, 'failed' => 2, 'inbound' => 3, 'sent' => 3, 'delivered' => 4, 'read' => 5, 'played' => 6];

    public function nextStatus(string $previous, string $incoming): string
    {
        if ($incoming === 'failed') {
            return in_array($previous, ['delivered', 'read', 'played'], true) ? $previous : 'failed';
        }
        if ($previous === 'failed' && ! in_array($incoming, ['delivered', 'read', 'played'], true)) {
            return 'failed';
        }
        if (! isset(self::STATES[$incoming])) {
            return $previous;
        }

        return (self::STATES[$incoming] >= (self::STATES[$previous] ?? -1)) ? $incoming : $previous;
    }

    private function identity(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= 191 ? $value : null;
    }

    public function store(Thread $thread, array $data, bool $receiptOnly = false, bool $sentByApp = false): ?Message
    {
        if (! config('chat.history_capture_enabled')) {
            return null;
        }
        $chat = $data['chatid'] ?? data_get($data, 'key.remoteJid');
        if ($chat !== null && $chat !== $thread->external_chat_id) {
            return null;
        }
        $provider = $this->identity($data['id'] ?? null);
        $external = $this->identity($data['messageid'] ?? data_get($data, 'key.id')) ?? $provider;
        $track = $this->identity($data['track_id'] ?? $data['trackId'] ?? null);
        if (! $external && ! $track) {
            return null;
        }
        $time = app(ChatProjection::class)->timestamp($data['messageTimestamp'] ?? $data['timestamp'] ?? $data['createdAt'] ?? null);

        return DB::transaction(function () use ($thread, $data, $receiptOnly, $sentByApp, $provider, $external, $track, $time) {
            $reset = app(ContactReset::class);
            $reset->lock($thread->workspace_id, (string) $thread->external_chat_id);
            $current = Thread::whereKey($thread->id)->where('workspace_id', $thread->workspace_id)
                ->where('uazapi_connection_id', $thread->uazapi_connection_id)->lockForUpdate()->first();
            if (! $current || ! $current->uazapi_connection_id || ! UazapiConnection::whereKey($current->uazapi_connection_id)->where('workspace_id', $current->workspace_id)->exists()) {
                return null;
            }
            $cutoff = $reset->cutoff($current->workspace_id, (string) $current->external_chat_id);
            if ($cutoff && $time && $time->lte($cutoff)) {
                return null;
            }
            $rows = Message::where('workspace_id', $current->workspace_id)->where('thread_id', $current->id)
                ->where('uazapi_connection_id', $current->uazapi_connection_id)
                ->where(function ($q) use ($provider, $external, $track) {
                    if ($external) {
                        $q->orWhere('external_message_id', $external)->orWhere('provider_message_id', $external);
                    }
                    if ($provider) {
                        $q->orWhere('provider_message_id', $provider)->orWhere('external_message_id', $provider);
                    }
                    if ($track) {
                        $q->orWhere('track_id', $track);
                    }
                })->orderBy('id')->get();
            if ($cutoff && ! $time && (! $rows->first()?->sent_at || $rows->first()->sent_at->lte($cutoff))) {
                return null;
            }
            $message = $rows->first() ?? new Message([
                'workspace_id' => $current->workspace_id, 'thread_id' => $current->id,
                'uazapi_connection_id' => $current->uazapi_connection_id, 'contact_id' => $current->contact_id,
                'direction' => 'outbound', 'message_type' => 'text', 'lifecycle_status' => 'queued',
            ]);
            foreach ($rows->skip(1) as $duplicate) {
                $message->lifecycle_status = $this->nextStatus($message->lifecycle_status, $duplicate->lifecycle_status);
                foreach (['body', 'sent_at', 'external_message_id', 'provider_message_id', 'track_id'] as $field) {
                    $message->$field ??= $duplicate->$field;
                }
                $message->metadata = array_merge($duplicate->metadata ?? [], $message->metadata ?? []);
                $duplicate->delete();
            }
            if ($receiptOnly && ! $message->exists && $cutoff) {
                return null;
            }
            $this->fillMessage($message, $data, $provider, $external, $track, $time, $receiptOnly);
            if ($sentByApp) {
                $message->metadata = [...($message->metadata ?? []), 'sent_by_app' => true];
            }
            $message->save();

            return $message;
        }, 3);
    }

    /** Persist a bounded provider snapshot without publishing live-message side effects. */
    public function storeHistory(Thread $thread, array $items): bool
    {
        if (! config('chat.history_capture_enabled')) {
            return false;
        }
        $prepared = [];
        $identities = [];
        $tracks = [];
        foreach ($items as $data) {
            if (! is_array($data) || ($data['chatid'] ?? data_get($data, 'key.remoteJid')) !== $thread->external_chat_id) {
                continue;
            }
            $provider = $this->identity($data['id'] ?? null);
            $external = $this->identity($data['messageid'] ?? data_get($data, 'key.id')) ?? $provider;
            $track = $this->identity($data['track_id'] ?? $data['trackId'] ?? null);
            if (! $external && ! $track) {
                continue;
            }
            $time = app(ChatProjection::class)->timestamp($data['messageTimestamp'] ?? $data['timestamp'] ?? $data['createdAt'] ?? null);
            $prepared[] = compact('data', 'provider', 'external', 'track', 'time');
            array_push($identities, ...array_filter([$provider, $external]));
            if ($track) {
                $tracks[] = $track;
            }
        }
        if (! $prepared) {
            return false;
        }

        return DB::transaction(function () use ($thread, $prepared, $identities, $tracks) {
            // Same lock order as live persistence and contact deletion, once for the entire batch.
            $reset = app(ContactReset::class);
            $reset->lock($thread->workspace_id, (string) $thread->external_chat_id);
            $current = Thread::whereKey($thread->id)->where('workspace_id', $thread->workspace_id)
                ->where('uazapi_connection_id', $thread->uazapi_connection_id)->lockForUpdate()->first();
            if (! $current || ! $current->uazapi_connection_id || ! UazapiConnection::whereKey($current->uazapi_connection_id)->where('workspace_id', $current->workspace_id)->exists()) {
                return false;
            }
            $cutoff = $reset->cutoff($current->workspace_id, (string) $current->external_chat_id);
            $identities = array_values(array_unique($identities));
            $rows = Message::where('workspace_id', $current->workspace_id)->where('thread_id', $current->id)
                ->where('uazapi_connection_id', $current->uazapi_connection_id)
                ->where(fn ($q) => $q->whereIn('external_message_id', $identities)->orWhereIn('provider_message_id', $identities)->orWhereIn('track_id', array_values(array_unique($tracks))))
                ->orderBy('id')->get()->all();
            $deleted = [];
            foreach ($prepared as ['data' => $data, 'provider' => $provider, 'external' => $external, 'track' => $track, 'time' => $time]) {
                if ($cutoff && $time && $time->lte($cutoff)) {
                    continue;
                }
                $matches = array_filter($rows, fn ($message) => ($external && in_array($external, [$message->external_message_id, $message->provider_message_id], true))
                    || ($provider && in_array($provider, [$message->external_message_id, $message->provider_message_id], true))
                    || ($track && $message->track_id === $track));
                $message = $matches ? reset($matches) : null;
                if ($cutoff && ! $time && (! $message?->sent_at || $message->sent_at->lte($cutoff))) {
                    continue;
                }
                if (! $message) {
                    $message = new Message([
                        'workspace_id' => $current->workspace_id, 'thread_id' => $current->id,
                        'uazapi_connection_id' => $current->uazapi_connection_id, 'contact_id' => $current->contact_id,
                        'direction' => 'outbound', 'message_type' => 'text', 'lifecycle_status' => 'queued',
                    ]);
                    $rows[] = $message;
                }
                foreach (array_slice($matches, 1, null, true) as $key => $duplicate) {
                    $message->lifecycle_status = $this->nextStatus($message->lifecycle_status, $duplicate->lifecycle_status);
                    foreach (['body', 'sent_at', 'external_message_id', 'provider_message_id', 'track_id'] as $field) {
                        $message->$field ??= $duplicate->$field;
                    }
                    $message->metadata = array_merge($duplicate->metadata ?? [], $message->metadata ?? []);
                    if ($duplicate->exists) {
                        $deleted[] = $duplicate->id;
                    }
                    unset($rows[$key]);
                }
                $this->fillMessage($message, $data, $provider, $external, $track, $time);
            }
            $inserts = [];
            $updates = [];
            foreach ($rows as $message) {
                if ($message->exists && ! $message->isDirty()) {
                    continue;
                }
                $message->updateTimestamps();
                if ($message->exists) {
                    $updates[] = $message->getAttributes();
                } else {
                    // All rows have identical columns, including optional identities and content.
                    $inserts[] = array_replace(array_fill_keys(['external_message_id', 'provider_message_id', 'track_id', 'body'], null), $message->getAttributes());
                }
            }
            if ($deleted) {
                DB::table('messages')->whereIn('id', $deleted)->delete();
            }
            if ($updates) {
                DB::table('messages')->upsert($updates, ['id'], [
                    'external_message_id', 'provider_message_id', 'track_id', 'lifecycle_status',
                    'body', 'message_type', 'direction', 'sent_at', 'metadata', 'updated_at',
                ]);
            }
            if ($inserts) {
                DB::table('messages')->insert($inserts);
            }

            return (bool) ($deleted || $updates || $inserts);
        }, 3);
    }

    private function fillMessage(Message $message, array $data, ?string $provider, ?string $external, ?string $track, ?Carbon $time, bool $receiptOnly = false): void
    {
        if (! $receiptOnly || ! $message->external_message_id) {
            $message->external_message_id = ($external === $message->provider_message_id && $message->external_message_id)
                ? $message->external_message_id : ($external ?? $message->external_message_id);
        }
        // A receipt's ID may be the WhatsApp ID; it must not replace the provider's record ID.
        if (! $receiptOnly) {
            if ($provider !== $message->external_message_id || ! $message->provider_message_id) {
                $message->provider_message_id = $provider ?? $message->provider_message_id;
            }
        }
        $message->track_id = $track ?? $message->track_id;
        $message->lifecycle_status = $this->nextStatus($message->lifecycle_status, strtolower((string) ($data['status'] ?? 'sent')));
        if (! $receiptOnly) {
            $content = $data['content'] ?? [];
            if (is_string($content)) {
                $content = json_decode($content, true) ?? $content;
            }
            $type = strtolower((string) ($data['messageType'] ?? $data['type'] ?? $message->message_type));
            $body = $data['text'] ?? $data['caption'] ?? data_get($content, 'text') ?? data_get($content, 'conversation')
                ?? data_get($content, 'extendedTextMessage.text') ?? data_get($content, 'caption')
                ?? data_get($content, 'imageMessage.caption') ?? data_get($content, 'videoMessage.caption')
                ?? data_get($content, 'documentMessage.caption') ?? (is_string($content) && in_array($type, ['text', 'conversation', 'extendedtextmessage', 'extended_text_message'], true) ? $content : null);
            $message->body = is_string($body) && ! str_starts_with($body, 'data:') ? $body : $message->body;
            $message->message_type = mb_substr($type, 0, 32);
            $direction = $data['fromMe'] ?? data_get($data, 'key.fromMe');
            if (is_bool($direction) || (! $message->exists && ! $message->sent_at)) {
                $message->direction = $direction ? 'outbound' : 'inbound';
            }
            $message->sent_at = $time ?? $message->sent_at ?? now();
            $audio = data_get($content, 'audioMessage') ?? data_get($content, 'audio') ?? $content;
            $metadata = $message->metadata ?? [];
            // Only portable presentation metadata. Never persist payloads, URLs, keys or bytes.
            $mime = $data['mimetype'] ?? data_get($audio, 'mimetype');
            $name = $data['fileName'] ?? $data['filename'] ?? data_get($content, 'fileName') ?? data_get($content, 'documentMessage.fileName');
            $seconds = $data['duration_seconds'] ?? data_get($audio, 'seconds');
            if (is_string($mime)) {
                $metadata['mime_type'] = mb_substr($mime, 0, 128);
            }
            if (is_string($name)) {
                $metadata['file_name'] = mb_substr($name, 0, 255);
            }
            if (is_numeric($seconds)) {
                $metadata['duration_seconds'] = max(0, (float) $seconds);
            }
            if (isset($data['is_voice']) || data_get($audio, 'ptt') !== null || in_array($type, ['ptt', 'myaudio'], true)) {
                $metadata['is_voice'] = (bool) ($data['is_voice'] ?? data_get($audio, 'ptt') ?? true);
            }
            $message->metadata = $metadata ?: null;
        }
    }

    public function receipts(Thread $thread, array $ids, string $status): void
    {
        foreach (array_unique($ids) as $id) {
            $this->store($thread, ['messageid' => $id, 'status' => $status], true);
        }
    }

    public function serialize(Message $message, Thread $thread): array
    {
        $type = $message->message_type;
        $meta = $message->metadata ?? [];
        $mime = $meta['mime_type'] ?? '';
        $audio = preg_match('/audio|ptt/', $type) === 1 || str_starts_with($mime, 'audio/');
        $id = $message->provider_message_id ?? $message->external_message_id;

        return [
            'id' => $id ?? $message->track_id, 'whatsapp_id' => $message->external_message_id,
            'track_id' => $message->track_id, 'from_me' => $message->direction === 'outbound',
            'type' => $type, 'text' => $message->body ?? '', 'caption' => $message->body ?? '',
            'status' => $message->lifecycle_status, 'timestamp' => $message->sent_at?->toISOString(),
            'media_url' => null, 'media_endpoint' => $id ? route('workspaces.conversations.media', [$thread->workspace_id, $thread->id, $id]) : null,
            'is_image' => preg_match('/image|photo/', $type) === 1 || str_starts_with($mime, 'image/'),
            'is_audio' => $audio, 'is_voice' => $audio && ($meta['is_voice'] ?? in_array($type, ['ptt', 'myaudio'], true)),
            'mime_type' => $mime ?: null, 'duration_seconds' => $meta['duration_seconds'] ?? null,
            'file_name' => $meta['file_name'] ?? null,
        ];
    }

    public function sent(UazapiConnection $connection, string $to, array $data): ?Message
    {
        $jid = str_contains($to, '@') ? $to : preg_replace('/\D/', '', $to).'@s.whatsapp.net';
        $thread = Thread::where('workspace_id', $connection->workspace_id)->where('uazapi_connection_id', $connection->id)->where('external_chat_id', $jid)->first();
        if (! $thread) {
            return null;
        }
        $message = $this->store($thread, [...$data, 'fromMe' => true, 'chatid' => $jid], sentByApp: true);
        if ($message) {
            if (in_array($message->lifecycle_status, ['sent', 'delivered', 'read', 'played'], true)) {
                app(ChatProjection::class)->sync($connection, [], [
                    'chatid' => $jid, 'id' => $message->provider_message_id ?? $message->external_message_id,
                    'messageid' => $message->external_message_id, 'messageType' => $message->message_type,
                    'text' => $message->body, 'fromMe' => true, 'messageTimestamp' => $message->sent_at?->getTimestampMs(),
                ]);
            }
            app(ChatPublisher::class)->send($thread->workspace_id, 'message.received', $this->serialize($message, $thread), $thread->id);
        }

        return $message;
    }
}
