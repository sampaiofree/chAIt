<?php

namespace App\Services\Chat;

use App\Jobs\Chat\CheckChatConnection;
use App\Models\UazapiConnection;
use App\Models\Workspace;
use App\Services\Uazapi\UazapiClient;
use App\Services\Uazapi\UazapiDeferredException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ChatConnectionAccess
{
    public function state(Workspace $workspace): array
    {
        $connection = UazapiConnection::where('workspace_id', $workspace->id)->first();

        return [
            'allowed' => true,
            'status' => $connection?->status ?? 'disconnected',
            'send_allowed' => $connection && $connection->instance_token && $connection->status === 'connected',
            'provider_availability' => $connection?->provider_availability ?? 'unknown',
        ];
    }

    public function activity(int $workspaceId): void
    {
        try {
            Cache::put('chat-workspace-active:'.$workspaceId, true, max(1, config('chat.workspace_active_window', 900)));
        } catch (\Throwable) {
            // Activity is optional; local domain operations have already completed.
        }
    }

    public function active(int $workspaceId): bool
    {
        return Cache::has('chat-workspace-active:'.$workspaceId);
    }

    public function schedule(): void
    {
        UazapiConnection::whereNotNull('instance_token')->select(['id', 'workspace_id', 'instance_token'])->eachById(function ($connection) {
            if ($this->active($connection->workspace_id)) {
                $this->requestCheck($connection);
            }
        });
    }

    public function requestCheck(UazapiConnection $connection): void
    {
        if (! $connection->instance_token || Cache::has('chat-connection-backoff:'.$connection->id)) {
            return;
        }
        if (! Cache::add('chat-connection-due:'.$connection->id, true, max(1, config('chat.connection_check_interval', 300)))) {
            return;
        }
        try {
            CheckChatConnection::dispatch($connection->id, now()->timestamp)->delay(random_int(1, 45))->afterCommit();
        } catch (\Throwable) {
            Cache::forget('chat-connection-due:'.$connection->id);
        }
    }

    public function webhook(UazapiConnection $connection, string $status, array $attributes, $acceptedAt): void
    {
        // Serialize confirmed transitions. A delayed inbox event cannot replace a newer diagnostic.
        $current = UazapiConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
        if ($current->state_confirmed_at && $current->state_confirmed_at->gt(Carbon::parse($acceptedAt))) {
            return;
        }
        $connected = $status === 'connected';
        $current->update([
            ...$attributes, 'status' => $status, 'provider_availability' => 'available',
            'connected_at' => $connected ? ($current->connected_at ?? now()) : null,
            'activated_at' => $connected ? ($current->activated_at ?? now()) : $current->activated_at,
            'provider_checked_at' => now(), 'state_confirmed_at' => $acceptedAt,
            'state_revision' => $current->state_revision + 1,
        ]);
        Cache::forget('chat-connection-failures:'.$connection->id);
        Cache::forget('chat-connection-backoff:'.$connection->id);
        $connection->refresh();
        $this->publish($connection);
    }

    public function check(UazapiConnection $connection, UazapiClient $client): array
    {
        $lock = Cache::lock('chat-connection-check:'.$connection->id, 40);
        if (! $lock->get()) {
            return [];
        }
        $connection->refresh();
        $revision = $connection->state_revision;
        $startedAt = now();
        $result = [];
        $context = app(TransportContext::class);
        $previousBackground = $context->background;
        $context->background = true;
        try {
            $result = $client->status($connection);
            $raw = strtolower((string) (data_get($result, 'instance.status') ?? data_get($result, 'status.instance.status') ?? (is_string($result['status'] ?? null) ? $result['status'] : '')));
            $status = match ($raw) {
                'connected', 'open', 'online' => 'connected',
                'disconnected', 'close', 'offline' => 'disconnected',
                'connecting' => 'connecting',
                default => null,
            };
            if (is_bool(data_get($result, 'status.connected'))) {
                $status = data_get($result, 'status.connected') ? 'connected' : ($status ?? 'disconnected');
            }
            if ($status === null) {
                throw new \RuntimeException('provider_state_unknown');
            }
            $changes = [
                'status' => $status, 'provider_availability' => 'available',
                'phone' => data_get($result, 'status.jid.user') ?? data_get($result, 'phone') ?? data_get($result, 'instance.phone') ?? $connection->phone,
                'connected_at' => $status === 'connected' ? ($connection->connected_at ?? now()) : null,
                'activated_at' => $status === 'connected' ? ($connection->activated_at ?? now()) : $connection->activated_at,
                'profile_name' => data_get($result, 'instance.profileName') ?? $connection->profile_name,
                'profile_pic_url' => data_get($result, 'instance.profilePicUrl') ?? $connection->profile_pic_url,
                'last_disconnect_at' => app(ChatProjection::class)->timestamp(data_get($result, 'instance.lastDisconnect')) ?? $connection->last_disconnect_at,
                'last_disconnect_reason' => data_get($result, 'instance.lastDisconnectReason') ?? $connection->last_disconnect_reason,
                'provider_checked_at' => $startedAt, 'state_confirmed_at' => $startedAt,
                'state_revision' => $revision + 1,
            ];
            Cache::forget('chat-connection-failures:'.$connection->id);
            Cache::forget('chat-connection-backoff:'.$connection->id);
        } catch (\Throwable $error) {
            if ($error instanceof UazapiDeferredException && in_array($error->reason, ['capacity', 'cooldown'], true)) {
                return [];
            }
            $failures = min(8, (int) Cache::get('chat-connection-failures:'.$connection->id, 0) + 1);
            Cache::put('chat-connection-failures:'.$connection->id, $failures, 86400);
            Cache::put('chat-connection-backoff:'.$connection->id, true, min(3600, config('chat.connection_check_interval', 300) * (2 ** ($failures - 1))));
            // Provider errors never imply a WhatsApp disconnection.
            $changes = ['provider_availability' => 'unavailable', 'provider_checked_at' => $startedAt];
        } finally {
            try {
                if (isset($changes)) {
                    DB::transaction(function () use ($connection, $revision, $startedAt, $changes) {
                        $current = UazapiConnection::whereKey($connection->id)->lockForUpdate()->first();
                        $pendingTransition = DB::table('uazapi_inbox')->where('uazapi_connection_id', $connection->id)->where('event_type', 'connection')->where('accepted_at', '>=', $startedAt)->exists();
                        if ($current && $current->state_revision === $revision && ! $pendingTransition) {
                            $current->update($changes);
                            $this->publish($current);
                        }
                    });
                    $connection->refresh();
                }
            } finally {
                $context->background = $previousBackground;
                $lock->release();
            }
        }

        return $result;
    }

    private function publish(UazapiConnection $connection): void
    {
        app(ChatPublisher::class)->send($connection->workspace_id, 'connection.changed', [
            'status' => $connection->status, 'phone' => $connection->phone,
            'connected_at' => $connection->connected_at, 'last_checked_at' => $connection->provider_checked_at,
            'provider_availability' => $connection->provider_availability,
            'provider_available' => match ($connection->provider_availability) {
                'available' => true, 'unavailable' => false, default => null
            },
        ]);
    }
}
