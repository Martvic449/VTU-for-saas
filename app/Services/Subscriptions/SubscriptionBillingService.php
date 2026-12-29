<?php

namespace App\Services\Subscriptions;

use App\Services\Accounting\LedgerService;
use App\Services\Webhooks\WebhookEventDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Wallet-funded subscription activation and lifecycle transitions.
 *
 * A paid subscription is activated only by an atomic debit of the tenant
 * wallet liability against subscription revenue. The journal reference is
 * unique per subscription, so retries cannot double-charge. Browser
 * redirects and unverified gateway callbacks never activate a plan.
 */
final class SubscriptionBillingService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly WebhookEventDispatcher $webhooks,
    ) {}

    /** @return array{subscription_id:int,status:string,journal_id:?int,amount_minor:int,already_paid:bool} */
    public function payFromTenantWallet(int $subscriptionId, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($subscriptionId, $actorId): array {
            $subscription = DB::table('subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first();
            if (! $subscription) throw new RuntimeException('Subscription not found.');
            $tenant = DB::table('tenants')->where('id', $subscription->tenant_id)->lockForUpdate()->first();
            $plan = DB::table('plans')->where('id', $subscription->plan_id)->lockForUpdate()->first();
            if (! $tenant || $tenant->status !== 'active') throw new RuntimeException('Tenant is not active.');
            if (! $plan || $plan->status !== 'active') throw new RuntimeException('Subscription plan is not active.');
            if ($plan->currency !== 'NGN') throw new RuntimeException('Only NGN subscription plans are supported.');

            $reference = 'SUB-'.$subscription->id;
            $existingJournal = DB::table('ledger_journals')->where('reference', $reference)->first();
            if ($existingJournal && in_array($subscription->status, ['active', 'trial', 'grace'], true)) {
                return ['subscription_id' => (int) $subscription->id, 'status' => $subscription->status,
                    'journal_id' => (int) $existingJournal->id, 'amount_minor' => (int) $plan->price_minor, 'already_paid' => true];
            }
            if ($subscription->status !== 'pending_payment') {
                throw new RuntimeException('Only a pending-payment subscription can be paid.');
            }

            $amount = (int) $plan->price_minor;
            $journalId = $existingJournal?->id ? (int) $existingJournal->id : null;
            if ($amount > 0 && ! $journalId) {
                $wallet = DB::table('wallets')->where('owner_type', 'tenant')->where('owner_id', $tenant->id)
                    ->where('tenant_id', $tenant->id)->where('currency', 'NGN')->where('status', 'active')
                    ->lockForUpdate()->first();
                if (! $wallet) throw new RuntimeException('Tenant wallet is not available.');
                $mapping = DB::table('wallet_ledger_accounts')->where('wallet_id', $wallet->id)->first();
                $revenue = DB::table('ledger_accounts')->where('code', 'SUBSCRIPTION_REVENUE_NGN')->first();
                if (! $mapping || ! $revenue) throw new RuntimeException('Subscription ledger accounts are not configured.');
                $walletAccount = DB::table('ledger_accounts')->where('id', $mapping->ledger_account_id)->lockForUpdate()->first();
                if (! $walletAccount || $walletAccount->currency !== 'NGN') throw new RuntimeException('Tenant wallet ledger account is invalid.');
                $credits = (int) DB::table('ledger_entries')->where('ledger_account_id', $walletAccount->id)->where('side', 'credit')->sum('amount_minor');
                $debits = (int) DB::table('ledger_entries')->where('ledger_account_id', $walletAccount->id)->where('side', 'debit')->sum('amount_minor');
                $balance = $walletAccount->normal_side === 'credit' ? $credits - $debits : $debits - $credits;
                if ($balance < $amount) throw new RuntimeException('Insufficient tenant wallet balance for this subscription.');
                $journalId = $this->ledger->post('subscription.payment', 'NGN', [
                    ['account_id' => (int) $walletAccount->id, 'side' => 'debit', 'amount_minor' => $amount, 'memo' => 'Subscription '.$plan->code],
                    ['account_id' => (int) $revenue->id, 'side' => 'credit', 'amount_minor' => $amount, 'memo' => 'Subscription '.$plan->code],
                ], $reference, $actorId, 'Tenant subscription payment for plan '.$plan->code);
            }

            $startsAt = $subscription->starts_at ? \Illuminate\Support\Carbon::parse($subscription->starts_at) : now();
            if ($startsAt->isPast()) $startsAt = now();
            $endsAt = $subscription->ends_at ? \Illuminate\Support\Carbon::parse($subscription->ends_at) : null;
            if (! $endsAt || $endsAt->lte($startsAt)) {
                $endsAt = $plan->billing_interval === 'year' ? $startsAt->copy()->addYear() : $startsAt->copy()->addMonth();
            }
            if ($startsAt->lte(now())) {
                DB::table('subscriptions')->where('tenant_id', $tenant->id)->where('id', '!=', $subscription->id)
                    ->whereIn('status', ['active', 'trial', 'grace'])
                    ->update(['status' => 'superseded', 'ends_at' => now(), 'grace_ends_at' => null, 'updated_at' => now()]);
            }
            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'status' => 'active', 'starts_at' => $startsAt, 'ends_at' => $endsAt,
                'grace_ends_at' => null, 'updated_at' => now(),
            ]);
            $this->recordStatusChange((int) $tenant->id, (int) $subscription->id, 'pending_payment', 'active');
            return ['subscription_id' => (int) $subscription->id, 'status' => 'active',
                'journal_id' => $journalId, 'amount_minor' => $amount, 'already_paid' => false];
        }, 3);
    }

    /** @return array<string,int> transition counts */
    public function runLifecycle(): array
    {
        $counts = ['grace' => 0, 'expired' => 0, 'pending_expired' => 0, 'superseded' => 0];
        $graceDays = max(0, (int) config('finance.subscription_grace_days', 7));
        $pendingDays = max(1, (int) config('finance.subscription_pending_payment_expiry_days', 14));

        // A future-dated paid/free plan supersedes older entitlements only
        // once its start time arrives, avoiding an entitlement gap.
        $starting = DB::table('subscriptions')->where('status', 'active')->whereNotNull('starts_at')
            ->where('starts_at', '<=', now())->orderBy('starts_at')->orderBy('id')->pluck('id');
        foreach ($starting as $id) {
            $counts['superseded'] += DB::transaction(function () use ($id): int {
                $current = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
                if (! $current || $current->status !== 'active' || ! $current->starts_at || $current->starts_at > now()->toDateTimeString()) return 0;
                return DB::table('subscriptions')->where('tenant_id', $current->tenant_id)->where('id', '<', $current->id)
                    ->whereIn('status', ['active', 'trial', 'grace'])
                    ->update(['status' => 'superseded', 'ends_at' => now(), 'grace_ends_at' => null, 'updated_at' => now()]);
            }, 3);
        }

        $ending = DB::table('subscriptions')->whereIn('status', ['active', 'trial'])->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())->orderBy('ends_at')->pluck('id');
        foreach ($ending as $id) {
            $transition = DB::transaction(function () use ($id, $graceDays): ?string {
                $sub = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
                if (! $sub || ! in_array($sub->status, ['active', 'trial'], true) || ! $sub->ends_at || $sub->ends_at > now()->toDateTimeString()) return null;
                $graceEnds = \Illuminate\Support\Carbon::parse($sub->ends_at)->addDays($graceDays);
                if ($graceDays === 0 || $graceEnds->lte(now())) {
                    DB::table('subscriptions')->where('id', $id)->update(['status' => 'expired', 'grace_ends_at' => $graceEnds, 'updated_at' => now()]);
                    $this->recordStatusChange((int) $sub->tenant_id, (int) $id, $sub->status, 'expired');
                    return 'expired';
                }
                DB::table('subscriptions')->where('id', $id)->update(['status' => 'grace', 'grace_ends_at' => $graceEnds, 'updated_at' => now()]);
                $this->recordStatusChange((int) $sub->tenant_id, (int) $id, $sub->status, 'grace');
                return 'grace';
            }, 3);
            if ($transition) $counts[$transition]++;
        }

        $graceExpired = DB::table('subscriptions')->where('status', 'grace')->whereNotNull('grace_ends_at')
            ->where('grace_ends_at', '<=', now())->pluck('id');
        foreach ($graceExpired as $id) {
            $done = DB::transaction(function () use ($id): bool {
                $sub = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
                if (! $sub || $sub->status !== 'grace' || ! $sub->grace_ends_at || $sub->grace_ends_at > now()->toDateTimeString()) return false;
                DB::table('subscriptions')->where('id', $id)->update(['status' => 'expired', 'updated_at' => now()]);
                $this->recordStatusChange((int) $sub->tenant_id, (int) $id, 'grace', 'expired');
                return true;
            }, 3);
            if ($done) $counts['expired']++;
        }

        $pending = DB::table('subscriptions')->where('status', 'pending_payment')
            ->where('created_at', '<=', now()->subDays($pendingDays))->pluck('id');
        foreach ($pending as $id) {
            $done = DB::transaction(function () use ($id, $pendingDays): bool {
                $sub = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
                if (! $sub || $sub->status !== 'pending_payment' || $sub->created_at > now()->subDays($pendingDays)->toDateTimeString()) return false;
                DB::table('subscriptions')->where('id', $id)->update(['status' => 'expired', 'updated_at' => now()]);
                $this->recordStatusChange((int) $sub->tenant_id, (int) $id, 'pending_payment', 'expired');
                return true;
            }, 3);
            if ($done) $counts['pending_expired']++;
        }
        return $counts;
    }

    private function recordStatusChange(int $tenantId, int $subscriptionId, string $from, string $to): void
    {
        $payload = ['subscription_id' => $subscriptionId, 'tenant_id' => $tenantId, 'from_status' => $from, 'status' => $to];
        DB::table('outbox_events')->insert([
            'event_uuid' => (string) Str::uuid(), 'event_type' => 'subscription.status_changed',
            'aggregate_type' => 'subscription', 'aggregate_id' => (string) $subscriptionId,
            'payload' => json_encode($payload), 'status' => 'pending', 'attempts' => 0,
            'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->webhooks->dispatch('subscription.status_changed', $payload, $tenantId);
    }
}
