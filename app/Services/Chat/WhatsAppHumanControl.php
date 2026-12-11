<?php

namespace App\Services\Chat;

use App\Models\Message;
use App\Models\Thread;
use App\Services\Flows\FlowAutomationControl;
use Illuminate\Support\Facades\DB;

class WhatsAppHumanControl
{
    public function handle(Thread $thread, array $message, ?Message $stored = null): void
    {
        if (! $this->isManual($thread, $message, $stored)) {
            return;
        }

        $content = $message['content'] ?? null;
        if (is_string($content)) {
            $content = json_decode($content, true) ?: $content;
        }
        $text = $message['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            $text = data_get($content, 'caption') ?? data_get($content, 'text')
                ?? data_get($content, 'conversation') ?? data_get($content, 'extendedTextMessage.text')
                ?? data_get($content, 'imageMessage.caption') ?? data_get($content, 'videoMessage.caption')
                ?? data_get($content, 'documentMessage.caption') ?? (is_string($content) ? $content : '');
        }

        DB::transaction(function () use ($thread, $text): void {
            $thread->contact()->lockForUpdate()->firstOrFail();
            $thread->refresh();
            $automations = app(FlowAutomationControl::class);
            if (is_string($text) && str_contains($text, '#')) {
                $former = $thread->assigned_to_user_id;
                $thread->assignments()->where('state', 'active')->update(['state' => 'released', 'updated_at' => now()]);
                $thread->forceFill([
                    'status' => 'completed', 'human_opened_at' => null,
                    'last_assigned_to_user_id' => $former ?: $thread->last_assigned_to_user_id,
                    'assigned_to_user_id' => null, 'finished_at' => $thread->finished_at ?? now(),
                ])->save();
                // Release both blockers before notifying sequences about the new state.
                DB::table('automation_pauses')->where('workspace_id', $thread->workspace_id)
                    ->where('uazapi_connection_id', $thread->uazapi_connection_id)->where('contact_id', $thread->contact_id)
                    ->whereIn('reason', ['human', 'manual'])->whereNull('released_at')
                    ->update(['released_at' => now(), 'updated_at' => now()]);
                $automations->humanFinished($thread);
            } else {
                $thread->forceFill([
                    'status' => $thread->assigned_to_user_id ? 'in_progress' : 'open',
                    'human_opened_at' => $thread->status === 'completed' ? now() : ($thread->human_opened_at ?? now()), 'finished_at' => null,
                ])->save();
                $automations->humanOpened($thread);
            }
            $thread->increment('chat_revision');
            app(ChatPublisher::class)->thread($thread->id);
        });
    }

    private function isManual(Thread $thread, array $message, ?Message $stored): bool
    {
        if (data_get($stored?->metadata, 'sent_by_app') === true) {
            return false;
        }
        $track = $message['track_id'] ?? $message['trackId'] ?? $stored?->track_id;

        // Missing/invalid flags or an unexplained tracking ID are not proof of a phone reply.
        $manual = array_key_exists('wasSentByApi', $message)
            && filter_var($message['wasSentByApi'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false
            && $message['wasSentByApi'] !== null && $message['wasSentByApi'] !== ''
            && ($track === null || $track === '');

        // A webhook may beat the send response, before its provider IDs are correlated.
        return $manual && ! Message::where('workspace_id', $thread->workspace_id)->where('thread_id', $thread->id)
            ->where('uazapi_connection_id', $thread->uazapi_connection_id)->where('metadata->sent_by_app', true)
            ->whereIn('lifecycle_status', ['queued', 'pending', 'confirmation_pending'])
            ->whereNull('provider_message_id')->whereNull('external_message_id')->exists();
    }
}
