<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyAccessDelivery extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['temporary_password'];

    protected function casts(): array
    {
        return ['temporary_password' => 'encrypted', 'available_at' => 'datetime', 'locked_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(AgencyRegistrationOperation::class, 'operation_id');
    }
}
