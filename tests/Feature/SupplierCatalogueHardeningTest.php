<?php

use App\Models\Provider;
use App\Models\Tenant;
use App\Services\Providers\VtpassReadOnlyCatalogueClient;
use App\Services\Subscriptions\SubscriptionEntitlementService;
use App\Services\Webhooks\WebhookUrlPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('reads the VTpass catalogue status from code, not response_description', function () {
    $provider = new Provider(['adapter' => 'vtpass', 'environment' => 'sandbox',
        'credentials_encrypted' => ['api_key' => 'k', 'public_key' => 'p'],
        'settings' => ['base_url' => 'https://sandbox.vtpass.com/api']]);
    Http::fake(['https://sandbox.vtpass.com/api/service-categories' => Http::response([
        'code' => '000', 'response_description' => 'TRANSACTION SUCCESSFUL',
        'content' => [['identifier' => 'data', 'name' => 'Data']],
    ], 200)]);

    expect((new VtpassReadOnlyCatalogueClient())->get($provider, 'service-categories')['content'][0]['identifier'])->toBe('data');
});

it('rejects CGNAT, mapped-loopback and NAT64 webhook destinations', function () {
    $policy = new WebhookUrlPolicy();
    foreach (['100.64.0.1', '198.18.0.1', '192.0.0.1', '::ffff:127.0.0.1', '64:ff9b::a9fe:a9fe'] as $ip) {
        expect(fn () => $policy->pinnedResolveOptions('hooks.example.com', 443, [$ip]))
            ->toThrow(InvalidArgumentException::class);
    }
    expect($policy->pinnedResolveOptions('hooks.example.com', 443, ['8.8.8.8']))->toBeArray();
});

it('does not grant sandbox-starter entitlements in a live provider environment', function () {
    $tenant = Tenant::create(['name' => 'Sandbox Tenant', 'slug' => 'sandbox-tenant', 'status' => 'active', 'timezone' => 'Africa/Lagos', 'currency' => 'NGN']);
    $service = new SubscriptionEntitlementService();

    config(['providers.environment' => 'sandbox']);
    expect($service->allows((int) $tenant->id, 'vtu_enabled'))->toBeTrue();

    config(['providers.environment' => 'live']);
    expect($service->allows((int) $tenant->id, 'vtu_enabled'))->toBeFalse()
        ->and($service->allows((int) $tenant->id, 'api_enabled'))->toBeFalse();
});

it('never treats the string false as an entitlement', function () {
    $tenant = Tenant::create(['name' => 'String Tenant', 'slug' => 'string-tenant', 'status' => 'active', 'timezone' => 'Africa/Lagos', 'currency' => 'NGN']);
    $planId = DB::table('plans')->insertGetId(['code' => 'string-plan', 'name' => 'String', 'price_minor' => 100,
        'currency' => 'NGN', 'billing_interval' => 'month', 'entitlements' => json_encode(['vtu_enabled' => 'false']),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('subscriptions')->insert(['tenant_id' => $tenant->id, 'plan_id' => $planId, 'status' => 'active',
        'starts_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);

    expect((new SubscriptionEntitlementService())->allows((int) $tenant->id, 'vtu_enabled'))->toBeFalse();
});
