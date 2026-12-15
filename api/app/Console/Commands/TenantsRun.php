<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class TenantsRun extends Command
{
    protected $signature = 'tenants:run {cmd : The artisan command to run} {--tenant=* : Only these pharmacy codes}';

    protected $description = 'Run an artisan command inside every runnable (or the chosen) pharmacy, carrying on after failures';

    public function handle(TenantContext $context): int
    {
        $codes = (array) $this->option('tenant');
        $tenants = ($codes ? Tenant::whereIn('code', $codes) : Tenant::runnable())->whereNotNull('database')->orderBy('id')->get();
        $failed = [];

        foreach ($tenants as $tenant) {
            try {
                $exit = $context->run($tenant, fn () => Artisan::call((string) $this->argument('cmd')));
                $exit === 0 ? $this->line("{$tenant->code}: ok") : $failed[] = $tenant->code;
            } catch (Throwable $e) {
                report($e);
                $this->error("{$tenant->code}: {$e->getMessage()}");
                $failed[] = $tenant->code;
            }
        }

        if ($failed !== []) {
            $this->error('Failed in: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
