<?php

namespace App\Http\Responses;

use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Http\Responses\LoginResponse;

class TenantLoginResponse extends LoginResponse implements TwoFactorLoginResponse
{
    public function toResponse($request)
    {
        if ($request->user()?->must_change_password) {
            $request->session()->put('temporary_access', ['user_id' => $request->user()->id, 'password_hash' => $request->user()->getAuthPassword()]);

            return $request->wantsJson()
                ? response()->json(['two_factor' => false, 'password_change_required' => true, 'redirect' => '/primeiro-acesso/senha'])
                : redirect('/primeiro-acesso/senha');
        }
        if ($request->user()?->isAgencyAdmin() && ! $request->wantsJson()) {
            $request->session()->forget('url.intended');

            return redirect('/agencia/clientes');
        }

        return parent::toResponse($request);
    }
}
