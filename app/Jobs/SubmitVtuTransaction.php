<?php

namespace App\Jobs;

use App\Models\Provider;
use App\Services\Providers\ProviderAdapterRegistry;
use App\Services\Providers\ProviderDispatchException;
use App\Services\Transactions\VtuTransactionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Sequential multi-provider routing. Failover is allowed only after a definitive supplier failure. */
final class SubmitVtuTransaction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $tries = 1;
    public int $timeout = 90;

    public function __construct(public readonly int $transactionId) {}

    public function handle(ProviderAdapterRegistry $adapters, VtuTransactionService $transactions): void
    {
        $startedAt = microtime(true);
        $tx = DB::table('transactions')->where('id', $this->transactionId)->first();
        if (! $tx || $tx->status !== 'reserved') return;
        $service = DB::table('service_catalogue')->where('id', $tx->service_catalogue_id)->first();
        if (! $service) return;
        $candidates = DB::table('provider_services')->join('providers', 'providers.id', '=', 'provider_services.provider_id')
            ->where('provider_services.service_catalogue_id', $tx->service_catalogue_id)
            ->where('provider_services.status', 'active')->where('providers.status', 'active')
            ->where('providers.environment', config('providers.environment', 'sandbox'))
            ->orderBy('provider_services.priority')->orderBy('provider_services.id')
            ->select(['provider_services.*', 'providers.code as provider_code'])->get();
        $candidates = $candidates->sortBy(fn ($row) => (int) $row->id === (int) $tx->provider_service_id ? 0 : 1)->values();
        $usedProviderIds = DB::table('transaction_attempts')->where('transaction_id', $tx->id)->pluck('provider_id')->map(fn ($id) => (int) $id)->all();
        $input = json_decode($tx->input_snapshot, true) ?: [];
        $snapshot = json_decode($tx->price_snapshot, true) ?: [];
        $lastFailure = 'All configured upstream suppliers confirmed failure.';
        $attemptedAny = false;

        foreach ($candidates as $candidate) {
            if (in_array((int) $candidate->provider_id, $usedProviderIds, true)) continue;
            // Never start a new supplier purchase without enough job budget
            // to finish it; a worker killed mid-purchase strands the outcome.
            if ($attemptedAny && microtime(true) - $startedAt > 55) {
                $this->flagDispatchBlocked($tx, 'Job time budget reached before fallback dispatch; scheduler will resume.');
                return;
            }
            $provider = Provider::query()->where('id', $candidate->provider_id)->where('status', 'active')->where('environment', config('providers.environment', 'sandbox'))->first();
            if (! $provider) continue;
            // The snapshotted provider executes with the snapshotted mapping
            // and product code, exactly as priced at reservation time. Only
            // fallback candidates use their live mapping (snapshotted by
            // prepareFallbackProvider before dispatch).
            $isSnapshotProvider = (int) $candidate->id === (int) $tx->provider_service_id;
            $mapping = $isSnapshotProvider && isset($snapshot['provider_mapping']) && is_array($snapshot['provider_mapping'])
                ? $snapshot['provider_mapping']
                : (is_array($candidate->mapping) ? $candidate->mapping : (json_decode($candidate->mapping ?: '{}', true) ?: []));
            $productCode = $isSnapshotProvider ? (string) $tx->provider_product_code : (string) $candidate->provider_product_code;
            if (! $isSnapshotProvider) {
                try { $transactions->prepareFallbackProvider($this->transactionId, (int) $candidate->provider_id, (int) $candidate->id, $productCode, $mapping); }
                catch (Throwable $exception) { report($exception); continue; }
                $tx = DB::table('transactions')->where('id', $this->transactionId)->first();
                $snapshot = json_decode($tx->price_snapshot, true) ?: [];
            }
            $payload = $input;
            if (isset($mapping['field_map']) && is_array($mapping['field_map'])) {
                $payload = [];
                foreach ($mapping['field_map'] as $target => $source) {
                    if (is_string($source) && array_key_exists($source, $input)) $payload[$target] = $input[$source];
                    elseif (! is_string($source)) $payload[$target] = $source;
                }
            }

            if (isset($payload['amount'])) {
                $amount = $payload['amount'];
                $sell = (int) $tx->sell_minor;
                $platformSell = (int) ($snapshot['platform_sell_minor'] ?? $sell);
                $validAmount = is_numeric($amount) && (abs((float) $amount - $sell) < 0.5
                    || abs((float) $amount - $platformSell) < 0.5
                    || abs(((float) $amount * 100) - $sell) < 0.5
                    || abs(((float) $amount * 100) - $platformSell) < 0.5);
                if (! $validAmount) {
                    $this->flagDispatchBlocked($tx, 'Mapped purchase amount does not match the reserved sell price; operator mapping correction required.');
                    return;
                }
            }
            if (isset($payload['quantity']) && (! is_numeric($payload['quantity']) || (int) $payload['quantity'] !== 1)) {
                $this->flagDispatchBlocked($tx, 'Mapped purchase quantity is not one; operator mapping correction required.');
                return;
            }

            // Atomic claim. If this throws, another worker owns the
            // transaction or the snapshotted provider was deactivated: the
            // purchase was NOT sent, so never mark pending or fail over.
            try {
                $transactions->markSubmitted($this->transactionId, (int) $provider->id);
            } catch (Throwable $exception) {
                report($exception);
                $current = DB::table('transactions')->where('id', $this->transactionId)->first();
                if ($current && $current->status === 'reserved') {
                    $this->flagDispatchBlocked($current, 'Snapshotted provider or mapping is no longer active: '.$exception->getMessage());
                }
                return;
            }
            $attemptedAny = true;

            try {
                $result = $adapters->for($provider)->purchase((string) $service->service_code,
                    ['product_code' => $productCode, '_provider_mapping' => $mapping, '_sell_minor' => (int) $tx->sell_minor, '_platform_sell_minor' => (int) ($snapshot['platform_sell_minor'] ?? $tx->sell_minor)] + $payload, (string) $tx->reference);
            } catch (ProviderDispatchException $exception) {
                // Adapter rejected the request before any network send
                // (mapping/credential configuration). Definitively not
                // submitted: record the attempt as failed so fallback or
                // operator correction can proceed, never pending.
                report($exception);
                $transactions->markAttemptConfirmedFailure($this->transactionId, 'Provider configuration error (not submitted): '.$exception->getMessage());
                $usedProviderIds[] = (int) $provider->id;
                $lastFailure = 'Provider configuration error: '.$exception->getMessage();
                continue;
            } catch (Throwable $exception) {
                // Unknown outcome after submission began: pending + requery.
                $transactions->markPending($this->transactionId);
                report($exception);
                return;
            }

            $attemptId = DB::table('transaction_attempts')->where('transaction_id', $this->transactionId)->orderByDesc('attempt_number')->value('id');
            if ($attemptId) {
                DB::table('transaction_attempts')->where('id', $attemptId)->update([
                    'provider_reference' => ($result['provider_reference'] ?? null) ?: null,
                    'response_redacted' => json_encode(['outcome' => $result['outcome'] ?? 'pending', 'message' => $result['message'] ?? null,
                        'provider_status' => $result['data']['provider_status'] ?? null]), 'updated_at' => now()]);
            }

            if (($result['outcome'] ?? 'pending') === 'successful') {
                $actualCost = $result['data']['actual_cost_minor'] ?? null;
                if ($actualCost !== null && (! is_numeric($actualCost) || (int) $actualCost < 0 || (int) $actualCost > (int) $tx->sell_minor)) {
                    // Vended, but reported cost is impossible: do not settle
                    // at a wrong margin and do not loop silently.
                    $transactions->markPending($this->transactionId, ($result['provider_reference'] ?? null) ?: null);
                    $this->flagDispatchBlocked($tx, 'Supplier reported success with out-of-range cost; finance review required.');
                    return;
                }
                $fulfilment = array_filter([
                    'purchased_code' => $result['data']['purchased_code'] ?? null,
                    'provider_reference' => $result['provider_reference'] ?? null,
                ], fn ($value) => $value !== null && $value !== '');
                try {
                    $transactions->settleSuccessful($this->transactionId,
                        (int) ($actualCost ?? $snapshot['cost_minor'] ?? $tx->cost_minor),
                        $fulfilment !== [] ? $fulfilment : null);
                } catch (Throwable $exception) {
                    $transactions->markPending($this->transactionId, ($result['provider_reference'] ?? null) ?: null);
                    report($exception);
                }
                return;
            }
            if (($result['outcome'] ?? 'pending') === 'pending') {
                $transactions->markPending($this->transactionId, ($result['provider_reference'] ?? null) ?: null);
                return; // Pending/timeout is not a failure; do not fail over.
            }
            $lastFailure = ($result['message'] ?? null) ?: 'Supplier confirmed transaction failure.';
            $transactions->markAttemptConfirmedFailure($this->transactionId, $lastFailure);
            $usedProviderIds[] = (int) $provider->id;
        }

        $current = DB::table('transactions')->where('id', $this->transactionId)->first();
        if ($current && $current->status === 'reserved' && DB::table('transaction_attempts')->where('transaction_id', $this->transactionId)->where('status', 'failed')->exists()) {
            try {
                $transactions->settleFailed($this->transactionId, $lastFailure);
            } catch (Throwable $exception) {
                report($exception);
            }
        } elseif ($current && $current->status === 'reserved') {
            $this->flagDispatchBlocked($current, 'No active provider mapping could be dispatched');
        }
    }

    /** Record a dispatch-blocked event once per transaction and touch updated_at for dispatch fairness. */
    private function flagDispatchBlocked(object $tx, string $reason): void
    {
        DB::table('transactions')->where('id', $tx->id)->update(['updated_at' => now()]);
        $exists = DB::table('outbox_events')->where('event_type', 'transaction.dispatch_blocked')
            ->where('aggregate_type', 'transaction')->where('aggregate_id', (string) $tx->id)
            ->where('status', 'pending')->exists();
        if ($exists) return;
        DB::table('outbox_events')->insert(['event_uuid' => (string) Str::uuid(), 'event_type' => 'transaction.dispatch_blocked',
            'aggregate_type' => 'transaction', 'aggregate_id' => (string) $tx->id,
            'payload' => json_encode(['reference' => $tx->reference, 'reason' => $reason]),
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
