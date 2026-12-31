<?php

namespace App\Tenancy;

use App\Models\Central\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\PermissionRegistrar;

/**
 * The pharmacy this request, job or command works for. Points the default
 * `tenant` database connection, the cache prefix (and so rate limits) and the
 * `local`/`public` disks at that pharmacy. With no pharmacy selected the tenant
 * connection has no database, so any pharmacy query fails instead of leaking.
 */
class TenantContext
{
    /** Database name used while no pharmacy is selected: any query fails and says why. */
    public const NO_PHARMACY = 'no_pharmacy_selected';

    private ?Tenant $current = null;

    /** @var array{prefix: string, local: string, public: string, publicUrl: ?string, mail: array<string, mixed>, dbUser: mixed, dbPassword: mixed} */
    private array $original;

    public function __construct(private TenantDatabases $databases)
    {
        $this->original = [
            'prefix' => (string) config('cache.prefix'),
            'local' => (string) config('filesystems.disks.local.root'),
            'public' => (string) config('filesystems.disks.public.root'),
            'publicUrl' => config('filesystems.disks.public.url'),
            'mail' => (array) config('mail'),
            'dbUser' => config('database.connections.tenant.username'),
            'dbPassword' => config('database.connections.tenant.password'),
        ];
    }

    public function current(): ?Tenant
    {
        return $this->current;
    }

    public function initialize(Tenant $tenant): void
    {
        // Its own database login where the hosting gives each database one, else the shared one.
        $this->useDatabase(
            $this->databaseFor($tenant),
            filled($tenant->db_username) ? $tenant->db_username : $this->original['dbUser'],
            filled($tenant->db_username) ? $tenant->db_password : $this->original['dbPassword'],
        );
        $this->useCachePrefix("t{$tenant->id}_");
        $this->useDisks(
            storage_path("app/tenants/{$tenant->id}/private"),
            storage_path("app/public/tenants/{$tenant->id}"),
            rtrim((string) config('app.url'), '/')."/storage/tenants/{$tenant->id}",
        );
        $this->useRootUrl($tenant);
        $switched = $this->current?->id !== $tenant->id;
        $this->current = $tenant;
        if ($switched) {
            $this->forgetPharmacyState();
        }
    }

    public function end(): void
    {
        $this->useDatabase(self::NO_PHARMACY, $this->original['dbUser'], $this->original['dbPassword']);
        $this->useCachePrefix($this->original['prefix']);
        $this->useDisks($this->original['local'], $this->original['public'], $this->original['publicUrl']);
        URL::useOrigin(null);
        $switched = $this->current !== null;
        $this->current = null;
        if ($switched) {
            $this->forgetPharmacyState();
        }
    }

    /**
     * Runs $fn for $tenant, then puts back whichever pharmacy (or none) was current, even if $fn throws.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function run(Tenant $tenant, callable $fn): mixed
    {
        $previous = $this->current;
        $this->initialize($tenant);
        try {
            return $fn();
        } finally {
            $previous ? $this->initialize($previous) : $this->end();
        }
    }

    /**
     * Links, signed file URLs and payment/courier callbacks point at the pharmacy's own host,
     * which identifies it without an X-Tenant header (browsers and outside services send none).
     */
    private function useRootUrl(Tenant $tenant): void
    {
        $host = $tenant->domains()->orderByDesc('is_primary')->orderBy('id')->value('host');
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';
        URL::useOrigin($host ? "{$scheme}://{$host}" : null);
    }

    /**
     * Everything that holds one pharmacy's state for the life of the process. Scoped services
     * (Integrations, Pricing, LoyaltySettings…) cache its settings; the permission registrar
     * keeps the cache store it was built with and the loaded permissions; the mail manager
     * keeps the SMTP settings applied when it was first used. Add new ones here.
     */
    private function forgetPharmacyState(): void
    {
        app()->forgetScopedInstances();

        if (app()->resolved(PermissionRegistrar::class)) {
            $permissions = app(PermissionRegistrar::class);
            $permissions->initializeCache(); // the store under the new cache prefix
            $permissions->clearPermissionsCollection();
        }

        // Back to the .env mail settings; the next mail re-applies this pharmacy's SMTP (AppServiceProvider).
        config(['mail' => $this->original['mail']]);
        if (app()->resolved('mail.manager')) {
            app()->forgetInstance('mail.manager');
            app()->forgetInstance('mailer');
            Mail::clearResolvedInstance('mail.manager');
        }
    }

    private function databaseFor(Tenant $tenant): string
    {
        $name = (string) $tenant->database;

        // The test pharmacy reuses the in-memory test database as it is.
        return $name === ':memory:' ? $name : $this->databases->connectionName($name);
    }

    private function useDatabase(string $database, mixed $username, mixed $password): void
    {
        $wanted = ['database' => $database, 'username' => $username, 'password' => $password];
        $now = array_map(fn (string $key) => config("database.connections.tenant.{$key}"), array_combine(array_keys($wanted), array_keys($wanted)));
        if ($now !== $wanted) {
            config(['database.connections.tenant' => [...(array) config('database.connections.tenant'), ...$wanted]]);
            DB::purge('tenant');
        }
        DB::setDefaultConnection('tenant');
    }

    private function useCachePrefix(string $prefix): void
    {
        config(['cache.prefix' => $prefix]);
        // Rate limits are kept apart by TenantRateLimiter's keys, not by this prefix.
        app('cache')->forgetDriver(array_keys((array) config('cache.stores')));
    }

    private function useDisks(string $local, string $public, ?string $publicUrl): void
    {
        config([
            'filesystems.disks.local.root' => $local,
            'filesystems.disks.public.root' => $public,
            'filesystems.disks.public.url' => $publicUrl,
        ]);
        Storage::forgetDisk(['local', 'public']);
    }
}
