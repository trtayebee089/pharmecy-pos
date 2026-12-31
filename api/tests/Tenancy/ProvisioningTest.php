<?php

use App\Models\CashRegister;
use App\Models\Central\Tenant;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations;
use App\Tenancy\LoginDirectory;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDatabases;
use App\Tenancy\TenantProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

class RecordProductJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $name) {}

    public function handle(): void
    {
        Product::create(['sku' => 'Q-'.uniqid(), 'name' => $this->name]);
    }
}

afterEach(function () {
    app(TenantContext::class)->end();
    foreach (Tenant::whereNotNull('database')->where('code', '!=', 'test')->get() as $t) {
        app(TenantDatabases::class)->drop($t->database);
    }
});

it('provisions a pharmacy with its own seeded database and an owner who must change the password', function () {
    $tenant = Tenant::create(['code' => 'acme', 'name' => 'Acme Pharmacy']);

    $password = app(TenantProvisioner::class)->provision($tenant, ['name' => 'Rahim', 'email' => 'owner@acme.test']);

    $tenant->refresh();
    expect($tenant->status)->toBe('active')
        ->and($tenant->database)->toBe(config('tenancy.db_prefix').$tenant->id)
        ->and(strlen($password))->toBe(12);

    app(TenantContext::class)->run($tenant, function () use ($password) {
        $owner = User::where('username', 'acme')->firstOrFail();
        expect($owner->hasRole('Admin'))->toBeTrue()
            ->and($owner->must_change_password)->toBeTrue()
            ->and(Hash::check($password, $owner->password))->toBeTrue()
            ->and($owner->warehouses()->count())->toBe(1)
            ->and(CashRegister::where('warehouse_id', $owner->default_warehouse_id)->count())->toBe(1) // can sell on day one
            ->and(app(Integrations::class)->brand())->toBe('Acme Pharmacy');
    });
    expect(app(LoginDirectory::class)->find('owner@acme.test')?->tenant_id)->toBe($tenant->id)
        ->and($tenant->domains()->where('is_primary', true)->value('host'))->toBe('acme.'.config('tenancy.base_domain'));
});

it('starts a trial when the pharmacy has a trial end date', function () {
    $tenant = Tenant::create(['code' => 'trialco', 'name' => 'Trial Co', 'trial_ends_at' => now()->addDays(14)]);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'T', 'phone' => '01712345678']);

    expect($tenant->refresh()->status)->toBe('trial');
});

it('marks the pharmacy provisioning_failed and keeps the error when a step fails', function () {
    $tenant = Tenant::create(['code' => 'broken', 'name' => 'Broken']);
    app(TenantDatabases::class)->create(config('tenancy.db_prefix').$tenant->id); // already exists → create fails

    expect(fn () => app(TenantProvisioner::class)->provision($tenant, ['name' => 'B', 'email' => 'b@b.test']))
        ->toThrow(RuntimeException::class);
    expect($tenant->refresh()->status)->toBe('provisioning_failed')
        ->and($tenant->provisioning_error)->toContain('already exists');
});

it('refuses an owner with neither email nor phone', function () {
    $tenant = Tenant::create(['code' => 'noowner', 'name' => 'No Owner']);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Nobody']);
})->throws(InvalidArgumentException::class);

it('runs a queued job in the pharmacy that dispatched it', function () {
    config(['queue.default' => 'database']);
    $a = provisionBareTenant('queue-a');
    $b = provisionBareTenant('queue-b');
    $ctx = app(TenantContext::class);

    // A plain statement: PendingDispatch sends when it goes out of scope, inside the pharmacy.
    $ctx->run($a, function () {
        dispatch(new RecordProductJob('From-A'));
    });
    $ctx->initialize($b);
    Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

    expect($ctx->run($a, fn () => Product::where('name', 'From-A')->exists()))->toBeTrue()
        ->and($ctx->run($b, fn () => Product::where('name', 'From-A')->exists()))->toBeFalse()
        ->and($ctx->current()?->is($b))->toBeTrue(); // the worker gives back the pharmacy it found
});

it('refuses an owner whose login is already on the platform before creating a database', function () {
    $first = Tenant::create(['code' => 'first', 'name' => 'First']);
    app(TenantProvisioner::class)->provision($first, ['name' => 'A', 'email' => 'taken@owner.test']);
    $second = Tenant::create(['code' => 'second', 'name' => 'Second']);

    expect(fn () => app(TenantProvisioner::class)->provision($second, ['name' => 'B', 'email' => 'Taken@Owner.test']))
        ->toThrow(InvalidArgumentException::class, LoginDirectory::CLASH);

    expect($second->refresh()->status)->toBe('provisioning_failed')
        ->and(app(TenantDatabases::class)->exists($second->database))->toBeFalse()
        ->and(app(LoginDirectory::class)->find('taken@owner.test')->tenant_id)->toBe($first->id);
});

it('frees the owner login when setup fails, and a retry finishes the pharmacy', function () {
    $fail = true;
    Event::listen('eloquent.saved: '.User::class, function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('step after the owner failed');
        }
    });
    $tenant = Tenant::create(['code' => 'retryco', 'name' => 'Retry Co']);

    expect(fn () => app(TenantProvisioner::class)->provision($tenant, ['name' => 'O', 'email' => 'owner@retry.test']))
        ->toThrow(RuntimeException::class);
    expect($tenant->refresh()->status)->toBe('provisioning_failed')
        ->and(app(LoginDirectory::class)->find('owner@retry.test'))->toBeNull();

    $fail = false;
    $this->artisan('tenants:create', ['code' => 'retryco', 'name' => 'Retry Co'])
        ->expectsOutputToContain('Temporary password:')
        ->assertSuccessful();

    expect($tenant->refresh()->status)->toBe('active')
        ->and(app(LoginDirectory::class)->find('owner@retry.test')?->tenant_id)->toBe($tenant->id);
});

it('never re-provisions a pharmacy that is already running', function () {
    $tenant = Tenant::create(['code' => 'liveco', 'name' => 'Live Co']);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'O', 'email' => 'owner@live.test']);

    $this->artisan('tenants:create', ['code' => 'liveco', 'name' => 'Live Co'])->assertFailed();
    expect(fn () => app(TenantProvisioner::class)->provision($tenant->refresh(), ['name' => 'O', 'email' => 'x@live.test']))
        ->toThrow(InvalidArgumentException::class);
    expect($tenant->refresh()->status)->toBe('active');
});
