<?php

namespace App\Services\Flows;

use App\Jobs\Chat\ProcessChatOperation;
use App\Jobs\ProcessAiTurn;
use App\Models\AiSession;
use App\Models\ChatOperation;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AiMediaResult
{
    public const CONFIRMATION_SECONDS = 120;

    public function status(array $response): string
    {
        $message = is_array($response['message'] ?? null) ? $response['message'] : $response;
        $state = strtolower((string) ($message['status'] ?? ''));
        if (in_array($state, ['failed', 'canceled', 'cancelled', 'error'], true)) {
            return 'failed';
        }

        return (! empty($message['id']) || ! empty($message['messageid']))
            && in_array($state, ['', 'sent', 'delivered', 'read', 'played'], true) ? 'sent' : 'uncertain';
    }

    public function complete(ChatOperation $operation, string $status, array $result): void
    {
        if ($operation->kind !== 'transport' || ! preg_match('/^ai-media-(\d+)-(\d+)$/', (string) $operation->track_id, $matches)) {
            return;
        }
        $session = AiSession::whereKey($matches[1])->where('workspace_id', $operation->workspace_id)
            ->where('uazapi_connection_id', $operation->uazapi_connection_id)->where('thread_id', $operation->thread_id)
            ->where('flow_execution_id', $operation->flow_execution_id)->first();
        if (! $session) {
            return;
        }
        $outcome = match ($status) {
            'completed' => $this->status($result['message'] ?? $result['data']['message'] ?? []),
            'failed', 'cancelled' => 'failed',
            'expired' => 'uncertain',
            default => 'pending',
        };
        if ($outcome !== 'pending') {
            $this->finish($session, (int) $matches[2], $outcome);
        }
    }

    public function pending(AiSession $session, int $assetId): string
    {
        $attempt = DB::table('ai_session_media_attempts')->where('ai_session_id', $session->id)->where('asset_id', $assetId)->first();
        if (! $attempt || $attempt->result !== 'pending') {
            return $attempt->result ?? 'uncertain';
        }
        // Webhooks and transport reconciliation both persist provider evidence here.
        $message = Message::where('workspace_id', $session->workspace_id)->where('uazapi_connection_id', $session->uazapi_connection_id)
            ->where('thread_id', $session->thread_id)->where('track_id', $attempt->track_id)->where('direction', 'outbound')->first();
        $status = $message ? $this->status(['id' => $message->provider_message_id ?: $message->external_message_id, 'status' => $message->lifecycle_status]) : 'uncertain';
        $operation = ChatOperation::where('uazapi_connection_id', $session->uazapi_connection_id)
            ->where('track_id', $attempt->track_id)->where('kind', 'transport')->first();
        if ($status === 'uncertain' && in_array($operation?->status, ['failed', 'cancelled'], true)) {
            $status = 'failed';
        }
        if ($status !== 'uncertain') {
            return $this->finish($session, $assetId, $status);
        }
        $deadline = $session->execution->context['ai_pending_tool']['expires_at'] ?? Carbon::parse($attempt->created_at)->addSeconds(self::CONFIRMATION_SECONDS);
        if (now()->gte(Carbon::parse($deadline)) || $operation?->status === 'expired') {
            // A queued send must not run after the model has been told it is uncertain.
            if ($operation) {
                ChatOperation::whereKey($operation->id)->where('status', 'pending')->update(['status' => 'cancelled', 'payload' => null, 'updated_at' => now()]);
            }

            return $this->finish($session, $assetId, 'uncertain');
        }
        if ($operation?->status === 'confirmation_pending' && $operation->read_attempts < 5) {
            ProcessChatOperation::dispatch($operation->id)->onQueue('outbound')->afterCommit();
        }

        return 'pending';
    }

    private function finish(AiSession $session, int $assetId, string $status): string
    {
        return DB::transaction(function () use ($session, $assetId, $status) {
            $query = DB::table('ai_session_media_attempts')->where('ai_session_id', $session->id)->where('asset_id', $assetId);
            $changed = (clone $query)->where('result', 'pending')->update(['result' => $status, 'updated_at' => now()]);
            $status = $query->value('result') ?? $status;
            DB::table('ai_session_actions')->where('ai_session_id', $session->id)->where('action', 'enviar_midia')
                ->where('resource_id', $assetId)->where('result', 'pending')->update(['result' => $status, 'updated_at' => now()]);
            if ($changed) {
                ProcessAiTurn::dispatch($session->id)->afterCommit();
            }

            return $status;
        });
    }
}
