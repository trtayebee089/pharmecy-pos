<?php

use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDatabases;
use Illuminate\Support\Facades\Artisan;

/** A pharmacy with its own migrated (unseeded) database, outside RefreshDatabase. */
function provisionBareTenant(string $code): Tenant
{
    $tenant = Tenant::create(['code' => $code, 'name' => ucfirst($code), 'status' => 'active']);
    $name = config('tenancy.db_prefix').'test_'.$tenant->id;
    $dbs = app(TenantDatabases::class);
    if ($dbs->exists($name)) {
        $dbs->drop($name);
    }
    $dbs->create($name);
    $tenant->update(['database' => $name]);
    app(TenantContext::class)->run($tenant, fn () => Artisan::call('migrate', ['--force' => true]));

    return $tenant;
}

/** @param  array<int, Tenant>  $tenants */
function dropBareTenants(array $tenants): void
{
    app(TenantContext::class)->end();
    foreach ($tenants as $tenant) {
        app(TenantDatabases::class)->drop($tenant->database);
    }
}
