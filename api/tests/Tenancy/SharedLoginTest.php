<?php

use App\Models\Central\Tenant;
use App\Models\Rider;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDatabases;
use App\Tenancy\TenantProvisioner;

// Absolute shared-link URLs: after a sign-in the test app's URL origin is the pharmacy's own host.
const APP = 'http://localhost';
const LOGIN = APP.'/api/pos/v1/auth/login';
const WRONG = 'These credentials do not match our records.';

/** A provisioned pharmacy whose owner has a known, already-changed password. */
function pharmacyWithOwner(string $code, string $email, string $phone): Tenant
{
    $tenant = Tenant::create(['code' => $code, 'name' => ucfirst($code).' Pharmacy']);
    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Owner', 'email' => $email, 'phone' => $phone]);
    app(TenantContext::class)->run($tenant, fn () => User::where('username', $code)->firstOrFail()
        ->update(['password' => 'secret123', 'must_change_password' => false]));

    return $tenant->refresh();
}

beforeEach(function () {
    Tenant::where('code', 'test')->update(['status' => 'cancelled']);
    $this->a = pharmacyWithOwner('alpha', 'owner@alpha.test', '01711111111');
    $this->b = pharmacyWithOwner('beta', 'owner@beta.test', '01722222222');
    app(TenantContext::class)->end();
    $this->withoutHeader('X-Tenant');
});

afterEach(function () {
    app(TenantContext::class)->end();
    foreach ([$this->a, $this->b] as $t) {
        app(TenantDatabases::class)->drop($t->database);
    }
});

it('signs staff in with email at the shared link and names their pharmacy', function () {
    $res = $this->postJson(LOGIN, ['login' => 'Owner@Alpha.test', 'password' => 'secret123'])->assertOk()
        ->assertJsonPath('tenant.code', 'alpha')->assertJsonPath('tenant.name', 'Alpha Pharmacy')
        ->assertJsonPath('user.username', 'alpha');

    expect($res->json('token'))->toBeString()->not->toBeEmpty();
});

it('signs staff in with a phone in any format', function () {
    $this->postJson(LOGIN, ['login' => '+880 1722-222222', 'password' => 'secret123'])->assertOk()
        ->assertJsonPath('tenant.code', 'beta');
});

it('opens only the signed-in pharmacy with the token', function () {
    $token = $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'secret123'])->json('token');

    $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Tenant' => 'alpha'])->getJson(APP.'/api/pos/v1/me')
        ->assertOk()->assertJsonPath('username', 'alpha');
    app('auth')->forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Tenant' => 'beta'])->getJson(APP.'/api/pos/v1/me')
        ->assertUnauthorized();
});

it('gives the same answer for an unknown login and a wrong password', function () {
    $unknown = $this->postJson(LOGIN, ['login' => 'nobody@x.test', 'password' => 'secret123'])->assertUnprocessable();
    $wrong = $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'nope'])->assertUnprocessable();

    expect($unknown->json())->toBe($wrong->json())
        ->and($wrong->json('errors.login.0'))->toBe(WRONG);
});

it('locks a login out after five failed attempts', function () {
    // Each production request starts with no pharmacy selected; end it between requests here too.
    foreach (range(1, 5) as $_) {
        app(TenantContext::class)->end();
        $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'bad'])->assertUnprocessable();
    }
    app(TenantContext::class)->end();

    $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'secret123'])->assertStatus(429);
});

it('refuses a disabled staff member with the generic answer', function () {
    app(TenantContext::class)->run($this->a, fn () => User::where('username', 'alpha')->first()->update(['is_active' => false]));

    $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'secret123'])
        ->assertUnprocessable()->assertJsonPath('errors.login.0', WRONG);
});

it('refuses a login from another pharmacy on a pharmacy host', function () {
    $this->postJson('http://beta.'.config('tenancy.base_domain').'/api/pos/v1/auth/login', ['login' => 'owner@alpha.test', 'password' => 'secret123'])
        ->assertUnprocessable()->assertJsonPath('errors.login.0', WRONG);
});

it('signs out by revoking the token', function () {
    $token = $this->postJson(LOGIN, ['login' => 'owner@alpha.test', 'password' => 'secret123'])->json('token');
    $headers = ['Authorization' => "Bearer {$token}", 'X-Tenant' => 'alpha'];

    $this->withHeaders($headers)->postJson(APP.'/api/pos/v1/auth/logout')->assertOk();
    app('auth')->forgetGuards();
    $this->withHeaders($headers)->getJson(APP.'/api/pos/v1/me')->assertUnauthorized();
});

it('signs a rider in by phone, names the pharmacy, and keeps rider tokens out of the POS', function () {
    app(TenantContext::class)->run($this->b, fn () => Rider::create(['name' => 'Karim', 'phone' => '01933333333', 'status' => 'active', 'password' => 'ride1234']));

    $res = $this->postJson(APP.'/api/rider/v1/login', ['phone' => '01933333333', 'password' => 'ride1234'])->assertOk()
        ->assertJsonPath('data.tenant.code', 'beta');
    app('auth')->forgetGuards();

    $this->withHeaders(['Authorization' => 'Bearer '.$res->json('data.token'), 'X-Tenant' => 'beta'])->getJson(APP.'/api/pos/v1/me')
        ->assertForbidden();
});

it('gives riders the same answer for an unknown phone', function () {
    $this->postJson(APP.'/api/rider/v1/login', ['phone' => '01944444444', 'password' => 'ride1234'])
        ->assertUnprocessable()->assertJsonPath('errors.phone.0', 'The phone number or password is incorrect.');
});
