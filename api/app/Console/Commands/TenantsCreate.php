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
        {--trial-days= : Start a trial of this many days}
        {--db-user= : Shared hosting: the MySQL user made in the panel for this pharmacy\'s database (asks for its password)}';

    protected $description = 'Create a pharmacy: its database, base data and owner (prints a temporary password)';

    public function handle(TenantProvisioner $provisioner): int
    {
        $code = (string) $this->argument('code');
        if (! preg_match('/^[a-z][a-z0-9-]{2,30}$/', $code)) {
            $this->error('The code must be 3-31 characters: lower-case letters, digits and dashes, starting with a letter.');

            return self::FAILURE;
        }
        if (in_array($code, $this->reservedCodes(), true)) {
            $this->error("The code '{$code}' is reserved.");

            return self::FAILURE;
        }
        $tenant = Tenant::where('code', $code)->first();
        if ($tenant && $tenant->status !== 'provisioning_failed') {
            $this->error("The code '{$code}' is already used by another pharmacy.");

            return self::FAILURE;
        }
        // Retrying a failed setup: the owner given now, or the one saved on the first attempt.
        $owner = [
            'name' => $this->option('owner-name') ?: $tenant?->owner_name,
            'email' => $this->option('owner-email') ?: ($this->option('owner-phone') ? null : $tenant?->owner_email),
            'phone' => $this->option('owner-phone') ?: ($this->option('owner-email') ? null : $tenant?->owner_phone),
        ];
        if (blank($owner['name'])) {
            $this->error('--owner-name is required.');

            return self::FAILURE;
        }
        if ($tenant) {
            $this->warn("Setting up '{$code}' again (the last attempt failed: {$tenant->provisioning_error}).");
        } else {
            $days = (int) $this->option('trial-days');
            $tenant = Tenant::create([
                'code' => $code, 'name' => (string) $this->argument('name'),
                'trial_ends_at' => $days > 0 ? now()->addDays($days) : null,
            ]);
        }
        if ($user = $this->option('db-user')) {
            // Typed at a hidden prompt (or TENANT_DB_PASSWORD for scripts): never on the command line.
            $secret = getenv('TENANT_DB_PASSWORD') ?: $this->secret("Password of the database user {$user}");
            $tenant->update(['db_username' => $user, 'db_password' => (string) $secret]);
        }
        try {
            $password = $provisioner->provision($tenant, $owner);
        } catch (Throwable $e) {
            $this->error("Provisioning failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Pharmacy '{$tenant->name}' ({$code}) is {$tenant->status}.");
        $this->line("Temporary password: {$password}");

        return self::SUCCESS;
    }

    /** @return list<string> the reserved list plus the first label of each platform host on the base domain */
    private function reservedCodes(): array
    {
        $base = '.'.config('tenancy.base_domain');
        $hosts = array_filter([config('tenancy.app_host'), config('tenancy.pos_host'), config('tenancy.admin_host')]);
        $labels = array_map(fn (string $h) => substr($h, 0, -strlen($base)), array_filter($hosts, fn (string $h) => str_ends_with($h, $base)));

        return [...config('tenancy.reserved'), ...$labels];
    }
}
