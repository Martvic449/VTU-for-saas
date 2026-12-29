<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\Subscriptions\SubscriptionBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TenantSubscriptionController
{
    public function pay(Request $request, int $tenant, int $subscription, SubscriptionBillingService $billing, AuditLogger $audit): JsonResponse
    {
        $record = DB::table('subscriptions')->where('id', $subscription)->where('tenant_id', $tenant)->first();
        abort_unless($record, 404);
        abort_unless($request->user()->tenants()->whereKey($tenant)->wherePivot('status', 'active')->wherePivot('role', 'tenant-owner')->exists(), 403);
        $data = $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            $result = $billing->payFromTenantWallet($subscription, (int) $request->user()->id);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
        $audit->record('subscription.paid_from_wallet', $tenant, 'subscriptions', (string) $subscription,
            'Tenant owner paid subscription from tenant wallet', ['amount_minor' => $result['amount_minor'], 'already_paid' => $result['already_paid']]);
        return response()->json(['data' => $result]);
    }

    public function payWeb(Request $request, int $subscription, SubscriptionBillingService $billing, AuditLogger $audit): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($tenant && $tenant->status === 'active', 404);
        abort_unless($request->user()->tenants()->whereKey($tenant->id)->wherePivot('status', 'active')->wherePivot('role', 'tenant-owner')->exists(), 403);
        abort_unless(DB::table('subscriptions')->where('id', $subscription)->where('tenant_id', $tenant->id)->exists(), 404);
        $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            $result = $billing->payFromTenantWallet($subscription, (int) $request->user()->id);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['subscription' => $exception->getMessage()]);
        }
        $audit->record('subscription.paid_from_wallet', (int) $tenant->id, 'subscriptions', (string) $subscription,
            'Tenant owner paid subscription from tenant wallet', ['amount_minor' => $result['amount_minor'], 'already_paid' => $result['already_paid']]);
        return back()->with('status', $result['already_paid'] ? 'Subscription was already paid and active.' : 'Subscription paid from tenant wallet and activated.');
    }
}
