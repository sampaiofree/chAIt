<?php

namespace App\Services\Uazapi;

use App\Models\FlowExecution;
use App\Models\UazapiConnection;
use App\Services\Campaigns\CampaignEligibility;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Chat\ChatOperations;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Chat\TransportContext;
use App\Services\Flows\AiTurnBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class UazapiClient
{
    private function request(?UazapiConnection $connection = null, ?AiTurnBudget $budget = null, int $timeout = 25): PendingRequest
    {
        $baseUrl = trim((string) config('services.uazapi.base_url'));
        if ($baseUrl === '') {
            throw new RuntimeException('UAZAPI_BASE_URL não está configurada.');
        }
        $token = $connection?->instance_token ?: config('services.uazapi.admin_token');

        return Http::baseUrl(rtrim($baseUrl, '/'))
            ->acceptJson()->asJson()->timeout($budget?->timeout($timeout) ?? $timeout)
            ->withHeaders([$connection ? 'token' : 'admintoken' => $token]);
    }

    private function execute(?UazapiConnection $connection, string $method, string $path, mixed $payload = null, ?AiTurnBudget $budget = null, bool $interactive = false, bool $read = false, int $timeout = 25)
    {
        $bucket = $connection ? 'connection:'.$connection->id : 'admin:'.hash('sha256', (string) config('services.uazapi.base_url'));
        $started = hrtime(true);
        $release = app(UazapiGate::class)->acquire($bucket, $interactive);
        try {
            $request = $this->request($connection, $budget, $timeout);
            $response = $method === 'get' ? $request->get($path, $payload ?? []) : $request->post($path, $payload);
            if ($response->status() === 429) {
                $retryAfter = trim((string) $response->header('Retry-After'));
                $seconds = ctype_digit($retryAfter) ? (int) $retryAfter : (strtotime($retryAfter) ?: now()->timestamp) - now()->timestamp;
                $delay = max(1, $seconds);
                app(UazapiGate::class)->cooldown($bucket, $delay);
                throw new UazapiDeferredException($delay, 'provider_limit');
            }
            if ($read && $response->serverError()) {
                throw new UazapiDeferredException(1, 'read_error');
            }

            return $response;
        } catch (ConnectionException $error) {
            if ($read) {
                throw new UazapiDeferredException(1, 'read_error');
            }
            throw new RuntimeException('provider_transport_unknown');
        } finally {
            $release();
            try {
                Cache::put('chat-provider:'.$bucket.':latency_ms', (int) ((hrtime(true) - $started) / 1000000), 3600);
            } catch (\Throwable) { /* Optional telemetry must not change a transport result. */
            }
        }
    }

    public function createInstance(string $instanceName): array
    {
        return $this->send($this->execute(null, 'post', '/instance/create', ['name' => $instanceName]));
    }

    public function connect(UazapiConnection $connection): array
    {
        return $this->send($this->execute($connection, 'post', '/instance/connect', new \stdClass, interactive: true));
    }

    public function configureWebhook(UazapiConnection $connection, string $webhookUrl): array
    {
        return $this->send($this->execute($connection, 'post', '/webhook', [
            'enabled' => true,
            'url' => $webhookUrl,
            'events' => ['messages', 'messages_update', 'connection', 'chats'],
            'excludeMessages' => [],
            'addUrlEvents' => false,
            'addUrlTypesMessages' => false,
        ]));
    }

    public function webhookConfiguration(UazapiConnection $connection): array
    {
        return $this->send($this->execute($connection, 'get', '/webhook', read: true));
    }

    public function status(UazapiConnection $connection): array
    {
        return $this->send($this->execute($connection, 'get', '/instance/status', interactive: true, read: true));
    }

    public function checkNumbers(UazapiConnection $connection, array $numbers): array
    {
        if (! filled($connection->instance_token)) {
            throw new RuntimeException('A instância não possui token para consultar o WhatsApp.');
        }

        return $this->send($this->execute($connection, 'post', '/chat/check', ['numbers' => array_values($numbers)], interactive: true, read: true));
    }

    public function avatar(UazapiConnection $connection, string $chatId, bool $preview = true): array
    {
        return $this->send($this->execute($connection, 'post', '/chat/avatar', ['number' => $chatId, 'preview' => $preview], read: true));
    }

    public function downloadMessage(UazapiConnection $connection, string $messageId, ?AiTurnBudget $budget = null): array
    {
        return $this->send($this->execute($connection, 'post', '/message/download', [
            'id' => $messageId,
            'generate_mp3' => true,
            'return_base64' => false,
            'transcribe' => false,
        ], $budget, read: true));
    }

    public function findMessage(UazapiConnection $connection, string $messageId, ?AiTurnBudget $budget = null): array
    {
        return $this->send($this->execute($connection, 'post', '/message/find', ['id' => $messageId], $budget, read: true));
    }

    public function messages(UazapiConnection $connection, string $chatId, int $offset = 0, ?string $trackId = null, ?AiTurnBudget $budget = null, bool $restrictToChat = false, bool $interactive = true, int $timeout = 25, int $limit = 100): array
    {
        $result = $this->send($this->execute($connection, 'post', '/message/find', array_filter([
            'chatid' => ($trackId === null || $restrictToChat) ? $chatId : null, 'limit' => max(1, min(100, $limit)), 'offset' => $offset, 'track_id' => $trackId,
        ], fn ($value) => $value !== null && $value !== ''), $budget, interactive: $interactive, read: true, timeout: $timeout));
        if ($trackId) {
            foreach (($result['messages'] ?? $result['data'] ?? $result['items'] ?? []) as $message) {
                if (is_array($message) && ($message['track_id'] ?? $message['trackId'] ?? null) === $trackId
                    && ($message['chatid'] ?? data_get($message, 'key.remoteJid')) === $chatId) {
                    app(MessagePersistenceService::class)->sent($connection, $chatId, $message);
                }
            }
        }

        return $result;
    }

    public function markChatRead(UazapiConnection $connection, string $chatId, bool $read = true): array
    {
        return $this->send($this->execute($connection, 'post', '/chat/read', [
            'number' => $chatId,
            'read' => $read,
        ], interactive: true));
    }

    /** Presence never creates message history or uses the administrative token. */
    public function sendPresence(UazapiConnection $connection, string $number, string $presence, ?int $milliseconds = null): void
    {
        if (! $connection->instance_token || ! filled($connection->instance_token) || ! in_array($presence, ['composing', 'recording', 'paused'], true)) {
            return;
        }
        $payload = ['number' => $number, 'presence' => $presence];
        if ($presence !== 'paused') {
            $payload['delay'] = max(1, min(300000, $milliseconds ?? 1));
        }
        $this->execute($connection, 'post', '/message/presence', $payload, timeout: 2)->throw();
    }

    public function sendText(UazapiConnection $connection, string $to, string $text, ?string $trackId = null, ?AiTurnBudget $budget = null): array
    {
        if (config('chat.enabled') && ! app(TransportContext::class)->direct) {
            return app(ChatOperations::class)->transport($connection, 'text', ['to' => $to, 'text' => $text, 'track_id' => $trackId]);
        }
        $trackId ??= (string) Str::uuid();

        return $this->withHistory($connection, $to, ['track_id' => $trackId, 'text' => $text, 'messageType' => 'text'], function () use ($connection, $to, $text, $trackId, $budget) {
            $response = $this->execute($connection, 'post', '/send/text', array_filter([
                'number' => $to, 'text' => $text, 'track_id' => $trackId,
            ], fn ($value) => $value !== null), $budget, interactive: true);
            if ($response->clientError() && $response->status() !== 409) {
                throw new UazapiRejectedException($response->status());
            }
            $data = $this->send($response);
            if (in_array(strtolower((string) (data_get($data, 'status') ?? data_get($data, 'message.status'))), ['failed', 'canceled', 'cancelled', 'error'], true)) {
                throw new UazapiRejectedException(422);
            }
            if (! filled(data_get($data, 'messageid')) && ! filled(data_get($data, 'id')) && ! filled(data_get($data, 'message.id')) && ! filled(data_get($data, 'message.messageid'))) {
                throw new RuntimeException('A UAZAPI ainda não confirmou o envio.');
            }

            return $data;
        });
    }

    public function sendMenu(UazapiConnection $connection, string $to, string $format, string $question, array $choices, ?string $listButton, string $trackId): array
    {
        if (config('chat.enabled') && ! app(TransportContext::class)->direct) {
            return app(ChatOperations::class)->transport($connection, 'menu', ['to' => $to, 'format' => $format, 'question' => $question, 'choices' => $choices, 'list_button' => $listButton, 'track_id' => $trackId]);
        }

        return $this->withHistory($connection, $to, ['track_id' => $trackId, 'text' => $question, 'messageType' => 'menu'], function () use ($connection, $to, $format, $question, $choices, $listButton, $trackId) {
            $response = $this->execute($connection, 'post', '/send/menu', array_filter([
                'number' => $to, 'type' => $format, 'text' => $question, 'choices' => $choices,
                'listButton' => $format === 'list' ? $listButton : null, 'track_id' => $trackId,
            ], fn ($value) => $value !== null), interactive: true);
            if ($response->clientError() && $response->status() !== 409) {
                throw new UazapiRejectedException($response->status());
            }

            return $this->send($response);
        });
    }

    public function sendMedia(UazapiConnection $connection, string $to, string $url, string $type, ?string $caption = null, ?string $filename = null, ?string $mimeType = null, ?string $trackId = null, ?AiTurnBudget $budget = null): array
    {
        $trackId ??= (string) Str::uuid();

        return $this->withHistory($connection, $to, ['track_id' => $trackId, 'text' => $caption, 'messageType' => $type, 'fileName' => $filename, 'mimetype' => $mimeType], function () use ($connection, $to, $url, $type, $caption, $filename, $mimeType, $trackId, $budget) {
            $response = $this->execute($connection, 'post', '/send/media', array_filter([
                'number' => $to, 'type' => $type, 'file' => $url, 'text' => $caption,
                'docName' => $filename, 'mimetype' => $mimeType, 'track_id' => $trackId,
            ], fn ($value) => $value !== null), $budget, interactive: true);

            if ($response->clientError() && $response->status() !== 409) {
                throw new UazapiRejectedException($response->status());
            }

            $data = $this->send($response);
            $message = is_array(data_get($data, 'message')) ? $data['message'] : $data;
            if (in_array(strtolower((string) data_get($message, 'status')), ['failed', 'canceled', 'cancelled'])) {
                throw new UazapiRejectedException(422);
            }
            if (! filled(data_get($message, 'id')) && ! filled(data_get($message, 'messageid'))) {
                throw new RuntimeException('A UAZAPI ainda não confirmou o envio.');
            }

            return $data;
        });
    }

    private function withHistory(UazapiConnection $connection, string $to, array $intent, callable $send): array
    {
        $executionId = app(TransportContext::class)->executionId;
        if ($executionId) {
            $execution = FlowExecution::find($executionId);
            abort_if($execution && ! app(CampaignEligibility::class)->canSend($execution), 409, 'Autorização da campanha revogada.');
        }
        $intent['messageTimestamp'] ??= now()->getTimestampMs();
        $persistence = app(MessagePersistenceService::class);
        $persistence->sent($connection, $to, [...$intent, 'status' => 'queued']);
        try {
            $result = $send();
        } catch (UazapiDeferredException $error) {
            // Quota deferrals occur before transport and remain eligible for the existing retry path.
            if (! app(TransportContext::class)->direct) {
                $persistence->sent($connection, $to, [...$intent, 'status' => 'deferred']);
            }
            throw $error;
        } catch (\Throwable $error) {
            $stored = $persistence->sent($connection, $to, [...$intent, 'status' => $error instanceof UazapiRejectedException ? 'failed' : 'confirmation_pending']);
            if ($stored && ! $error instanceof UazapiRejectedException) {
                app(ChatOperations::class)->reconcile($stored);
            }
            app(ChatConnectionAccess::class)->requestCheck($connection);
            throw $error;
        }
        $message = is_array($result['message'] ?? null) ? $result['message'] : $result;
        if (! filled($message['id'] ?? $message['messageid'] ?? data_get($message, 'key.id'))) {
            $message['status'] = 'confirmation_pending';
        }
        $stored = $persistence->sent($connection, $to, array_merge($intent, ['status' => 'sent'], $message));
        if ($stored && in_array($stored->lifecycle_status, ['queued', 'pending', 'confirmation_pending'], true)) {
            app(ChatOperations::class)->reconcile($stored);
        }

        return $result;
    }

    private function send($response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException('A UAZAPI não concluiu a solicitação. Verifique a conexão e tente novamente.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('A UAZAPI retornou uma resposta inválida.');
        }

        return $data;
    }
}
