<?php

namespace App\Services\Tenancy;

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;

class TenantTokenRepository extends DatabaseTokenRepository
{
    private function forUser(CanResetPassword $user)
    {
        return $this->getTable()->where('tenant_id', $user->tenant_id)->where('email', $user->getEmailForPasswordReset());
    }

    public function create(CanResetPassword $user)
    {
        $this->deleteExisting($user);
        $token = $this->createNewToken();
        $this->getTable()->insert([
            ...$this->getPayload($user->getEmailForPasswordReset(), $token), 'tenant_id' => $user->tenant_id,
        ]);

        return $token;
    }

    protected function deleteExisting(CanResetPassword $user)
    {
        return $this->forUser($user)->delete();
    }

    public function exists(CanResetPassword $user, #[\SensitiveParameter] $token)
    {
        $record = $this->forUser($user)->first();

        return $record && ! $this->tokenExpired($record->created_at) && $this->hasher->check($token, $record->token);
    }

    public function recentlyCreatedToken(CanResetPassword $user)
    {
        $record = $this->forUser($user)->first();

        return $record && $this->tokenRecentlyCreated($record->created_at);
    }
}
