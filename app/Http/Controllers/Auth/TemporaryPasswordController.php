<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TemporaryPasswordController extends Controller
{
    use PasswordValidationRules;

    public function edit(Request $request)
    {
        if (! $request->user()->must_change_password) {
            return redirect('/dashboard');
        }

        return Inertia::render('auth/temporary-password');
    }

    public function update(Request $request)
    {
        $input = $request->validate(['password' => $this->passwordRules()]);
        $user = DB::transaction(function () use ($request, $input) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if (! $user->must_change_password || ! hash_equals($request->session()->get('temporary_access.password_hash', ''), $user->password)) {
                abort(409);
            }
            if (Hash::check($input['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => 'Escolha uma senha diferente da senha temporária.']);
            }
            $user->forceFill(['password' => $input['password']])->save();

            return $user;
        });
        Auth::setUser($user);
        $request->session()->forget(['temporary_access', 'url.intended']);
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return redirect('/dashboard');
    }
}
