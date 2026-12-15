<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** MySQL: one schema per pharmacy, created through the central connection's user. */
class MysqlTenantDatabases extends TenantDatabases
{
    /** The connection whose user creates and inspects pharmacy databases. */
    public function __construct(protected string $connection = 'central') {}

    public function create(string $name): void
    {
        $this->guard($name);
        if ($this->exists($name)) {
            throw new RuntimeException("Tenant database already exists: {$name}");
        }
        DB::connection($this->connection)->statement("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    public function drop(string $name): void
    {
        $this->guard($name);
        DB::connection($this->connection)->statement("DROP DATABASE IF EXISTS `{$name}`");
    }

    public function exists(string $name): bool
    {
        $this->guard($name);

        return DB::connection($this->connection)->table('information_schema.schemata')->where('schema_name', $name)->exists();
    }

    public function connectionName(string $name): string
    {
        $this->guard($name);

        return $name;
    }
}
