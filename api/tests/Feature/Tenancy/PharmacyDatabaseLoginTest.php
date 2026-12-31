<?php

use App\Models\Central\Tenant;
use Illuminate\Support\Facades\DB;

/*
 * Shared hosting gives every database its own MySQL user, so a pharmacy can carry its
 * own database login. It is stored encrypted with the app key and used only for that
 * pharmacy's connection.
 */
it('keeps a pharmacy database password encrypted and out of its array form', function () {
    $tenant = Tenant::create(['code' => 'login-a', 'name' => 'A', 'db_username' => 'acct_ph_9', 'db_password' => 's3cret$pw']);

    $raw = DB::connection('central')->table('tenants')->where('id', $tenant->id)->value('db_password');
    expect($raw)->not->toContain('s3cret')
        ->and($tenant->fresh()->db_password)->toBe('s3cret$pw')
        ->and($tenant->fresh()->toArray())->not->toHaveKey('db_password');
});
