<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('webhooks/*') || ! ($user = $request->user()) || $user->access_blocked_at) {
            return $next($request);
        }
        $marker = $request->session()->get('temporary_access');
        if ($marker && ((int) $marker['user_id'] !== $user->id || ! hash_equals($marker['password_hash'], $user->getAuthPassword()))) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() ? response()->json(['code' => 'temporary_session_expired'], 401) : redirect('/login');
        }
        if ($user->must_change_password) {
            $request->session()->put('temporary_access', ['user_id' => $user->id, 'password_hash' => $user->getAuthPassword()]);
            if (! $request->is('primeiro-acesso/senha', 'logout')) {
                return $request->expectsJson()
                    ? response()->json(['code' => 'password_change_required', 'redirect' => '/primeiro-acesso/senha'], 423)
                    : redirect('/primeiro-acesso/senha');
            }
        }

        return $next($request);
    }
}
