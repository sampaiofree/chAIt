<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        // HTTP queries are scoped. Jobs use persistent workspace/user IDs and do
        // not inherit a browser's tenant or mutable worker-global configuration.
        static::addGlobalScope('tenant', function (Builder $query): void {
            if ($tenant = app(TenantContext::class)->tenant) {
                $query->where($query->getModel()->qualifyColumn('tenant_id'), $tenant->id);
            }
        });
        static::creating(function ($model): void {
            $model->tenant_id ??= app(TenantContext::class)->current()->id;
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
