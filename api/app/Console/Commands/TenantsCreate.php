<?php

namespace App\Console\Commands;

use App\Models\Central\Tenant;
use App\Tenancy\TenantProvisioner;
use Illuminate\Console\Command;
use Throwable;

class TenantsCreate extends Command
{
    protected $signature = 'tenants:create {code : Pharmacy code (website subdomain, lower-case)} {name : Pharmacy name}
        {--owner-name= : Owner full name} {--owner-email= : Owner email} {--owner-phone= : Owner phone}
        {--trial-days= : Start a trial of this many days}';

    protected $description = 'Create a pharmacy: its database, base data and owner (prints a temporary password)';

    public function handle(TenantProvisioner $provisioner): int
    {
        $code = (string) $this->argument('code');
        if (! preg_match('/^[a-z][a-z0-9-]{2,30}$/', $code)) {
            $this->error('The code must be 3-31 characters: lower-case letters, digits and dashes, starting with a letter.');

            return self::FAILURE;
        }
        if (in_array($code, config('tenancy.reserved'), true)) {
            $this->error("The code '{$code}' is reserved.");

            return self::FAILURE;
        }
        if (Tenant::where('code', $code)->exists()) {
            $this->error("The code '{$code}' is already used by another pharmacy.");

            return self::FAILURE;
        }
        if (blank($this->option('owner-name'))) {
            $this->error('--owner-name is required.');

            return self::FAILURE;
        }

        $days = (int) $this->option('trial-days');
        $tenant = Tenant::create([
            'code' => $code, 'name' => (string) $this->argument('name'),
            'trial_ends_at' => $days > 0 ? now()->addDays($days) : null,
        ]);

        try {
            $password = $provisioner->provision($tenant, [
                'name' => (string) $this->option('owner-name'),
                'email' => $this->option('owner-email'), 'phone' => $this->option('owner-phone'),
            ]);
        } catch (Throwable $e) {
            $this->error("Provisioning failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Pharmacy '{$tenant->name}' ({$code}) is {$tenant->status}.");
        $this->line("Temporary password: {$password}");

        return self::SUCCESS;
    }
}
