<?php

namespace App\Http\Controllers\Agency;

use App\Services\Tenancy\TenantContext;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

class PasswordResetLinkController extends \Laravel\Fortify\Http\Controllers\PasswordResetLinkController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        if (! app(TenantContext::class)->current()->isAgency()) {
            return parent::store($request);
        }
        $request->merge(['email' => strtolower(trim((string) $request->email))]);
        try {
            $this->broker()->sendResetLink($request->only('email'));
        } catch (\Throwable) {
            Log::warning('Tenant password recovery dispatch failed.', [
                'tenant_id' => app(TenantContext::class)->current()->id,
            ]);
        }

        return app(SuccessfulPasswordResetLinkRequestResponse::class, [
            'status' => Password::RESET_LINK_SENT,
        ]);
    }
}
