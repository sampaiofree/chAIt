<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Campaign extends Model
{
    protected $guarded = [];

    public const TERMINAL = ['completed', 'cancelled'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'interrupt_active_flow' => 'boolean', 'owns_slot' => 'boolean', 'scheduled_at' => 'datetime', 'confirmed_at' => 'datetime', 'next_dispatch_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'paused_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    public function leads()
    {
        return $this->hasMany(CampaignLead::class);
    }
}
