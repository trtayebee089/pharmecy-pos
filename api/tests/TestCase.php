<?php

namespace Tests;

use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Every test runs inside pharmacy `test`, whose database is the test database
 * (`TENANT_DB_DATABASE`, in-memory SQLite or the MySQL test database). The central
 * database is migrated fresh for each test, and every request sends `X-Tenant: test`.
 */
abstract class TestCase extends BaseTestCase
{
    public const TENANT_MIGRATIONS = 'database/migrations/tenant';

    public const CENTRAL_MIGRATIONS = 'database/migrations/central';

    protected ?Tenant $testTenant = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--database' => 'central', '--path' => self::CENTRAL_MIGRATIONS]);
        $this->testTenant = Tenant::create([
            'code' => 'test', 'name' => 'Test Pharmacy', 'status' => 'active',
            'database' => config('database.connections.tenant.database'),
        ]);
        app(TenantContext::class)->initialize($this->testTenant);
        $this->withHeader('X-Tenant', 'test');
    }
}
