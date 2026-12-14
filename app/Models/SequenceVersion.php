<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SequenceVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['only_within_24h' => 'boolean'];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(SequenceStep::class)->orderBy('position');
    }
}
