<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\WorkspaceRole;
use App\Models\Concerns\BelongsToTenant;
use App\Notifications\AgencyResetPassword;
use App\Notifications\AgencyVerifyEmail;
use App\Services\CreateUserWorkspace;
use App\Services\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'phone', 'password', 'current_workspace_id', 'appearance', 'hide_phone_numbers'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    public const SYSTEM_ADMIN_EMAIL = 'sampaio.free@gmail.com';

    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasFactory, Notifiable, TwoFactorAuthenticatable;

    public function isSystemAdmin(): bool
    {
        return ! $this->tenant->isAgency() && strtolower($this->email) === self::SYSTEM_ADMIN_EMAIL;
    }

    public function isAgencyAdmin(): bool
    {
        return $this->tenant->isAgency() && (int) $this->tenant->principal_user_id === $this->id;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify($this->tenant->isAgency()
            ? new AgencyResetPassword($token)
            : new ResetPassword($token));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify($this->tenant->isAgency()
            ? new AgencyVerifyEmail
            : new VerifyEmail);
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->exists && $user->isDirty('password') && $user->getOriginal('must_change_password')) {
                $user->must_change_password = false;
                $user->remember_token = Str::random(60);
            }
            if ($user->current_workspace_id !== null && ($user->isDirty('current_workspace_id') || $user->isDirty('tenant_id'))) {
                $tenantId = $user->tenant_id ?? app(TenantContext::class)->current()->id;
                $workspaceTenant = Workspace::withoutGlobalScope('tenant')->whereKey($user->current_workspace_id)->value('tenant_id');
                if ((int) $workspaceTenant !== (int) $tenantId) {
                    throw new AuthorizationException('O workspace atual deve pertencer ao mesmo ambiente.');
                }
            }
        });
        static::created(function (self $user): void {
            if ($user->current_workspace_id !== null || $user->tenant->isAgency()) {
                return;
            }

            app(CreateUserWorkspace::class)->create($user, "{$user->name}'s Workspace", true);
        });
        static::updated(function (self $user): void {
            if ($user->wasChanged('password') && $user->getOriginal('must_change_password')) {
                AgencyAccessDelivery::withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)
                    ->whereHas('operation', fn ($q) => $q->withoutGlobalScope('tenant')->where('user_id', $user->id))
                    ->whereNotNull('temporary_password')->update(['status' => 'superseded', 'temporary_password' => null, 'locked_at' => null, 'available_at' => null]);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'hide_phone_numbers' => 'boolean',
            'must_change_password' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_memberships')
            ->using(WorkspaceMembership::class)
            ->withPivot(['role', 'invited_at', 'joined_at', 'last_seen_at', 'can_view_unassigned', 'can_view_own', 'can_view_all', 'can_manage_flows', 'can_use_flow_assistant'])
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(WorkspaceMembership::class);
    }

    public function assignedThreads(): HasMany
    {
        return $this->hasMany(Thread::class, 'assigned_to_user_id');
    }

    /**
     * @return Collection<int, Workspace>
     */
    public function availableWorkspaces(): Collection
    {
        return $this->workspaces()->where('workspaces.tenant_id', $this->tenant_id)->orderBy('name')->get();
    }

    public function membershipFor(Workspace $workspace): ?WorkspaceMembership
    {
        if ((int) $workspace->tenant_id !== (int) $this->tenant_id) {
            return null;
        }

        return $this->memberships->firstWhere('workspace_id', $workspace->id)
            ?? $this->memberships()->whereBelongsTo($workspace)->first();
    }

    public function canAccessWorkspace(Workspace $workspace, WorkspaceRole $minimumRole = WorkspaceRole::Agent): bool
    {
        $membership = $this->membershipFor($workspace);

        if ($membership === null) {
            return false;
        }

        return WorkspaceRole::from($membership->role)->atLeast($minimumRole);
    }

    public function canManageFlows(Workspace $workspace): bool
    {
        $membership = $this->membershipFor($workspace);

        return $membership !== null && (WorkspaceRole::from($membership->role)->atLeast(WorkspaceRole::Admin) || $membership->can_manage_flows);
    }

    public function canUseFlowAssistant(Workspace $workspace): bool
    {
        $membership = $this->membershipFor($workspace);

        return $this->canManageFlows($workspace) && $membership !== null
            && (WorkspaceRole::from($membership->role)->atLeast(WorkspaceRole::Admin) || $membership->can_use_flow_assistant);
    }

    public function hasLeadPermission(Workspace $workspace, string $permission): bool
    {
        return $this->canAccessWorkspace($workspace) && ($this->canAccessWorkspace($workspace, WorkspaceRole::Admin) || (bool) $this->membershipFor($workspace)?->getAttribute($permission));
    }
}
