<?php

namespace App\Services\Flows;

use App\Jobs\StopFlowPresence;
use App\Models\AiSession;
use App\Models\FlowExecution;
use App\Services\Uazapi\UazapiClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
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
            if ($number === null) {
                return null;
            }
            $old = Cache::get($key);
            if ($old && $old['owner'] === $owner && $old['phase'] === $phase && $old['until'] > now()->getTimestampMs()) {
                return $old['token'];
            }
            $token = (string) Str::uuid();
            $expiresAt = now()->addMilliseconds($milliseconds);
            // Record intent before I/O: even an uncertain presence request must be eligible for cleanup.
            Cache::put($key, ['token' => $token, 'owner' => $owner, 'phase' => $phase,
                'execution_id' => $execution->id, 'session_id' => $sessionId, 'number' => $number,
                'until' => $expiresAt->getTimestampMs()], 360);
            try {
                app(UazapiClient::class)->sendPresence($execution->connection, $number, $phase, $milliseconds);
            } catch (Throwable) {
                // Quota and provider failures cannot change message delivery or retry policy.
            }
            StopFlowPresence::dispatch($execution->id, $token)->delay($expiresAt)->afterCommit();

            return $token;
        });
    }

    public function end(FlowExecution $execution, ?string $token, bool $onlyExpired = false): void
    {
        if ($token === null) {
            return;
        }
        $this->locked($execution, function (string $key) use ($execution, $token, $onlyExpired): void {
            $lease = Cache::get($key);
            if (! $lease || $lease['token'] !== $token || $lease['execution_id'] !== $execution->id || ($onlyExpired && $lease['until'] > now()->getTimestampMs())) {
                return;
            }
            // Remove only while holding the same lock used to start a successor.
            Cache::forget($key);
            $execution->load('connection');
            if ($execution->connection?->workspace_id === $execution->workspace_id) {
                try {
                    app(UazapiClient::class)->sendPresence($execution->connection, $lease['number'], 'paused');
                } catch (Throwable) {
                }
            }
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
            Cache::forget($key);
            $execution->load('connection');
            if ($execution->connection?->workspace_id === $execution->workspace_id) {
                try {
                    app(UazapiClient::class)->sendPresence($execution->connection, $lease['number'], 'paused');
                } catch (Throwable) {
                }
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
