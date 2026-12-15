<?php

namespace App\Tenancy;

use RuntimeException;

/** SQLite (development and tests): one file per pharmacy under storage/tenants. */
class SqliteTenantDatabases extends TenantDatabases
{
    public function create(string $name): void
    {
        $this->guard($name);
        $path = $this->connectionName($name);
        if (is_file($path)) {
            throw new RuntimeException("Tenant database already exists: {$name}");
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        touch($path);
    }

    public function drop(string $name): void
    {
        $this->guard($name);
        $path = $this->connectionName($name);
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function exists(string $name): bool
    {
        $this->guard($name);

        return is_file($this->connectionName($name));
    }

    public function connectionName(string $name): string
    {
        $this->guard($name);

        return storage_path("tenants/{$name}.sqlite");
    }
}
