<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Tenant extends Model
{
    protected $guarded = [];

    protected $hidden = ['smtp_settings'];

    protected function casts(): array
    {
        return ['smtp_settings' => 'encrypted:array'];
    }

    public static function platform(): self
    {
        return static::where('kind', 'platform')->firstOrFail();
    }

    public function isAgency(): bool
    {
        return $this->kind === 'agency';
    }

    public function baseUrl(): string
    {
        return $this->isAgency() ? 'https://'.$this->domain : rtrim(config('app.url'), '/');
    }

    public function publicBrand(): array
    {
        return [
            'name' => $this->name,
            'is_agency' => $this->isAgency(),
            'logo_url' => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null,
            'favicon_url' => $this->favicon_path ? Storage::disk('public')->url($this->favicon_path) : null,
            'support_email' => $this->isAgency() ? $this->support_email : (config('legal.support_email') ?: 'suporte@chait.com'),
            'terms_url' => $this->isAgency() ? $this->terms_url : '/termos',
            'privacy_url' => $this->isAgency() ? $this->privacy_url : '/privacidade',
        ];
    }

    public function principal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'principal_user_id')->withoutGlobalScope('tenant');
    }

    public function workspaces(): HasMany
    {
        return $this->hasMany(Workspace::class)->withoutGlobalScope('tenant');
    }
}
