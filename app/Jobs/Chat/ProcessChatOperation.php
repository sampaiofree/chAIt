<?php

namespace App\Jobs\Chat;

use App\Http\Controllers\Workspace\UazapiChatController;
use App\Models\AiSession;
use App\Models\ChatOperation;
use App\Models\FlowAsset;
use App\Models\FlowExecution;
use App\Models\Thread;
use App\Models\User;
use App\Queue\Middleware\WorkspaceCapacity;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Chat\ChatProjection;
use App\Services\Chat\ChatPublisher;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Chat\TransportContext;
use App\Services\Contacts\ContactReset;
use App\Services\Flows\AiMediaResult;
use App\Services\Flows\AiSessionState;
use App\Services\Flows\FlowExecutionManager;
use App\Services\Flows\FlowMedia;
use App\Services\Flows\FlowPresence;
use App\Services\Flows\FlowRuntime;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use App\Services\Uazapi\UazapiRejectedException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProcessChatOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 0;

    public int $timeout = 180;

    public function __construct(public string $operationId)
    {
        $this->onQueue('automations');
    }

    public function workspaceId(): ?int
    {
        return ChatOperation::whereKey($this->operationId)->value('workspace_id');
    }

    public function middleware(): array
    {
        return [new WorkspaceCapacity(in_array($this->queue, ['media', 'default', 'outbound'], true) ? $this->queue : 'automations')];
    }

    public function handle(UazapiClient $client, ChatPublisher $publisher): void
    {
        $eligible = DB::transaction(function () {
            $operation = ChatOperation::find($this->operationId);
            $thread = $operation ? Thread::find($operation->thread_id) : null;
            if (! $thread) {
                return false;
            }
            app(ContactReset::class)->lock($thread->workspace_id, (string) $thread->external_chat_id);

            return (bool) $thread->contact()->lockForUpdate()->first();
        }, 3);
        if ($eligible) {
            $this->process($client, $publisher);
        }
    }

    private function process(UazapiClient $client, ChatPublisher $publisher): void
    {
        $lock = Cache::lock('chat-operation:'.$this->operationId, 200);
        if (! $lock->get()) {
            $this->release(1);

            return;
        }
        $operation = null;
        $uploadCopy = null;
        $context = app(TransportContext::class);
        $context->direct = true;
        try {
            $operation = ChatOperation::find($this->operationId);
            if (! $operation || ! in_array($operation->status, ['pending', 'confirmation_pending'], true)) {
                return;
            }
            if ($operation->expires_at->isPast()) {
                $operation->update(['status' => 'expired', 'payload' => null]);
                app(AiMediaResult::class)->complete($operation, 'expired', []);

                return;
            }
            $thread = Thread::findOrFail($operation->thread_id);
            if ($operation->kind === 'reconcile' || $operation->status === 'confirmation_pending') {
                $this->reconcile($operation, $thread, $client, $publisher);

                return;
            }
            $payload = $operation->payload ?? [];
            if ($operation->flow_execution_id) {
                $execution = FlowExecution::find($operation->flow_execution_id);
                if (! $execution || ! in_array($execution->status, ($payload['allow_completed'] ?? false) ? [...FlowExecutionManager::ACTIVE, 'completed'] : FlowExecutionManager::ACTIVE, true) || app(FlowRuntime::class)->isPaused($execution)) {
                    $this->settle($operation, 'cancelled', [], $publisher);

                    return;
                }
            }
            // A send which started before a crash is never replayed. Recovery marks it uncertain.
            if (! ChatOperation::whereKey($operation->id)->where('status', 'pending')->update(['status' => 'running', 'updated_at' => now()])) {
                return;
            }
            $operation->status = 'running';
            $operation->syncOriginalAttribute('status');
            if ($operation->kind === 'transport') {
                $connection = $thread->uazapiConnection;
                abort_unless($connection && $connection->status === 'connected', 409);
                if (str_starts_with((string) $operation->track_id, 'ai-media-')) {
                    preg_match('/^ai-media-([0-9]+)-([0-9]+)$/', $operation->track_id, $matches);
                    $session = isset($matches[1]) ? AiSession::find($matches[1]) : null;
                    $attempt = $session ? DB::table('ai_session_media_attempts')->where('ai_session_id', $session->id)->where('asset_id', $matches[2])->first() : null;
                    if (! $session || ! AiSessionState::current($session) || $session->flow_execution_id !== $operation->flow_execution_id
                        || $session->thread_id !== $operation->thread_id || $session->uazapi_connection_id !== $operation->uazapi_connection_id
                        || ! $attempt || app(AiMediaResult::class)->pending($session, (int) $matches[2]) !== 'pending') {
                        $this->settle($operation, 'cancelled', [], $publisher);

                        return;
                    }
                }
                $message = match ($payload['transport']) {
                    'text' => $client->sendText($connection, $payload['to'], $payload['text'], $operation->track_id),
                    'menu' => $client->sendMenu($connection, $payload['to'], $payload['format'], $payload['question'], $payload['choices'], $payload['list_button'], $operation->track_id),
                    'asset' => $this->asset($operation, $thread, $payload, $client),
                };
                $status = 'completed';
                if (str_starts_with((string) $operation->track_id, 'ai-media-')) {
                    $status = match (app(AiMediaResult::class)->status($message)) {
                        'sent' => 'completed', 'failed' => 'failed', default => 'confirmation_pending',
                    };
                }
                $this->settle($operation, $status, ['message' => $message], $publisher);

                return;
            }
            $user = User::findOrFail($operation->user_id);
            abort_unless($user->membershipFor($thread->workspace)?->canSeeThread($thread), 404);
            $access = app(ChatConnectionAccess::class)->state($thread->workspace);
            abort_unless($access['send_allowed'], 409, 'WhatsApp desconectado ou indisponível.');
            abort_unless($user->canAccessWorkspace($thread->workspace), 403);
            $request = Request::create('/', in_array($operation->kind, ['send', 'send_file', 'read'], true) ? 'POST' : 'GET', $payload);
            $request->headers->set('Accept', 'application/json');
            $request->attributes->set('chat_operation_direct', true);
            $request->setUserResolver(fn () => $user);
            if (isset($payload['file_path'])) {
                abort_unless(Storage::disk('local')->exists($payload['file_path']), 410);
                $uploadCopy = tempnam(sys_get_temp_dir(), 'chait-upload-');
                copy(Storage::disk('local')->path($payload['file_path']), $uploadCopy);
                $request->files->set('file', new UploadedFile($uploadCopy, $payload['file_name'], $payload['file_mime'], null, true));
            }
            if ($operation->kind === 'media') {
                $member = $user->membershipFor($thread->workspace);
                abort_unless($member->canSeeThread($thread), 404);
                $messageId = (string) ($payload['message_id'] ?? '');
                abort_unless($messageId !== '' && strlen($messageId) <= 191, 404);
                if (! ($payload['media_verified'] ?? false)) {
                    $found = $client->findMessage($thread->uazapiConnection, $messageId);
                    $items = $found['messages'] ?? $found['data'] ?? $found['items'] ?? [];
                    abort_unless(collect($items)->contains(fn ($item) => (string) ($item['id'] ?? $item['messageid'] ?? '') === $messageId && (string) ($item['chatid'] ?? data_get($item, 'key.remoteJid') ?? '') === $thread->external_chat_id), 404);
                    $payload['media_verified'] = true;
                    $operation->update(['payload' => $payload]);
                }
                $cutoff = app(ContactReset::class)->cutoff($thread->workspace_id, (string) $thread->external_chat_id);
                if ($cutoff) {
                    $found = $client->findMessage($thread->uazapiConnection, $messageId);
                    $items = $found['messages'] ?? $found['data'] ?? $found['items'] ?? [];
                    abort_unless(collect($items)->contains(function ($item) use ($messageId, $thread, $cutoff) {
                        $time = app(ChatProjection::class)->timestamp($item['messageTimestamp'] ?? $item['timestamp'] ?? null);

                        return (string) ($item['id'] ?? $item['messageid'] ?? '') === $messageId
                            && (string) ($item['chatid'] ?? data_get($item, 'key.remoteJid') ?? '') === $thread->external_chat_id && $time && $time->gt($cutoff);
                    }), 404);
                }
                $download = $client->downloadMessage($thread->uazapiConnection, $messageId);
                $this->settle($operation, 'completed', ['data' => ['url' => $download['fileURL'] ?? null]], $publisher);

                return;
            }
            $controller = app(UazapiChatController::class);
            $method = match ($operation->kind) {
                'history' => 'history', 'avatar' => 'avatar', 'media' => 'media', 'read' => 'markRead', default => 'send'
            };
            $response = app()->call([$controller, $method], ['request' => $request, 'workspace' => $thread->workspace, 'thread' => $thread, 'messageId' => $payload['message_id'] ?? '']);
            $result = $response->getData(true);
            if ($response->getStatusCode() >= 500 && in_array($operation->kind, ['history', 'avatar', 'media'], true) && $operation->read_attempts < 2) {
                throw new UazapiDeferredException(1, 'read_error');
            }
            $status = $response->getStatusCode() === 202 ? 'confirmation_pending' : ($response->isSuccessful() ? 'completed' : 'failed');
            $this->settle($operation, $status, $result, $publisher);
        } catch (UazapiDeferredException $error) {
            if ($operation) {
                if ($operation->status === 'confirmation_pending') {
                    return;
                }
                if ($error->reason === 'read_error' && $operation->read_attempts >= 2) {
                    $this->settle($operation, 'failed', ['message' => 'O provedor não concluiu a consulta.'], $publisher);

                    return;
                }
                $attempts = $operation->read_attempts + ($error->reason === 'read_error' ? 1 : 0);
                $operation->update(['status' => $operation->status === 'confirmation_pending' ? 'confirmation_pending' : 'pending', 'read_attempts' => $attempts]);
                $this->release($error->reason === 'read_error' ? (2 ** $attempts) + random_int(0, 1) : $error->delay);
            }
        } catch (\Throwable $error) {
            if ($operation) {
                if ($operation->status === 'confirmation_pending') {
                    return;
                }
                $mutating = in_array($operation->kind, ['send', 'send_file', 'transport'], true);
                $explicit = $error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof UazapiRejectedException;
                $this->settle($operation, $mutating && ! $explicit ? 'confirmation_pending' : 'failed', ['message' => 'Não foi possível concluir a operação.'], $publisher);
            }
        } finally {
            if ($uploadCopy && is_file($uploadCopy)) {
                unlink($uploadCopy);
            } $context->direct = false;
            $lock->release();
        }
    }

    private function reconcile(ChatOperation $operation, Thread $thread, UazapiClient $client, ChatPublisher $publisher): void
    {
        if (! $operation->track_id || $operation->read_attempts >= 5) {
            return;
        }
        $operation->update(['status' => 'confirmation_pending', 'dispatched_at' => now()]);
        // This branch only reads. An uncertain send can never enter the send branch again.
        try {
            $response = $client->messages($thread->uazapiConnection, $thread->external_chat_id, trackId: $operation->track_id, restrictToChat: true, interactive: false);
        } catch (UazapiDeferredException $error) {
            if ($error->reason === 'read_error') {
                $operation->increment('read_attempts');
            }
            throw $error;
        } catch (\Throwable $error) {
            $operation->increment('read_attempts');
            throw $error;
        }
        $operation->increment('read_attempts');
        $items = $response['messages'] ?? $response['data'] ?? $response['items'] ?? [];
        foreach ($items as $item) {
            if (! is_array($item) || ($item['track_id'] ?? $item['trackId'] ?? null) !== $operation->track_id
                || ($item['chatid'] ?? data_get($item, 'key.remoteJid')) !== $thread->external_chat_id) {
                continue;
            }
            $message = app(MessagePersistenceService::class)->store($thread, [...$item, 'fromMe' => true]);
            if ($message && $message->lifecycle_status === 'failed') {
                $this->settle($operation, 'failed', [], $publisher);

                return;
            }
            if ($message && ($message->external_message_id || $message->provider_message_id) && in_array($message->lifecycle_status, ['sent', 'delivered', 'read', 'played'], true)) {
                $this->settle($operation, 'completed', ['data' => ['sent' => true, 'status' => $message->lifecycle_status, 'message' => app(MessagePersistenceService::class)->serialize($message, $thread)]], $publisher);

                return;
            }
        }
    }

    private function asset(ChatOperation $operation, Thread $thread, array $payload, UazapiClient $client): array
    {
        $asset = FlowAsset::where('workspace_id', $operation->workspace_id)->findOrFail($payload['asset_id']);
        $bytes = app(FlowMedia::class)->contents($asset);

        $token = null;
        $session = null;
        if (preg_match('/^ai-media-([0-9]+)-([0-9]+)$/', (string) $operation->track_id, $matches)) {
            $session = AiSession::find($matches[1]);
            abort_unless($session && AiSessionState::current($session) && (int) $matches[2] === $asset->id, 409);
            if (FlowMedia::type($asset->mime_type) !== 'audio') {
                app(FlowPresence::class)->endSessionPhase($session);
            }
            if (FlowMedia::type($asset->mime_type) === 'audio') {
                $token = app(FlowPresence::class)->begin($session->execution, $operation->track_id, 'recording', now()->addSeconds(28), $session->id);
            }
        }
        try {
            if ($session) {
                abort_unless(AiSessionState::current($session), 409);
            }

            return $client->sendMedia($thread->uazapiConnection, $payload['to'], 'data:'.$asset->mime_type.';base64,'.base64_encode($bytes), $payload['media_type'], $payload['caption'] ?? null, $asset->original_name, $asset->mime_type, $operation->track_id);
        } finally {
            if ($session) {
                app(FlowPresence::class)->end($session->execution, $token);
            }
        }
    }

    private function settle(ChatOperation $operation, string $status, array $result, ChatPublisher $publisher): void
    {
        $payload = $operation->payload ?? [];
        $operation->update(['status' => $status, 'payload' => in_array($status, ['completed', 'cancelled'], true) ? null : $operation->payload, 'error_code' => $status === 'failed' ? 'operation_failed' : null]);
        app(AiMediaResult::class)->complete($operation, $status, $result);
        if ($operation->kind === 'transport' && $operation->flow_execution_id && in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            $execution = FlowExecution::find($operation->flow_execution_id);
            $pending = $execution?->context['ai_pending_send'] ?? null;
            if ($execution && $pending && ($pending['track_id'] ?? null) === $operation->track_id) {
                app(FlowPresence::class)->end($execution, $pending['presence_token'] ?? null);
            }
        }
        if (in_array($status, ['completed', 'cancelled'], true) && isset($payload['file_path'])) {
            Storage::disk('local')->delete($payload['file_path']);
        }
        if ($operation->kind === 'history' && $operation->user_id && isset($result['data']) && strlen(json_encode($result)) > 100000) {
            $result['expected_messages'] = count($result['data']);
            foreach ($result['data'] as $item) {
                $publisher->send($operation->workspace_id, 'operation.chunk', ['operation_id' => $operation->id, 'items' => [$item]], $operation->thread_id, $operation->user_id);
            }
            $result['data'] = [];
        }
        if ($operation->user_id) {
            $publisher->send($operation->workspace_id, 'operation.finished', ['operation_id' => $operation->id, 'status' => $status, 'result' => $result], $operation->thread_id, $operation->user_id);
        }
    }
}
