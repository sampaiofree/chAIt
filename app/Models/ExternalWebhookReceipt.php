<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalWebhookReceipt extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['warnings' => 'array', 'flow_result' => 'array', 'duplicate' => 'boolean'];
    }
}
