<?php

namespace App\Services\Flows;

use App\Jobs\RetryFlowPresence;
use App\Jobs\StopFlowPresence;
use App\Models\AiSession;
use App\Models\FlowExecution;
use App\Models\FlowMessageBatch;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/** Optional, finite leases. All provider transitions for one conversation share a cache lock. */
class FlowPresence
{
    public function begin(FlowExecution $execution, string $owner, string $phase, CarbonInterface $until, ?int $sessionId = null): ?string
    {
        if (! in_array($phase, ['composing', 'recording'], true)) {
            return null;
        }

        return $this->locked($execution, function (string $key) use ($execution, $owner, $phase, $until, $sessionId): ?string {
            $execution->refresh();
            $execution->load(['connection', 'contact', 'thread']);
            $milliseconds = min(300000, (int) now()->diffInMilliseconds($until, false));
            if ($milliseconds <= 0 || ! $this->eligible($execution, $sessionId)) {
                return null;
            }
            if ($sessionId !== null) {
                $expiry = AiSession::find($sessionId)?->expires_at;
                if ($expiry) {
                    $milliseconds = min($milliseconds, (int) now()->diffInMilliseconds($expiry, false));
                }
                if ($milliseconds <= 0) {
                    return null;
                }
            }
            $number = $this->number($execution);
            if ($number === null || ! filled($execution->connection?->instance_token)) {
                return null;
            }
            $old = Cache::get($key);
            if ($old && $old['until'] > now()->getTimestampMs()
                && str_starts_with($owner, 'ai-group:') && ! str_starts_with($old['owner'], 'ai-group:') && $old['phase'] !== 'paused') {
                return null;
            }
            $expiresAt = now()->addMilliseconds($milliseconds);
            if ($old && $old['owner'] === $owner && $old['phase'] === $phase && $old['until'] >= $expiresAt->getTimestampMs()) {
                return $old['token'];
            }
            $token = (string) Str::uuid();
            // Record intent before I/O: even an uncertain presence request must be eligible for cleanup.
            $lease = ['token' => $token, 'owner' => $owner, 'phase' => $phase,
                'execution_id' => $execution->id, 'session_id' => $sessionId, 'number' => $number,
                'until' => $expiresAt->getTimestampMs(), 'sent' => false, 'attempts' => 0];
            // Transfer an already active indicator without spending a provider slot
            // immediately before the response send.
            if ($old && $old['phase'] === $phase && ($old['sent'] ?? false) && $old['until'] >= $lease['until']) {
                $lease['sent'] = true;
            }
            Cache::put($key, $lease, 360);
            if (! $lease['sent']) {
                $this->attempt($execution, $key, $lease);
            }
            StopFlowPresence::dispatch($execution->id, $token)->delay($expiresAt)->afterCommit();

            return $token;
        });
    }

    public function retry(FlowExecution $execution, string $token): void
    {
        $this->locked($execution, function (string $key) use ($execution, $token): void {
            $lease = Cache::get($key);
            if (! $lease || $lease['token'] !== $token || $lease['execution_id'] !== $execution->id
                || ($lease['sent'] ?? false) || ($lease['attempts'] ?? 0) >= 3 || $lease['until'] <= now()->getTimestampMs()) {
                return;
            }
            $execution->refresh();
            $execution->load(['connection', 'contact', 'thread']);
            if ($lease['phase'] !== 'paused' && ! $this->eligible($execution, $lease['session_id'])) {
                $this->pause($execution, $key, $lease);

                return;
            }
            if ($execution->connection?->workspace_id === $execution->workspace_id && filled($execution->connection?->instance_token)) {
                $this->attempt($execution, $key, $lease);
            }
        });
    }

    private function attempt(FlowExecution $execution, string $key, array $lease): void
    {
        $lease['attempts']++;
        try {
            app(UazapiClient::class)->sendPresence($execution->connection, $lease['number'], $lease['phase'], $lease['until'] - now()->getTimestampMs());
            $lease['sent'] = true;
        } catch (Throwable $error) {
            $delay = $error instanceof UazapiDeferredException ? max(1, $error->delay) : 1;
            $transient = ! ($error instanceof RequestException) || $error->response->serverError() || $error->response->status() === 408;
            Log::warning('flow_presence_failed', ['execution_id' => $execution->id, 'session_id' => $lease['session_id'],
                'phase' => $lease['phase'], 'attempt' => $lease['attempts'],
                'reason' => $error instanceof UazapiDeferredException ? $error->reason : class_basename($error)]);
            Cache::put($key, $lease, 360);
            if ($transient && $lease['attempts'] < 3 && now()->addSeconds($delay)->getTimestampMs() < $lease['until']
                && (Queue::isFake() || ! (Queue::connection() instanceof SyncQueue))) {
                RetryFlowPresence::dispatch($execution->id, $lease['token'])->delay(now()->addSeconds($delay))->afterCommit();
            }
        }
        Cache::put($key, $lease, 360);
    }

    private function pause(FlowExecution $execution, string $key, array $lease): void
    {
        // Replace the version before cleanup so a queued start cannot reactivate it.
        $lease = [...$lease, 'token' => (string) Str::uuid(), 'phase' => 'paused', 'sent' => false,
            'attempts' => 0, 'until' => now()->addSeconds(5)->getTimestampMs()];
        Cache::put($key, $lease, 360);
        $execution->load('connection');
        if ($execution->connection?->workspace_id === $execution->workspace_id && filled($execution->connection?->instance_token)) {
            $this->attempt($execution, $key, $lease);
        }
    }

    public function grouping(AiSession $session): void
    {
        try {
            $batch = FlowMessageBatch::where('ai_session_id', $session->id)
                ->where('kind', 'text')->where('sealed', false)->whereNull('started_at')->oldest('id')->first();
            if ($batch && $batch->due_at->isFuture()) {
                $this->begin($session->execution, 'ai-group:'.$batch->id, 'composing', $batch->due_at, $session->id);
            }
        } catch (Throwable $error) {
            Log::warning('flow_presence_grouping_failed', ['session_id' => $session->id, 'reason' => class_basename($error)]);
        }
    }

    public function end(FlowExecution $execution, ?string $token, bool $onlyExpired = false): void
    {
        if ($token === null) {
            return;
        }
        $this->locked($execution, function (string $key) use ($execution, $token, $onlyExpired): void {
            $lease = Cache::get($key);
            if (! $lease || $lease['phase'] === 'paused' || $lease['token'] !== $token || $lease['execution_id'] !== $execution->id || ($onlyExpired && $lease['until'] > now()->getTimestampMs())) {
                return;
            }
            $this->pause($execution, $key, $lease);
        });
    }

    public function endSessionPhase(AiSession $session): void
    {
        try {
            $execution = $session->execution;
            $key = "flow-presence:{$execution->workspace_id}:{$execution->uazapi_connection_id}:{$execution->contact_id}";
            $lease = Cache::get($key);
            if ($lease && $lease['session_id'] === $session->id) {
                $this->end($execution, $lease['token']);
            }
        } catch (Throwable) {
        }
    }

    public function stopInvalid(FlowExecution $execution): void
    {
        $this->locked($execution, function (string $key) use ($execution): void {
            $lease = Cache::get($key);
            if (! $lease || $lease['execution_id'] !== $execution->id) {
                return;
            }
            $execution->refresh();
            if ($this->eligible($execution, $lease['session_id'])) {
                return;
            }
            if ($lease['phase'] !== 'paused') {
                $this->pause($execution, $key, $lease);
            }
        });
    }

    private function eligible(FlowExecution $execution, ?int $sessionId): bool
    {
        $execution->loadMissing(['connection', 'contact', 'thread']);
        if (! in_array($execution->status, FlowExecutionManager::ACTIVE, true)
            || $execution->connection?->workspace_id !== $execution->workspace_id
            || $execution->connection?->status !== 'connected'
            || $execution->contact?->workspace_id !== $execution->workspace_id
            || $execution->thread?->workspace_id !== $execution->workspace_id
            || $execution->thread?->contact_id !== $execution->contact_id
            || $execution->thread?->uazapi_connection_id !== $execution->uazapi_connection_id
            || app(FlowRuntime::class)->isPaused($execution)) {
            return false;
        }
        if ($sessionId !== null) {
            $session = AiSession::find($sessionId);

            return $session && $session->flow_execution_id === $execution->id && AiSessionState::current($session);
        }

        return $execution->status === 'running';
    }

    private function number(FlowExecution $execution): ?string
    {
        $chat = (string) ($execution->thread->external_chat_id ?: $execution->contact->phone);
        // Phone JIDs can be converted without guessing. LIDs/groups require installation validation.
        if (preg_match('/^([1-9][0-9]{7,14})(?:@s\\.whatsapp\\.net)?$/D', $chat, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function locked(FlowExecution $execution, callable $callback): mixed
    {
        try {
            $key = "flow-presence:{$execution->workspace_id}:{$execution->uazapi_connection_id}:{$execution->contact_id}";
            $lock = Cache::lock($key.':lock', 10);
            if (! $lock->get()) {
                return null;
            }
            try {
                return $callback($key);
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            return null;
        }
    }
}
