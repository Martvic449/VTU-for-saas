<?php
namespace App\Http\Controllers;
use App\Jobs\DeliverWebhook;
use App\Services\AuditLogger;
use App\Services\Webhooks\WebhookUrlPolicy;
use App\Services\Subscriptions\SubscriptionEntitlementService;
use InvalidArgumentException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class DeveloperWebhookController
{
    private const EVENTS = ['transaction.pending','transaction.successful','transaction.failed','wallet.deposit.successful','subscription.status_changed'];

    private function authorizeOwner(Request $request, int $tenant): void
    {
        $current = $request->attributes->get('tenant');
        abort_unless($current && (int) $current->id === $tenant, 404);
        abort_unless($request->user()->tenants()->whereKey($tenant)->wherePivot('status', 'active')->wherePivot('role', 'tenant-owner')->exists(), 403);
    }

    private function endpoint(int $tenant, int $endpoint): object
    {
        $record = DB::table('webhook_endpoints')->where('id', $endpoint)->where('tenant_id', $tenant)->first();
        abort_unless($record, 404);
        return $record;
    }

    public function store(Request $request, int $tenant, AuditLogger $audit, WebhookUrlPolicy $urlPolicy, SubscriptionEntitlementService $entitlements): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        abort_unless($entitlements->allows($tenant, 'api_enabled'), 402, 'The tenant subscription does not include API access or is not active.');
        abort_if(DB::table('webhook_endpoints')->where('tenant_id', $tenant)->where('status', 'active')->count() >= 10, 422, 'Active webhook endpoint limit reached.');
        $data = $request->validate(['url' => ['required', 'url', 'starts_with:https://', 'max:2000'], 'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(self::EVENTS)]]);
        try { $urlPolicy->assertPublicHttps($data['url']); } catch (InvalidArgumentException $exception) { return response()->json(['message' => $exception->getMessage()], 422); }
        $secret = Str::random(64);
        $id = DB::table('webhook_endpoints')->insertGetId(['tenant_id' => $tenant, 'api_client_id' => null, 'url' => $data['url'],
            'secret_encrypted' => encrypt($secret), 'events' => json_encode(array_values($data['events'])), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $audit->record('webhook.created', $tenant, 'webhook_endpoints', (string) $id, 'Tenant webhook endpoint created');
        return response()->json(['data' => ['id' => $id, 'secret' => $secret]], 201);
    }

    public function index(Request $request, int $tenant): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        return response()->json(['data' => DB::table('webhook_endpoints')->where('tenant_id', $tenant)->select(['id','url','events','status','created_at','updated_at'])->latest()->paginate(20)]);
    }

    public function update(Request $request, int $tenant, int $endpoint, AuditLogger $audit, WebhookUrlPolicy $urlPolicy, SubscriptionEntitlementService $entitlements): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        $record = $this->endpoint($tenant, $endpoint);
        $data = $request->validate([
            'url' => ['sometimes', 'url', 'starts_with:https://', 'max:2000'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(self::EVENTS)],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        abort_unless(isset($data['url']) || isset($data['events']) || isset($data['status']), 422, 'No webhook changes were supplied.');
        $nextStatus = $data['status'] ?? $record->status;
        $nextUrl = $data['url'] ?? $record->url;
        if ($nextStatus === 'active') {
            abort_unless($entitlements->allows($tenant, 'api_enabled'), 402, 'The tenant subscription does not include API access or is not active.');
            try { $urlPolicy->assertPublicHttps($nextUrl); } catch (InvalidArgumentException $exception) { return response()->json(['message' => $exception->getMessage()], 422); }
        }
        $update = ['updated_at' => now()];
        if (isset($data['url'])) $update['url'] = $data['url'];
        if (isset($data['events'])) $update['events'] = json_encode(array_values($data['events']));
        if (isset($data['status'])) $update['status'] = $data['status'];
        DB::table('webhook_endpoints')->where('id', $endpoint)->where('tenant_id', $tenant)->update($update);
        $audit->record('webhook.updated', $tenant, 'webhook_endpoints', (string) $endpoint, $data['reason'],
            ['fields' => array_values(array_diff(array_keys($update), ['updated_at']))]);
        return response()->json(['data' => DB::table('webhook_endpoints')->where('id', $endpoint)->select(['id','url','events','status','created_at','updated_at'])->first()]);
    }

    public function destroy(Request $request, int $tenant, int $endpoint, AuditLogger $audit): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        $record = $this->endpoint($tenant, $endpoint);
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        DB::transaction(function () use ($tenant, $endpoint): void {
            DB::table('webhook_endpoints')->where('id', $endpoint)->where('tenant_id', $tenant)
                ->update(['status' => 'inactive', 'updated_at' => now()]);
            DB::table('webhook_deliveries')->where('webhook_endpoint_id', $endpoint)
                ->whereIn('status', ['pending', 'retrying', 'queued'])
                ->update(['status' => 'abandoned', 'next_attempt_at' => null, 'updated_at' => now()]);
        }, 3);
        $audit->record('webhook.deleted', $tenant, 'webhook_endpoints', (string) $endpoint, $data['reason'], ['before' => $record->status]);
        return response()->json(['message' => 'Webhook endpoint deactivated and pending deliveries abandoned. Delivery history is retained for audit.']);
    }

    public function rotateSecret(Request $request, int $tenant, int $endpoint, AuditLogger $audit): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        $this->endpoint($tenant, $endpoint);
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        $secret = Str::random(64);
        DB::table('webhook_endpoints')->where('id', $endpoint)->where('tenant_id', $tenant)
            ->update(['secret_encrypted' => encrypt($secret), 'updated_at' => now()]);
        $audit->record('webhook.secret_rotated', $tenant, 'webhook_endpoints', (string) $endpoint, $data['reason']);
        return response()->json(['data' => ['id' => $endpoint, 'secret' => $secret]]);
    }

    public function testPing(Request $request, int $tenant, int $endpoint, AuditLogger $audit, WebhookUrlPolicy $urlPolicy, SubscriptionEntitlementService $entitlements): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        $record = $this->endpoint($tenant, $endpoint);
        abort_unless($record->status === 'active', 409, 'Only an active webhook endpoint can receive a test ping.');
        abort_unless($entitlements->allows($tenant, 'api_enabled'), 402, 'The tenant subscription does not include API access or is not active.');
        try { $urlPolicy->assertPublicHttps($record->url); } catch (InvalidArgumentException $exception) { return response()->json(['message' => $exception->getMessage()], 422); }
        $eventId = (string) Str::uuid();
        $deliveryId = DB::table('webhook_deliveries')->insertGetId([
            'webhook_endpoint_id' => $endpoint, 'event_id' => $eventId, 'event_type' => 'webhook.test',
            'payload' => json_encode(['test' => true, 'endpoint_id' => $endpoint, 'tenant_id' => $tenant]),
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => DeliverWebhook::dispatch($deliveryId));
        $audit->record('webhook.test_ping', $tenant, 'webhook_endpoints', (string) $endpoint, 'Tenant owner requested webhook test ping');
        return response()->json(['data' => ['delivery_id' => $deliveryId, 'event_id' => $eventId, 'status' => 'pending']], 202);
    }

    public function setStatus(Request $request, int $tenant, int $endpoint, AuditLogger $audit, WebhookUrlPolicy $urlPolicy, SubscriptionEntitlementService $entitlements): JsonResponse
    {
        $this->authorizeOwner($request, $tenant);
        $data = $request->validate(['status' => ['required', 'in:active,inactive'], 'reason' => ['required', 'string', 'min:8', 'max:500']]);
        $record = $this->endpoint($tenant, $endpoint);
        if ($data['status'] === 'active') {
            abort_unless($entitlements->allows($tenant, 'api_enabled'), 402, 'The tenant subscription does not include API access or is not active.');
            try { $urlPolicy->assertPublicHttps($record->url); } catch (InvalidArgumentException $exception) { return response()->json(['message' => $exception->getMessage()], 422); }
        }
        DB::table('webhook_endpoints')->where('id', $endpoint)->where('tenant_id', $tenant)->update(['status' => $data['status'], 'updated_at' => now()]);
        $audit->record('webhook.status_changed', $tenant, 'webhook_endpoints', (string) $endpoint, $data['reason'], ['before' => $record->status, 'after' => $data['status']]);
        return response()->json(['message' => 'Webhook endpoint status updated.']);
    }
}
