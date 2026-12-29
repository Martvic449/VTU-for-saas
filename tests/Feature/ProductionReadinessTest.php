<?php

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Services\Accounting\WalletBalanceService;
use App\Services\Accounting\WalletProvisioningService;
use App\Services\Developers\ApiKeyService;
use App\Services\Developers\IpAllowlist;
use App\Services\MfaRecoveryCodeService;
use App\Services\Outbox\OutboxProcessor;
use App\Services\Payments\DepositPostingService;
use App\Services\Reconciliation\LedgerReconciliationService;
use App\Services\Subscriptions\SubscriptionBillingService;
use App\Services\Subscriptions\SubscriptionEntitlementService;
use App\Services\Transactions\TransactionStateMachine;
use App\Services\Transactions\VtuTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function prUser(string $prefix = 'user'): User
{
    $user = User::create(['name' => 'Test '.Str::random(6), 'email' => $prefix.'-'.Str::lower(Str::random(10)).'@example.test',
        'password' => 'long-test-password-123']);
    $user->forceFill(['status' => 'active', 'email_verified_at' => now()])->save();
    return $user->fresh();
}

function prFundWallet(int $walletId, int $amountMinor, string $reference): void
{
    $mapping = DB::table('wallet_ledger_accounts')->where('wallet_id', $walletId)->first();
    $clearing = DB::table('ledger_accounts')->where('code', 'PAYMENT_CLEARING_NGN')->first();
    app(LedgerService::class)->post('test.funding', 'NGN', [
        ['account_id' => (int) $clearing->id, 'side' => 'debit', 'amount_minor' => $amountMinor],
        ['account_id' => (int) $mapping->ledger_account_id, 'side' => 'credit', 'amount_minor' => $amountMinor],
    ], $reference);
}

function prTenantWithPlan(array $entitlements = ['api_enabled' => true, 'vtu_enabled' => true], int $priceMinor = 0, string $status = 'active'): array
{
    $tenant = Tenant::create(['name' => 'Tenant '.Str::random(6), 'slug' => 'tenant-'.Str::lower(Str::random(10)),
        'status' => 'active', 'timezone' => 'Africa/Lagos', 'currency' => 'NGN']);
    $planId = DB::table('plans')->insertGetId(['code' => 'plan-'.Str::lower(Str::random(10)), 'name' => 'Test plan',
        'price_minor' => $priceMinor, 'currency' => 'NGN', 'billing_interval' => 'month',
        'entitlements' => json_encode($entitlements), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $subscriptionId = DB::table('subscriptions')->insertGetId(['tenant_id' => $tenant->id, 'plan_id' => $planId,
        'status' => $status, 'starts_at' => now()->subMinute(), 'ends_at' => now()->addMonth(),
        'created_at' => now(), 'updated_at' => now()]);
    return [$tenant, $planId, $subscriptionId];
}

it('does not grant entitlements from the string false', function () {
    [$tenant] = prTenantWithPlan(['api_enabled' => 'false', 'vtu_enabled' => true]);
    expect(app(SubscriptionEntitlementService::class)->allows($tenant->id, 'api_enabled'))->toBeFalse()
        ->and(app(SubscriptionEntitlementService::class)->allows($tenant->id, 'vtu_enabled'))->toBeTrue();
});

it('returns a negative derived wallet balance instead of crashing finance screens', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    $user = prUser('negative');
    $walletId = app(WalletProvisioningService::class)->create('user', $user->id);
    $mapping = DB::table('wallet_ledger_accounts')->where('wallet_id', $walletId)->first();
    $clearing = DB::table('ledger_accounts')->where('code', 'PAYMENT_CLEARING_NGN')->first();
    app(LedgerService::class)->post('test.chargeback', 'NGN', [
        ['account_id' => (int) $mapping->ledger_account_id, 'side' => 'debit', 'amount_minor' => 500],
        ['account_id' => (int) $clearing->id, 'side' => 'credit', 'amount_minor' => 500],
    ], 'TEST-NEGATIVE-'.$walletId);
    expect(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(-500);
});

it('credits a failed deposit after late verified settlement and honours refund review blocks', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    $user = prUser('deposit-late');
    $walletId = app(WalletProvisioningService::class)->create('user', $user->id);
    foreach (['DEP-LATE-1' => 'failed', 'DEP-BLOCK-1' => 'pending'] as $reference => $status) {
        DB::table('deposits')->insert(['wallet_id' => $walletId, 'reference' => $reference, 'gateway' => 'test',
            'amount_minor' => 10000, 'currency' => 'NGN', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }
    $posting = app(DepositPostingService::class);
    $verified = fn (string $ref) => ['status' => 'successful', 'amount_minor' => 10000, 'currency' => 'NGN', 'reference' => $ref];
    expect($posting->recordVerifiedSuccess('test', 'late-event', 'DEP-LATE-1', $verified('DEP-LATE-1')))->toBeTrue();
    $posting->flagUnderReview('test', 'DEP-BLOCK-1', 'Gateway reported a refund before credit.', [], true);
    expect($posting->recordVerifiedSuccess('test', 'blocked-event', 'DEP-BLOCK-1', $verified('DEP-BLOCK-1')))->toBeFalse()
        ->and(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(10000);
    $blockedId = DB::table('deposits')->where('reference', 'DEP-BLOCK-1')->value('id');
    $posting->clearReviewBlock((int) $blockedId, $user->id, 'Finance verified the refund signal was erroneous.');
    expect($posting->recordVerifiedSuccess('test', 'blocked-event-2', 'DEP-BLOCK-1', $verified('DEP-BLOCK-1')))->toBeTrue()
        ->and(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(20000);
});

it('pays a pending subscription from the tenant wallet exactly once and runs lifecycle transitions', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    [$tenant, , $subscriptionId] = prTenantWithPlan(['api_enabled' => true], 50000, 'pending_payment');
    $walletId = app(WalletProvisioningService::class)->create('tenant', $tenant->id, $tenant->id);
    $billing = app(SubscriptionBillingService::class);
    expect(fn () => $billing->payFromTenantWallet($subscriptionId))->toThrow(RuntimeException::class);
    prFundWallet($walletId, 60000, 'TEST-SUB-FUND-'.$walletId);
    $result = $billing->payFromTenantWallet($subscriptionId);
    expect($result['status'])->toBe('active')
        ->and(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(10000)
        ->and(DB::table('ledger_journals')->where('reference', 'SUB-'.$subscriptionId)->count())->toBe(1);
    expect($billing->payFromTenantWallet($subscriptionId)['already_paid'])->toBeTrue()
        ->and(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(10000);

    DB::table('subscriptions')->where('id', $subscriptionId)->update(['ends_at' => now()->subDay()]);
    $counts = $billing->runLifecycle();
    expect($counts['grace'])->toBe(1)
        ->and(DB::table('subscriptions')->where('id', $subscriptionId)->value('status'))->toBe('grace');
    DB::table('subscriptions')->where('id', $subscriptionId)->update(['grace_ends_at' => now()->subMinute()]);
    expect($billing->runLifecycle()['expired'])->toBe(1)
        ->and(DB::table('subscriptions')->where('id', $subscriptionId)->value('status'))->toBe('expired');
});

it('surfaces reconciliation exceptions and processes outbox events once', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    $user = prUser('recon');
    $walletId = app(WalletProvisioningService::class)->create('user', $user->id);
    $mapping = DB::table('wallet_ledger_accounts')->where('wallet_id', $walletId)->first();
    $clearing = DB::table('ledger_accounts')->where('code', 'PAYMENT_CLEARING_NGN')->first();
    app(LedgerService::class)->post('test.negative', 'NGN', [
        ['account_id' => (int) $mapping->ledger_account_id, 'side' => 'debit', 'amount_minor' => 100],
        ['account_id' => (int) $clearing->id, 'side' => 'credit', 'amount_minor' => 100],
    ], 'TEST-RECON-NEGATIVE');
    $result = app(LedgerReconciliationService::class)->run();
    expect($result['has_exceptions'])->toBeTrue()
        ->and($result['exceptions']['negative_wallets'])->not->toBeEmpty()
        ->and(DB::table('outbox_events')->where('event_type', 'reconciliation.exceptions')->exists())->toBeTrue();
    $counts = app(OutboxProcessor::class)->process();
    expect($counts['processed'])->toBeGreaterThan(0)
        ->and(DB::table('risk_events')->where('rule_code', 'outbox.reconciliation.exceptions')->count())->toBe(1);
    app(OutboxProcessor::class)->process();
    expect(DB::table('risk_events')->where('rule_code', 'outbox.reconciliation.exceptions')->count())->toBe(1);
});

it('manually refunds a never-dispatched reserved transaction and rejects direct status mutation', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    $user = prUser('manual');
    $walletId = app(WalletProvisioningService::class)->create('user', $user->id);
    prFundWallet($walletId, 5000, 'TEST-MANUAL-FUND');
    $serviceId = DB::table('service_catalogue')->insertGetId(['service_code' => 'manual-service', 'category' => 'airtime',
        'name' => 'Manual service', 'status' => 'active',
        'validation_schema' => json_encode(['phone' => ['required', 'regex:/^080[0-9]{8}$/']]),
        'created_at' => now(), 'updated_at' => now()]);
    $providerId = DB::table('providers')->insertGetId(['code' => 'manual-provider', 'name' => 'Manual provider',
        'adapter' => 'configured_http', 'environment' => 'sandbox', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('provider_services')->insert(['provider_id' => $providerId, 'service_catalogue_id' => $serviceId,
        'provider_product_code' => 'MANUAL-1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('pricing_rules')->insert(['service_catalogue_id' => $serviceId, 'cost_minor' => 900, 'sell_minor' => 1000,
        'currency' => 'NGN', 'effective_from' => now()->subMinute(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $transactions = app(VtuTransactionService::class);
    expect(fn () => $transactions->reserve($walletId, $serviceId, 'manual-amount-key', ['phone' => '08000000000', 'amount' => 9999]))
        ->toThrow(RuntimeException::class);
    $tx = $transactions->reserve($walletId, $serviceId, 'manual-key', ['phone' => '08000000000', 'amount' => 10]);
    $transactions->manualResolve((int) $tx['id'], 'failed', $user->id, 'Supplier ticket confirmed never dispatched.');
    expect(DB::table('transactions')->where('id', $tx['id'])->value('status'))->toBe('failed')
        ->and(app(WalletBalanceService::class)->availableMinor($walletId))->toBe(5000)
        ->and(fn () => (new TransactionStateMachine())->transition((int) $tx['id'], 'successful'))->toThrow(RuntimeException::class);
});

it('matches CIDR allowlists and consumes MFA recovery codes once', function () {
    $allowlist = app(IpAllowlist::class);
    expect($allowlist->isValidEntry('203.0.113.0/24'))->toBeTrue()
        ->and($allowlist->allows('203.0.113.55', ['203.0.113.0/24']))->toBeTrue()
        ->and($allowlist->allows('203.0.114.55', ['203.0.113.0/24']))->toBeFalse()
        ->and($allowlist->isValidEntry('203.0.113.0/99'))->toBeFalse();
    $user = prUser('recovery');
    $codes = app(MfaRecoveryCodeService::class)->generate($user);
    expect(app(MfaRecoveryCodeService::class)->consume($user->fresh(), $codes[0]))->toBeTrue()
        ->and(app(MfaRecoveryCodeService::class)->consume($user->fresh(), $codes[0]))->toBeFalse();
});

it('rejects sandbox developer purchases in live mode and exposes scoped service discovery', function () {
    app(\Database\Seeders\ChartOfAccountsSeeder::class)->run();
    [$tenant] = prTenantWithPlan();
    $owner = prUser('developer-owner');
    $tenant->users()->attach($owner->id, ['role' => 'tenant-owner', 'status' => 'active']);
    $walletId = app(WalletProvisioningService::class)->create('tenant', $tenant->id, $tenant->id);
    prFundWallet($walletId, 100000, 'TEST-DEV-FUND');
    $serviceId = DB::table('service_catalogue')->insertGetId(['service_code' => 'dev-airtime', 'category' => 'airtime',
        'name' => 'Developer airtime', 'status' => 'active',
        'validation_schema' => json_encode(['phone' => ['required', 'regex:/^080[0-9]{8}$/']]),
        'created_at' => now(), 'updated_at' => now()]);
    $providerId = DB::table('providers')->insertGetId(['code' => 'dev-provider', 'name' => 'Developer provider',
        'adapter' => 'configured_http', 'environment' => 'sandbox', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('provider_services')->insert(['provider_id' => $providerId, 'service_catalogue_id' => $serviceId,
        'provider_product_code' => 'DEV-1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('pricing_rules')->insert(['service_catalogue_id' => $serviceId, 'cost_minor' => 900, 'sell_minor' => 1000,
        'currency' => 'NGN', 'effective_from' => now()->subMinute(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $clientId = DB::table('api_clients')->insertGetId(['tenant_id' => $tenant->id, 'user_id' => $owner->id,
        'name' => 'Sandbox client', 'environment' => 'sandbox',
        'scopes' => json_encode(['transactions:read', 'transactions:write', 'balance:read']),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $key = app(ApiKeyService::class)->create($clientId, 'Test key', ['transactions:read', 'transactions:write', 'balance:read']);
    $this->withHeader('X-API-Key', $key['secret'])->getJson('/api/v1/developer/services')
        ->assertOk()->assertJsonFragment(['service_code' => 'dev-airtime', 'sell_minor' => 1000])
        ->assertJsonMissing(['cost_minor' => 900]);
    config(['providers.environment' => 'live']);
    $this->withHeaders(['X-API-Key' => $key['secret'], 'Idempotency-Key' => 'sandbox-live-key'])
        ->postJson('/api/v1/developer/transactions', ['service_code' => 'dev-airtime', 'customer' => ['phone' => '08000000000']])
        ->assertForbidden()->assertJsonPath('error.code', 'environment_mismatch');
});

it('updates rotates tests and deletes tenant webhooks with owner authorization', function () {
    [$tenant] = prTenantWithPlan();
    TenantDomain::create(['tenant_id' => $tenant->id, 'hostname' => 'hooks.example.test', 'is_primary' => true,
        'verified_at' => now(), 'tls_status' => 'active']);
    $owner = prUser('webhook-owner');
    $tenant->users()->attach($owner->id, ['role' => 'tenant-owner', 'status' => 'active']);
    $endpointId = DB::table('webhook_endpoints')->insertGetId(['tenant_id' => $tenant->id,
        'url' => 'https://hooks.example/webhook', 'secret_encrypted' => encrypt('old-secret'),
        'events' => json_encode(['transaction.successful']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    \Laravel\Sanctum\Sanctum::actingAs($owner, ['full-access']);
    $base = 'http://hooks.example.test/api/v1/tenants/'.$tenant->id.'/webhooks/'.$endpointId;
    $this->patchJson($base, ['events' => ['transaction.failed'], 'reason' => 'Owner updated subscribed events'])
        ->assertOk()->assertJsonPath('data.status', 'active');
    $rotated = $this->postJson($base.'/rotate-secret', ['reason' => 'Owner rotated signing secret'])->assertOk();
    expect($rotated->json('data.secret'))->not->toBe('old-secret');
    Http::fake(['https://hooks.example/webhook' => Http::response(['ok' => true], 200)]);
    $this->postJson($base.'/test')->assertAccepted();
    expect(DB::table('webhook_deliveries')->where('webhook_endpoint_id', $endpointId)->where('event_type', 'webhook.test')->exists())->toBeTrue();
    $this->deleteJson($base, ['reason' => 'Owner removed webhook endpoint'])->assertOk();
    expect(DB::table('webhook_endpoints')->where('id', $endpointId)->value('status'))->toBe('inactive');
});
