<?php

namespace App\Tenancy;

use InvalidArgumentException;

/** Creates and drops pharmacy databases. Names are generated (`ph_<id>`), never user input. */
abstract class TenantDatabases
{
    abstract public function create(string $name): void;

    abstract public function drop(string $name): void;

    abstract public function exists(string $name): bool;

    /** The value for the `tenant` connection's `database` key. */
    abstract public function connectionName(string $name): string;

    protected function guard(string $name): void
    {
        if (! preg_match('/^[a-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException("Invalid tenant database name: {$name}");
        }
    }
}
