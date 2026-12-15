<?php

use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;

if (! function_exists('tenant')) {
    /** The pharmacy the current request, job or command works for. */
    function tenant(): ?Tenant
    {
        return app(TenantContext::class)->current();
    }
}
