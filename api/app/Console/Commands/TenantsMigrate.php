<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class TenantsMigrate extends Command
{
    protected $signature = 'tenants:migrate {--tenant=* : Only these pharmacy codes}';

    protected $description = 'Run the pharmacy schema migrations in every runnable (or the chosen) pharmacy; stops at the first failure';

    public function handle(TenantContext $context): int
    {
        foreach ($this->tenants() as $tenant) {
            try {
                $context->run($tenant, fn () => Artisan::call('migrate', ['--force' => true]));
                $this->line("{$tenant->code}: migrated");
            } catch (Throwable $e) {
                $this->error("{$tenant->code}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /** @return iterable<Tenant> */
    private function tenants(): iterable
    {
        $codes = (array) $this->option('tenant');

        return ($codes ? Tenant::whereIn('code', $codes) : Tenant::runnable())->whereNotNull('database')->orderBy('id')->cursor();
    }
}
