<?php

use App\Tenancy\TenantContext;

/*
 * Shared hosting gives every pharmacy database its own MySQL user: the pharmacy's
 * connection uses that login, and every other pharmacy (or none) the shared one.
 */
beforeEach(function () {
    $this->own = provisionBareTenant('login-own');
    $this->shared = provisionBareTenant('login-shared');
    $this->own->update(['db_username' => 'acct_ph_7', 'db_password' => 'pw-7']);
});

afterEach(function () {
    dropBareTenants([$this->own, $this->shared]);
});

it('connects to each pharmacy with its own database login and back to the shared one', function () {
    $login = fn () => [config('database.connections.tenant.username'), config('database.connections.tenant.password')];
    $defaults = $login();
    $context = app(TenantContext::class);

    $context->initialize($this->own);
    expect($login())->toBe(['acct_ph_7', 'pw-7']);

    $context->initialize($this->shared);
    expect($login())->toBe($defaults);

    $context->initialize($this->own);
    $context->end();
    expect($login())->toBe($defaults);
});
