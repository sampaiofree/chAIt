<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalWebhookEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['result' => 'array', 'completed_at' => 'datetime'];
    }
}
