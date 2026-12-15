<?php

use App\Tenancy\PanelMysqlTenantDatabases;
use App\Tenancy\TenantDatabases;
use Illuminate\Support\Facades\DB;

/*
 * Shared hosting: the database user cannot CREATE DATABASE; each pharmacy database is
 * made in the hosting panel. Run against a real MySQL user without that right (the
 * local `redpharma` user is one); skipped where no MySQL server is reachable.
 */
const PANEL_DB = 'redpharma_pos_test';

beforeEach(function () {
    config(['database.connections.panel_probe' => [
        'driver' => 'mysql', 'host' => env('DB_HOST', '127.0.0.1'), 'port' => env('DB_PORT', '3306'),
        'database' => null, 'username' => env('DB_USERNAME'), 'password' => env('DB_PASSWORD'),
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
    ]]);
    try {
        DB::connection('panel_probe')->getPdo();
    } catch (Throwable) {
        $this->markTestSkipped('No MySQL server for the panel-database tests.');
    }
    // On the hosting the prefix is `<account>_ph_`; here the local test database stands in for one.
    config(['tenancy.db_prefix' => 'redpharma_pos_']);
    $this->dbs = new PanelMysqlTenantDatabases('panel_probe');
});

afterEach(function () {
    if (isset($this->dbs)) {
        DB::connection('panel_probe')->statement('DROP TABLE IF EXISTS `'.PANEL_DB.'`.`panel_probe_rows`');
        DB::purge('panel_probe');
    }
});

it('names the database to create in the panel when it is missing', function () {
    expect(fn () => $this->dbs->create('redpharma_no_such_db'))
        ->toThrow(RuntimeException::class, 'Create the MySQL database redpharma_no_such_db with its own user in the hosting panel');
});

it('uses a database made in the panel and empties it for a retry instead of dropping it', function () {
    DB::connection('panel_probe')->statement('CREATE TABLE `'.PANEL_DB.'`.`panel_probe_rows` (id INT)');

    $this->dbs->drop(PANEL_DB);

    expect($this->dbs->exists(PANEL_DB))->toBeTrue()
        ->and(DB::connection('panel_probe')->select('SHOW TABLES FROM `'.PANEL_DB.'`'))->toBe([]);
    $this->dbs->create(PANEL_DB); // empty and reachable: nothing to do
});

it('refuses a panel database that already has tables', function () {
    DB::connection('panel_probe')->statement('CREATE TABLE IF NOT EXISTS `'.PANEL_DB.'`.`panel_probe_rows` (id INT)');

    expect(fn () => $this->dbs->create(PANEL_DB))->toThrow(RuntimeException::class, 'is not empty');
});

it('never empties a database outside the pharmacy prefix', function () {
    expect(fn () => $this->dbs->drop('redpharma_migration'))->toThrow(InvalidArgumentException::class);
});

it('is chosen on MySQL when TENANCY_DATABASES is panel', function () {
    config(['database.connections.tenant.driver' => 'mysql', 'tenancy.databases' => 'panel']);
    app()->forgetInstance(TenantDatabases::class);

    expect(app(TenantDatabases::class))->toBeInstanceOf(PanelMysqlTenantDatabases::class);
});

it('checks a pharmacy database through that pharmacy\'s own login', function () {
    $own = $this->dbs->as(env('DB_USERNAME'), env('DB_PASSWORD'));

    expect($own)->not->toBe($this->dbs)
        ->and($own->exists(PANEL_DB))->toBeTrue()
        ->and(config('database.connections.tenant_login.username'))->toBe(env('DB_USERNAME'))
        ->and($this->dbs->as(null, null))->toBe($this->dbs);
    $own->create(PANEL_DB); // empty and reachable with that login
});

it('tells which user to pass when the panel database is missing', function () {
    expect(fn () => $this->dbs->create('redpharma_no_such_db'))
        ->toThrow(RuntimeException::class, '--db-user');
});
