<?php

use App\Models\User;
use App\Models\Warehouse;

// Staff sign in at the shared link with email or phone; the response carries a bearer token and the pharmacy.
it('logs in with email and returns a token, the pharmacy and the me payload', function () {
    $user = posUser('Cashier');

    $res = $this->postJson('/api/pos/v1/auth/login', ['login' => $user->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('tenant.code', 'test')
        ->assertJsonPath('user.username', $user->username)
        ->assertJsonPath('user.role', 'Cashier')
        ->assertJsonPath('user.warehouses.0.id', $this->warehouse->id)
        ->assertJsonFragment(['pos.sell']);

    expect($res->json('token'))->toBeString()
        ->and($user->fresh()->last_login_at)->not->toBeNull()
        ->and($user->tokens()->first()->abilities)->toBe(['staff']);
});

it('tells the POS which branches a user may work in and where to start', function () {
    $other = Warehouse::create(['code' => 'UTT', 'name' => 'Uttara', 'type' => 'store', 'is_active' => true]);
    $user = posUser('Cashier', $other);

    $this->actingAs($user)->getJson('/api/pos/v1/me')->assertOk()
        ->assertJsonCount(1, 'warehouses')
        ->assertJsonPath('warehouses.0.id', $other->id)
        ->assertJsonPath('defaultWarehouseId', $other->id);
});

it('rejects a wrong password without revealing which field was wrong', function () {
    $user = posUser();

    $this->postJson('/api/pos/v1/auth/login', ['login' => $user->email, 'password' => 'nope'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['login' => 'These credentials do not match our records.']);
    expect($user->tokens()->count())->toBe(0);
});

it('rejects inactive users', function () {
    $user = posUser();
    $user->update(['is_active' => false]);

    $this->postJson('/api/pos/v1/auth/login', ['login' => $user->email, 'password' => 'password'])->assertUnprocessable();
});

it('locks out after five failed attempts', function () {
    $user = posUser();
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/pos/v1/auth/login', ['login' => $user->email, 'password' => 'bad']);
    }

    $this->postJson('/api/pos/v1/auth/login', ['login' => $user->email, 'password' => 'password'])->assertStatus(429);
});

it('returns 401 for guests', function () {
    $this->getJson('/api/pos/v1/me')->assertUnauthorized();
    $this->postJson('/api/pos/v1/sales', [])->assertUnauthorized();
});

it('gives Admin the wildcard permission', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Admin');

    $this->actingAs($admin)->getJson('/api/pos/v1/me')->assertOk()->assertJsonPath('permissions', ['*']);
});

it('denies routes the role has no permission for', function () {
    $cashier = posUser('Cashier');

    $this->actingAs($cashier)->postJson('/api/pos/v1/purchases', [], ['Idempotency-Key' => 'k1'])->assertForbidden();
});

it('changes the password only with the current one', function () {
    $user = posUser();

    $this->actingAs($user)->putJson('/api/pos/v1/me/password', ['currentPassword' => 'wrong', 'password' => 'n3w-Passw0rd', 'password_confirmation' => 'n3w-Passw0rd'])
        ->assertJsonValidationErrors('currentPassword');
    $this->actingAs($user)->putJson('/api/pos/v1/me/password', ['currentPassword' => 'password', 'password' => 'n3w-Passw0rd', 'password_confirmation' => 'n3w-Passw0rd'])
        ->assertOk();
});
