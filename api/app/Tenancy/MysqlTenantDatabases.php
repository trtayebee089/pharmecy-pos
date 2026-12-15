<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** MySQL: one schema per pharmacy, created through the central connection's user. */
class MysqlTenantDatabases extends TenantDatabases
{
    public function create(string $name): void
    {
        $this->guard($name);
        if ($this->exists($name)) {
            throw new RuntimeException("Tenant database already exists: {$name}");
        }
        DB::connection('central')->statement("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    public function drop(string $name): void
    {
        $this->guard($name);
        DB::connection('central')->statement("DROP DATABASE IF EXISTS `{$name}`");
    }

    public function exists(string $name): bool
    {
        $this->guard($name);

        return DB::connection('central')->table('information_schema.schemata')->where('schema_name', $name)->exists();
    }

    public function connectionName(string $name): string
    {
        $this->guard($name);

        return $name;
    }
}
