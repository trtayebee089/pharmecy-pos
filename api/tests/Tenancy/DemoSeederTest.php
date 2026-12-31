<?php

use App\Models\Central\TenantLogin;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Rider;
use App\Models\User;
use App\Models\Warehouse;
use App\Tenancy\TenantContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * On the live server the demo data may only go into the pharmacy coded `demo`, and it
 * must not bring sign-ins with a known password or phone numbers of real people.
 */
beforeEach(function () {
    $this->env = app()->environment();
});

afterEach(function () {
    app()->detectEnvironment(fn () => $this->env);
    dropBareTenants([$this->pharmacy]);
});

function seedDemoLive(): void
{
    app()->detectEnvironment(fn () => 'production');
    Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
}

it('refuses every live pharmacy except the demo one', function () {
    $this->pharmacy = provisionBareTenant('realshop');

    expect(fn () => app(TenantContext::class)->run($this->pharmacy, fn () => seedDemoLive()))
        ->toThrow(RuntimeException::class, 'DemoSeeder');
    expect(app(TenantContext::class)->run($this->pharmacy, fn () => Product::count()))->toBe(0);
});

it('fills the live demo pharmacy with products and stock but no sign-ins or real phone numbers', function () {
    $this->pharmacy = provisionBareTenant('demo');

    app(TenantContext::class)->run($this->pharmacy, function () {
        Warehouse::create(['code' => 'MAIN', 'name' => 'Demo Pharmacy']);
        seedDemoLive();
        seedDemoLive(); // a second run adds nothing

        expect(Product::count())->toBe(50)
            ->and(Warehouse::pluck('code')->all())->toBe(['MAIN'])
            ->and((float) DB::table('stock_movements')->sum('qty_base'))->toBeGreaterThan(0)
            ->and(User::count())->toBe(0)
            ->and(Rider::count())->toBe(0)
            ->and(Customer::where('is_walk_in', false)->count())->toBe(20);
        $phones = Customer::whereNotNull('phone')->pluck('phone')->merge(Employee::pluck('phone'));
        expect($phones->reject(fn ($p) => str_starts_with((string) $p, '0100000'))->all())->toBe([]);
    });
    expect(TenantLogin::where('tenant_id', $this->pharmacy->id)->count())->toBe(0);
});

it('still gives a development pharmacy its two branches, logins and riders', function () {
    $this->pharmacy = provisionBareTenant('devshop');

    app(TenantContext::class)->run($this->pharmacy, function () {
        Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        expect(Warehouse::orderBy('code')->pluck('code')->all())->toBe(['DHK1', 'UTR1'])
            ->and(User::where('username', 'admin')->first()->warehouses()->count())->toBe(2)
            ->and(User::count())->toBe(3)
            ->and(Rider::count())->toBe(2)
            ->and(Product::count())->toBe(50);
    });
});
