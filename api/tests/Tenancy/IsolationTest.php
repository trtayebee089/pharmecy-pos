<?php

use App\Models\Product;
use App\Services\Integrations;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * Two real pharmacy databases (no RefreshDatabase): proves rows, cache and files
 * never cross from one pharmacy to another.
 */
beforeEach(function () {
    $this->a = provisionBareTenant('iso-a');
    $this->b = provisionBareTenant('iso-b');
});

afterEach(function () {
    dropBareTenants([$this->a, $this->b]);
});

it('keeps rows apart', function () {
    $ctx = app(TenantContext::class);
    $ctx->run($this->a, fn () => Product::create(['sku' => 'A-1', 'name' => 'Only-A']));

    expect($ctx->run($this->b, fn () => Product::where('name', 'Only-A')->exists()))->toBeFalse()
        ->and($ctx->run($this->a, fn () => Product::where('name', 'Only-A')->exists()))->toBeTrue();
});

it('keeps in-memory settings apart within one process', function () {
    $ctx = app(TenantContext::class);
    $ctx->run($this->a, fn () => app(Integrations::class)->save('storefront', ['siteName' => 'Pharmacy A']));

    expect($ctx->run($this->a, fn () => app(Integrations::class)->brand()))->toBe('Pharmacy A')
        ->and($ctx->run($this->b, fn () => app(Integrations::class)->brand()))->toBe(Integrations::DEFAULT_BRAND);
});

it('keeps cache apart', function () {
    config(['cache.default' => 'database']);
    $ctx = app(TenantContext::class);
    $ctx->run($this->a, fn () => Cache::put('k', 'A', 60));

    expect($ctx->run($this->b, fn () => Cache::get('k')))->toBeNull()
        ->and($ctx->run($this->a, fn () => Cache::get('k')))->toBe('A');
});

it('keeps files apart', function () {
    $ctx = app(TenantContext::class);
    $ctx->run($this->a, fn () => Storage::disk('public')->put('x.txt', 'A'));

    expect($ctx->run($this->b, fn () => Storage::disk('public')->exists('x.txt')))->toBeFalse()
        ->and($ctx->run($this->a, fn () => Storage::disk('public')->exists('x.txt')))->toBeTrue();
    $ctx->run($this->a, fn () => Storage::disk('public')->delete('x.txt'));
});

it('keeps rate limits apart', function () {
    config(['cache.default' => 'database']);
    $ctx = app(TenantContext::class);
    $ctx->run($this->a, fn () => RateLimiter::hit('user:5', 60));

    expect($ctx->run($this->b, fn () => RateLimiter::attempts('user:5')))->toBe(0)
        ->and($ctx->run($this->a, fn () => RateLimiter::attempts('user:5')))->toBe(1);
});

it('fails loudly with no pharmacy selected', function () {
    $ctx = app(TenantContext::class);
    $ctx->initialize($this->a);
    $ctx->end();

    $error = null;
    try {
        Product::count();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    expect($error)->toContain(TenantContext::NO_PHARMACY);
});

it('restores the previous pharmacy after run() throws', function () {
    $ctx = app(TenantContext::class);
    $ctx->initialize($this->a);

    try {
        $ctx->run($this->b, fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect($ctx->current()?->is($this->a))->toBeTrue()
        ->and(tenant()?->code)->toBe('iso-a');
});

it('keeps the permission cache apart on a shared cache store', function () {
    config(['cache.default' => 'database']);
    $ctx = app(TenantContext::class);
    app(PermissionRegistrar::class); // built before any pharmacy, as Gate::before does at boot
    $ctx->run($this->a, function () {
        Permission::create(['name' => 'only-a', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(app(PermissionRegistrar::class)->getPermissions()->pluck('name')->all())->toContain('only-a');
    });

    $names = $ctx->run($this->b, fn () => app(PermissionRegistrar::class)->getPermissions()->pluck('name')->all());

    expect($names)->not->toContain('only-a');
});

it('sends each pharmacy\'s mail through its own SMTP settings within one process', function () {
    $ctx = app(TenantContext::class);
    foreach (['a' => $this->a, 'b' => $this->b] as $k => $t) {
        $ctx->run($t, fn () => app(Integrations::class)->save('mail', ['enabled' => true, 'host' => "smtp-{$k}.test", 'fromAddress' => "{$k}@pharmacy.test"]));
    }

    $hostA = $ctx->run($this->a, fn () => [app('mail.manager'), config('mail.mailers.smtp.host')][1]);
    $hostB = $ctx->run($this->b, fn () => [app('mail.manager'), config('mail.mailers.smtp.host'), config('mail.from.address')]);

    expect($hostA)->toBe('smtp-a.test')
        ->and($hostB[1])->toBe('smtp-b.test')
        ->and($hostB[2])->toBe('b@pharmacy.test');
});
