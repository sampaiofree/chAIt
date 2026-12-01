<?php

namespace App\Services\AgencyRegistrations;

use App\Jobs\SendAgencyAccessEmail;
use App\Models\AgencyAccessDelivery;
use App\Models\AgencyRegistrationOperation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Tenancy\TenantMailer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccessEmailDelivery
{
    public function enqueue(int $id): void
    {
        try {
            SendAgencyAccessEmail::dispatch($id)->afterCommit();
        } catch (\Throwable) {
            Log::warning('Agency access email dispatch deferred.', ['delivery_id' => $id]);
        }
    }

    public function recover(): int
    {
        $count = 0;
        AgencyAccessDelivery::withoutGlobalScope('tenant')->where(function ($query) {
            $query->where(fn ($q) => $q->where('status', 'pending')->where('available_at', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_at', '<', now()->subMinutes(5)));
        })->eachById(function ($item) use (&$count): void {
            $this->enqueue($item->id);
            $count++;
        });

        return $count;
    }

    public function retry(AgencyAccessDelivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            $current = AgencyAccessDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'failed') {
                throw ValidationException::withMessages(['delivery' => 'Somente envios com falha podem ser tentados novamente.']);
            }
            $current->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'locked_at' => null, 'last_error_code' => null]);
        });
        $this->enqueue($delivery->id);
    }

    public function send(int $id): void
    {
        $lock = Cache::lock('agency-access-email:'.$id, 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $delivery = DB::transaction(function () use ($id) {
                $current = AgencyAccessDelivery::withoutGlobalScope('tenant')->whereKey($id)->lockForUpdate()->first();
                if (! $current || ! in_array($current->status, ['pending', 'sending'], true)) {
                    return null;
                }
                if ($current->status === 'sending' && $current->locked_at?->isAfter(now()->subMinutes(5))) {
                    return null;
                }
                if ($current->status === 'pending' && $current->available_at?->isFuture()) {
                    return null;
                }
                if ($current->attempts >= 5) {
                    $current->update(['status' => 'failed']);

                    return null;
                }
                $current->update(['status' => 'sending', 'locked_at' => now(), 'attempts' => $current->attempts + 1]);

                return $current;
            });
            if (! $delivery) {
                return;
            }
            try {
                $operation = AgencyRegistrationOperation::withoutGlobalScope('tenant')->find($delivery->operation_id);
                $user = $operation?->user_id ? User::withoutGlobalScope('tenant')->find($operation->user_id) : null;
                $workspace = $operation?->workspace_id ? Workspace::withoutGlobalScope('tenant')->find($operation->workspace_id) : null;
                $password = $delivery->temporary_password;
                if (! $user || ! $workspace || $user->access_blocked_at || $operation->tenant_id !== $delivery->tenant_id || $user->tenant_id !== $delivery->tenant_id || $workspace->tenant_id !== $delivery->tenant_id
                    || strtolower($user->email) !== $operation->email || ($delivery->kind === 'new_account' && (! $user->must_change_password || ! $password || ! Hash::check($password, $user->password)))) {
                    $delivery->update(['status' => 'superseded', 'temporary_password' => null, 'locked_at' => null, 'available_at' => null]);

                    return;
                }
                $tenant = $delivery->tenant;
                $body = view('mail.agency-access', [
                    'brand' => $tenant->publicBrand(), 'loginUrl' => $tenant->baseUrl().'/login',
                    'email' => $operation->email, 'workspaceName' => $workspace->name,
                    'temporaryPassword' => $password, 'newAccount' => $delivery->kind === 'new_account',
                ])->render();
                app(TenantMailer::class)->send($tenant, $operation->email, ($delivery->kind === 'new_account' ? 'Seu acesso — ' : 'Novo workspace — ').$tenant->name, $body, true);
                AgencyAccessDelivery::withoutGlobalScope('tenant')->whereKey($id)->where('status', 'sending')->where('attempts', $delivery->attempts)->update([
                    'status' => 'sent', 'temporary_password' => null, 'sent_at' => now(), 'locked_at' => null, 'available_at' => null, 'last_error_code' => null,
                ]);
            } catch (\Throwable) {
                $backoff = [60, 300, 1800, 7200];
                AgencyAccessDelivery::withoutGlobalScope('tenant')->whereKey($id)->where('status', 'sending')->where('attempts', $delivery->attempts)->update([
                    'status' => $delivery->attempts >= 5 ? 'failed' : 'pending',
                    'available_at' => $delivery->attempts >= 5 ? null : now()->addSeconds($backoff[$delivery->attempts - 1]),
                    'locked_at' => null, 'last_error_code' => 'email_delivery_failed',
                ]);
                Log::warning('Agency access email delivery failed.', ['delivery_id' => $id, 'tenant_id' => $delivery->tenant_id]);
            }
        } finally {
            $lock->release();
        }
    }
}
