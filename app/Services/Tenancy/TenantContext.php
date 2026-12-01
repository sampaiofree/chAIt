<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;

class TenantContext
{
    public ?Tenant $tenant = null;

    public function current(): Tenant
    {
        return $this->tenant ?? Tenant::platform();
    }
}
