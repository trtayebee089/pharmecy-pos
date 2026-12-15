<?php

use App\Tenancy\TenantDatabases;

afterEach(function () {
    $dbs = app(TenantDatabases::class);
    foreach (['ph_dbtest_1', 'ph_dbtest_2'] as $name) {
        if ($dbs->exists($name)) {
            $dbs->drop($name);
        }
    }
});

it('creates and drops a pharmacy database', function () {
    $dbs = app(TenantDatabases::class);

    $dbs->create('ph_dbtest_1');
    expect($dbs->exists('ph_dbtest_1'))->toBeTrue();

    $dbs->drop('ph_dbtest_1');
    expect($dbs->exists('ph_dbtest_1'))->toBeFalse();
});

it('refuses unsafe database names', function () {
    app(TenantDatabases::class)->create('ph_1; DROP');
})->throws(InvalidArgumentException::class);

it('refuses to create a database that already exists', function () {
    $dbs = app(TenantDatabases::class);
    $dbs->create('ph_dbtest_2');
    $dbs->create('ph_dbtest_2');
})->throws(RuntimeException::class, 'Tenant database already exists: ph_dbtest_2');

it('gives the value to put in the tenant connection', function () {
    $value = app(TenantDatabases::class)->connectionName('ph_dbtest_1');

    expect($value)->toBe(config('database.connections.tenant.driver') === 'sqlite'
        ? storage_path('tenants/ph_dbtest_1.sqlite')
        : 'ph_dbtest_1');
});
