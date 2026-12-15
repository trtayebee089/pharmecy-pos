<?php

use App\Models\Central\Domain;
use App\Models\Central\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\URL;

it('refuses pharmacy routes on the shared link without a pharmacy', function (string $method, string $uri) {
    $this->withoutHeader('X-Tenant')->json($method, $uri)
        ->assertNotFound()->assertJsonPath('code', 'tenant_not_found');
})->with([
    ['GET', '/api/pos/v1/me'],
    ['GET', '/api/v1/products'],
    ['GET', '/api/rider/v1/me'],
    ['POST', '/api/webhooks/steadfast'],
]);

it('refuses an unknown pharmacy code', function () {
    $this->withHeader('X-Tenant', 'nobody')->getJson('/api/v1/products')
        ->assertNotFound()->assertJsonPath('code', 'tenant_not_found');
});

it('lets the sign-in routes through without a pharmacy', function (string $uri) {
    $response = $this->withoutHeader('X-Tenant')->postJson($uri, []);

    expect($response->status())->not->toBe(404);
})->with(['/api/pos/v1/auth/login', '/api/rider/v1/login']);

it('refuses a cancelled pharmacy and one still being set up', function (string $status, int $http, string $code) {
    Tenant::create(['code' => 'other', 'name' => 'Other', 'status' => $status]);

    $this->withHeader('X-Tenant', 'other')->getJson('/api/v1/products')
        ->assertStatus($http)->assertJsonPath('code', $code);
})->with([
    ['cancelled', 403, 'tenant_cancelled'],
    ['provisioning', 503, 'tenant_not_ready'],
    ['provisioning_failed', 503, 'tenant_not_ready'],
]);

it('picks the pharmacy from the host on its own domain and ignores X-Tenant there', function () {
    Tenant::create(['code' => 'other', 'name' => 'Other', 'status' => 'active']);
    Domain::create(['host' => 'test.hivelabsbd.com', 'tenant_id' => $this->testTenant->id, 'is_primary' => true]);

    $this->withHeader('X-Tenant', 'other')->getJson('http://test.hivelabsbd.com/api/v1/products')->assertOk();
    $this->withoutHeader('X-Tenant')->getJson('http://nobody.hivelabsbd.com/api/v1/products')
        ->assertNotFound()->assertJsonPath('code', 'tenant_not_found');
});

it('builds links and callback URLs on the pharmacy\'s own host', function () {
    Domain::create(['host' => 'test.hivelabsbd.com', 'tenant_id' => $this->testTenant->id, 'is_primary' => true]);
    app(TenantContext::class)->initialize($this->testTenant->fresh());

    expect(URL::to('/api/v1/payments/bkash/callback'))->toStartWith('http://test.hivelabsbd.com/')
        ->and(URL::signedRoute('finance.attachment', ['entry' => 1]))->toStartWith('http://test.hivelabsbd.com/');
});
