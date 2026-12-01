<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class AgencyRegistrationWebhook extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['secret', 'secret_hash', 'sample_payload'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted', 'sample_payload' => 'encrypted',
            'mappings' => 'array', 'phone_parts' => 'array', 'condition' => 'array', 'payload_fields' => 'array',
            'capture_until' => 'datetime', 'sample_received_at' => 'datetime',
        ];
    }

    public function endpointUrl(): string
    {
        return $this->tenant->baseUrl().'/webhooks/agencia-cadastros/'.$this->secret;
    }
}
