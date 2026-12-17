<?php

use App\Models\Central\Tenant;
use App\Models\Setting;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDatabases;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;

class MarkTenantCommand extends Command
{
    protected $signature = 'test:mark';

    public function handle(): int
    {
        if (tenant()->code === 'run-a') {
            throw new RuntimeException('boom');
        }
        Setting::create(['key' => 'marked', 'value' => [tenant()->code]]);

        return self::SUCCESS;
    }
}

afterEach(function () {
    app(TenantContext::class)->end();
    foreach (Tenant::whereNotNull('database')->where('code', '!=', 'test')->get() as $t) {
        app(TenantDatabases::class)->drop($t->database);
    }
});

it('creates a pharmacy from the command line and prints the temporary password once', function () {
    $this->artisan('tenants:create', ['code' => 'citymed', 'name' => 'City Med', '--owner-name' => 'Karim', '--owner-email' => 'k@citymed.test'])
        ->expectsOutputToContain('Temporary password:')
        ->assertSuccessful();

    expect(Tenant::where('code', 'citymed')->value('status'))->toBe('active');
});

it('stores the pharmacy database login given with --db-user, asking for its password', function () {
    $this->artisan('tenants:create', ['code' => 'ownlogin', 'name' => 'Own Login', '--owner-name' => 'Rana', '--owner-email' => 'r@own.test', '--db-user' => 'acct_ph_5'])
        ->expectsQuestion('Password of the database user acct_ph_5', 'pw$5')
        ->assertSuccessful();

    $tenant = Tenant::where('code', 'ownlogin')->first();
    expect([$tenant->db_username, $tenant->db_password])->toBe(['acct_ph_5', 'pw$5']);
});

it('refuses reserved, malformed and duplicate codes', function (string $code) {
    Tenant::create(['code' => 'taken', 'name' => 'Taken', 'status' => 'active']);

    $this->artisan('tenants:create', ['code' => $code, 'name' => 'X', '--owner-name' => 'X', '--owner-email' => 'x@x.test'])
        ->assertFailed();
    expect(Tenant::where('code', $code)->where('name', 'X')->exists())->toBeFalse();
})->with(['admin', 'Bad Code', 'ab', 'taken', 'pharnix', 'pharnix-api']);

it('refuses a code that is one of the platform\'s own hosts', function (string $setting) {
    config([$setting => 'portal-x.'.config('tenancy.base_domain')]);

    $this->artisan('tenants:create', ['code' => 'portal-x', 'name' => 'X', '--owner-name' => 'X', '--owner-email' => 'x@x.test'])
        ->assertFailed();
    expect(Tenant::where('code', 'portal-x')->exists())->toBeFalse();
})->with(['tenancy.app_host', 'tenancy.pos_host', 'tenancy.admin_host']);

it('runs a command in every runnable pharmacy, keeps going after a failure, and names the failed one', function () {
    $a = provisionBareTenant('run-a');
    $b = provisionBareTenant('run-b');
    Tenant::create(['code' => 'run-off', 'name' => 'Off', 'status' => 'suspended']);
    Tenant::where('code', 'test')->update(['status' => 'cancelled']); // the suite's own pharmacy has no tables here
    app(Kernel::class)->registerCommand(new MarkTenantCommand);

    $this->artisan('tenants:run', ['cmd' => 'test:mark'])
        ->expectsOutputToContain('Failed in: run-a')
        ->doesntExpectOutputToContain('run-off')
        ->assertExitCode(1);

    expect(app(TenantContext::class)->run($b, fn () => Setting::where('key', 'marked')->exists()))->toBeTrue()
        ->and(app(TenantContext::class)->run($a, fn () => Setting::where('key', 'marked')->exists()))->toBeFalse();
});

it('migrates every runnable pharmacy', function () {
    Tenant::where('code', 'test')->update(['status' => 'cancelled']);
    provisionBareTenant('mig-a');

    $this->artisan('tenants:migrate')->expectsOutputToContain('mig-a')->assertSuccessful();
});
