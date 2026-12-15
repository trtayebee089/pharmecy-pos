<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Shared hosting (TENANCY_DATABASES=panel): the database user may not CREATE or DROP
 * databases, so each pharmacy's database is made in the hosting panel first. Setup
 * then only checks it is there and empty; when it is missing, setup stops and names
 * it, and running the same command again continues. A retry empties the pharmacy's
 * own database (tables only) instead of dropping it, and never touches a database
 * outside the pharmacy prefix.
 */
class PanelMysqlTenantDatabases extends MysqlTenantDatabases
{
    public function create(string $name): void
    {
        $this->guard($name);
        if (! $this->exists($name)) {
            $user = config("database.connections.{$this->connection}.username");
            throw new RuntimeException("Create the MySQL database {$name} in the hosting panel, give the user {$user} ALL PRIVILEGES on it, then run the same command again.");
        }
        if ($this->tables($name) !== []) {
            throw new RuntimeException("The database {$name} is not empty; use an empty database for a new pharmacy.");
        }
    }

    /** Empties (does not drop) one of the pharmacy databases. */
    public function drop(string $name): void
    {
        $this->guard($name);
        if (! str_starts_with($name, (string) config('tenancy.db_prefix'))) {
            throw new InvalidArgumentException("Not a pharmacy database: {$name}");
        }
        if (! $this->exists($name)) {
            return;
        }
        $db = DB::connection($this->connection);
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($this->tables($name) as $table) {
                $db->statement("DROP TABLE IF EXISTS `{$name}`.`{$table}`");
            }
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /** @return list<string> */
    private function tables(string $name): array
    {
        return DB::connection($this->connection)->table('information_schema.tables')
            ->where('table_schema', $name)->pluck('table_name')->map(fn ($t) => (string) $t)->all();
    }
}
