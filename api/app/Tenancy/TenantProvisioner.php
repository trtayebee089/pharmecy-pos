<?php

namespace App\Tenancy;

use App\Models\CashRegister;
use App\Models\Central\Domain;
use App\Models\Central\Tenant;
use App\Models\Central\TenantLogin;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Integrations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Brings a new pharmacy to life: its own database, the pharmacy schema and base
 * data (never demo data), a main branch, and the owner as Admin with a temporary
 * password they must change at first sign-in.
 */
class TenantProvisioner
{
    /** Only a pharmacy that is new or whose setup failed may be (re)provisioned; never a running one. */
    public const PROVISIONABLE = ['provisioning', 'provisioning_failed'];

    public function __construct(private TenantDatabases $databases, private TenantContext $context, private LoginDirectory $directory) {}

    /**
     * @param  array{name: string, email?: ?string, phone?: ?string}  $owner
     * @return string the owner's temporary password (shown once)
     */
    public function provision(Tenant $tenant, array $owner): string
    {
        if (blank($owner['email'] ?? null) && blank($owner['phone'] ?? null)) {
            throw new InvalidArgumentException('The owner needs an email or a phone number.');
        }
        if (! in_array($tenant->status ?? 'provisioning', self::PROVISIONABLE, true)) {
            throw new InvalidArgumentException("Pharmacy '{$tenant->code}' is already set up ({$tenant->status}).");
        }
        $retry = $tenant->status === 'provisioning_failed';

        $tenant->update([
            'status' => 'provisioning', 'provisioning_error' => null,
            'database' => config('tenancy.db_prefix').$tenant->id,
            'owner_name' => $owner['name'], 'owner_email' => $owner['email'] ?? null, 'owner_phone' => $owner['phone'] ?? null,
        ]);

        // Its own host identifies it for links, file URLs, payment callbacks and courier webhooks.
        Domain::firstOrCreate(
            ['host' => $tenant->code.'.'.config('tenancy.base_domain')],
            ['tenant_id' => $tenant->id, 'is_primary' => true],
        );

        try {
            $this->assertOwnerAvailable($owner);
            // This pharmacy's own failed attempt may have left its database behind: start it again from
            // empty. Any other existing database with that name is never touched (create() refuses it).
            $databases = $this->databases->as($tenant->db_username, $tenant->db_password);
            if ($retry && $databases->exists($tenant->database)) {
                $databases->drop($tenant->database);
            }
            $databases->create($tenant->database);
            $password = Str::password(12, symbols: false);
            $this->context->run($tenant, function () use ($tenant, $owner, $password) {
                Artisan::call('migrate', ['--force' => true]);
                Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

                $branch = Warehouse::create(['code' => 'MAIN', 'name' => $tenant->name]);
                CashRegister::create(['warehouse_id' => $branch->id, 'name' => 'Counter 1']);
                $user = User::create([
                    'name' => $owner['name'], 'username' => $tenant->code,
                    'email' => $owner['email'] ?? null, 'phone' => $owner['phone'] ?? null,
                    'password' => $password, 'must_change_password' => true, 'is_active' => true,
                    'default_warehouse_id' => $branch->id,
                ]);
                $user->assignRole('Admin');
                $user->warehouses()->attach($branch->id);

                app(Integrations::class)->save('storefront', ['siteName' => $tenant->name]);
            });
        } catch (Throwable $e) {
            // The owner's phone/email must not stay claimed by a pharmacy that does not work.
            TenantLogin::where('tenant_id', $tenant->id)->delete();
            $tenant->update(['status' => 'provisioning_failed', 'provisioning_error' => $e->getMessage()]);
            throw $e;
        }

        $tenant->update(['status' => $tenant->trial_ends_at ? 'trial' : 'active']);

        return $password;
    }

    /** Checked before any database exists, so a clash costs nothing. */
    private function assertOwnerAvailable(array $owner): void
    {
        foreach (['email', 'phone'] as $field) {
            if (filled($owner[$field] ?? null) && $this->directory->find((string) $owner[$field])) {
                throw new InvalidArgumentException(LoginDirectory::CLASH);
            }
        }
    }
}
