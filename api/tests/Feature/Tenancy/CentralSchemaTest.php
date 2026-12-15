<?php

use App\Models\Central\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

it('keeps tenancy tables on central and pharmacy tables on tenant', function () {
    foreach (['tenants', 'domains', 'tenant_logins', 'cache', 'jobs'] as $table) {
        expect(Schema::connection('central')->hasTable($table))->toBeTrue("central is missing {$table}");
    }
    expect(Schema::connection('central')->hasTable('sales'))->toBeFalse()
        ->and(Schema::hasTable('sales'))->toBeTrue()
        ->and(Schema::hasTable('tenants'))->toBeFalse();
});

it('refuses a duplicate tenant code', function () {
    Tenant::create(['code' => 'test', 'name' => 'Duplicate', 'status' => 'active']);
})->throws(QueryException::class);
