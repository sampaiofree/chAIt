<?php

namespace App\Services\Tenancy;

use Illuminate\Auth\EloquentUserProvider;

class TenantUserProvider extends EloquentUserProvider
{
    protected function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->where('tenant_id', app(TenantContext::class)->current()->id);
    }
}
