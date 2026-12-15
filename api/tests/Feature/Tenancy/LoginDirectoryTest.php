<?php

use App\Models\Central\Tenant;
use App\Models\Central\TenantLogin;
use App\Models\Rider;
use App\Models\User;
use App\Tenancy\LoginDirectory;
use Illuminate\Support\Facades\DB;

const CLASH = 'This phone/email is already registered on the platform; use another one.';

function otherPharmacyUses(string $login): Tenant
{
    $other = Tenant::firstOrCreate(['code' => 'other'], ['name' => 'Other', 'status' => 'active']);
    TenantLogin::create(['login' => $login, 'tenant_id' => $other->id, 'kind' => 'staff', 'subject_id' => 99]);

    return $other;
}

function newUserPayload(array $over = []): array
{
    return $over + ['name' => 'Salma', 'username' => 'salma', 'role' => 'Cashier', 'warehouses' => [test()->warehouse->id], 'password' => 'secret123'];
}

it('normalises emails and phones', function () {
    $dir = app(LoginDirectory::class);

    expect($dir->normalize('  X@Shop.TEST '))->toBe('x@shop.test')
        ->and($dir->normalize('+8801712345678'))->toBe('01712345678')
        ->and($dir->normalize('01712-345678'))->toBe('01712345678')
        ->and($dir->normalize('salma'))->toBeNull()
        ->and($dir->normalize('salma@users.invalid'))->toBeNull();
});

it('registers a staff member by email and phone in the platform directory', function () {
    $user = User::factory()->create(['email' => 'X@Shop.test', 'phone' => '+8801712345678']);

    $found = app(LoginDirectory::class)->find('x@shop.test');
    expect($found->tenant_id)->toBe($this->testTenant->id)
        ->and($found->kind)->toBe('staff')
        ->and($found->subject_id)->toBe($user->id)
        ->and(app(LoginDirectory::class)->find('01712345678')?->subject_id)->toBe($user->id);
});

it('refuses a staff email already used at another pharmacy', function () {
    otherPharmacyUses('taken@shop.test');

    $this->actingAs(posUser('Admin'))->postJson('/api/pos/v1/admin/users', newUserPayload(['email' => 'Taken@shop.test']), ['Idempotency-Key' => uniqid('k', true)])
        ->assertUnprocessable()->assertJsonPath('errors.email.0', CLASH);
    expect(User::where('username', 'salma')->exists())->toBeFalse();
});

it('refuses a staff phone already used at another pharmacy in any format', function () {
    otherPharmacyUses('01712345678');

    $this->actingAs(posUser('Admin'))->postJson('/api/pos/v1/admin/users', newUserPayload(['phone' => '+880 1712-345678']), ['Idempotency-Key' => uniqid('k', true)])
        ->assertUnprocessable()->assertJsonPath('errors.phone.0', CLASH);
});

it('needs an email or a phone for a new staff member', function () {
    $this->actingAs(posUser('Admin'))->postJson('/api/pos/v1/admin/users', newUserPayload(), ['Idempotency-Key' => uniqid('k', true)])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('creates a staff member with only a phone and keeps no placeholder email', function () {
    $this->actingAs(posUser('Admin'))->postJson('/api/pos/v1/admin/users', newUserPayload(['phone' => '01812345678']), ['Idempotency-Key' => uniqid('k', true)])
        ->assertCreated()->assertJsonPath('phone', '01812345678')->assertJsonPath('email', '');

    expect(User::where('username', 'salma')->value('email'))->toBeNull()
        ->and(app(LoginDirectory::class)->find('01812345678'))->not->toBeNull();
});

it('frees the old email when it changes, and every login when the user is deleted', function () {
    $user = User::factory()->create(['email' => 'old@shop.test']);
    $user->update(['email' => 'new@shop.test']);

    expect(app(LoginDirectory::class)->find('old@shop.test'))->toBeNull()
        ->and(app(LoginDirectory::class)->find('new@shop.test'))->not->toBeNull();

    $user->delete();
    expect(app(LoginDirectory::class)->find('new@shop.test'))->toBeNull();
});

it('treats a user saved without an active flag as active, like the database default', function () {
    User::factory()->create(['email' => 'default@shop.test']);
    Rider::create(['name' => 'R', 'phone' => '01612345678', 'password' => 'secret12']);

    expect(app(LoginDirectory::class)->find('default@shop.test')->active)->toBeTrue()
        ->and(app(LoginDirectory::class)->find('01612345678')->active)->toBeTrue();
});

it('marks a disabled user inactive in the directory', function () {
    $user = User::factory()->create(['email' => 'off@shop.test']);
    $user->update(['is_active' => false]);

    expect(app(LoginDirectory::class)->find('off@shop.test')->active)->toBeFalse();
});

it('registers a rider only once they have app access', function () {
    $rider = Rider::create(['name' => 'Karim', 'phone' => '01912345678', 'status' => 'active']);
    expect(app(LoginDirectory::class)->find('01912345678'))->toBeNull();

    $rider->update(['password' => 'secret12']);
    expect(app(LoginDirectory::class)->find('01912345678')?->kind)->toBe('rider');

    $rider->update(['password' => null]);
    expect(app(LoginDirectory::class)->find('01912345678'))->toBeNull();
});

it('refuses a rider phone already used at another pharmacy', function () {
    otherPharmacyUses('01912345678');

    $this->actingAs(posUser('Admin'))->postJson('/api/pos/v1/delivery/riders', ['name' => 'Karim', 'phone' => '01912345678', 'password' => 'secret12'])
        ->assertUnprocessable()->assertJsonPath('errors.phone.0', CLASH);
});

it('leaves the directory alone when a save changes nothing it records', function () {
    $user = User::factory()->create(['email' => 'quiet@shop.test']);
    $rider = Rider::create(['name' => 'R', 'phone' => '01612345678', 'password' => 'secret12']);
    DB::connection('central')->flushQueryLog();
    DB::connection('central')->enableQueryLog();

    $user->forceFill(['last_login_at' => now()])->save();
    $rider->forceFill(['last_seen_at' => now()])->save();

    expect(DB::connection('central')->getQueryLog())->toBe([]);
});

it('keeps the directory as it was when the pharmacy transaction rolls back', function () {
    $user = User::factory()->create(['email' => 'before@shop.test']);

    try {
        DB::transaction(function () use ($user) {
            User::factory()->create(['email' => 'rolled@shop.test']);
            $user->update(['email' => 'after@shop.test']);
            throw new RuntimeException('later step failed');
        });
    } catch (RuntimeException) {
    }

    $directory = app(LoginDirectory::class);
    expect($directory->find('rolled@shop.test'))->toBeNull()
        ->and($directory->find('after@shop.test'))->toBeNull()
        ->and($directory->find('before@shop.test')?->subject_id)->toBe($user->id);
});
