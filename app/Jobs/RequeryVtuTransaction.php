<?php

namespace App\Jobs;

use App\Models\Provider;
use App\Services\Providers\ProviderAdapterRegistry;
use App\Services\Transactions\VtuTransactionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class RequeryVtuTransaction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $tries = 1;
    public int $timeout = 35;

    public function __construct(public readonly int $transactionId) {}

    public function handle(ProviderAdapterRegistry $adapters, VtuTransactionService $transactions): void
    {
        $tx = DB::table('transactions')->where('id', $this->transactionId)->first();
        if (! $tx || ! in_array($tx->status, ['submitted', 'pending'], true)) return;
        $attempt = DB::table('transaction_attempts')->where('transaction_id', $tx->id)->orderByDesc('attempt_number')->first();
        if (! $attempt) return;
        $provider = Provider::query()->find($attempt->provider_id);
        if (! $provider || $provider->environment !== config('providers.environment', 'sandbox')) return;
        // VTpass requery needs only our request_id and configured_http sends
        // client_reference, so those adapters can resolve an ambiguous
        // submission even without a supplier reference. SMEPlug cannot.
        if (! $attempt->provider_reference && ! in_array($provider->adapter, ['vtpass', 'configured_http'], true)) {
            $this->flagManualReview($tx, 'Pending transaction has no supplier reference and the adapter cannot requery by client reference.');
            return;
        }
        try { $result = $adapters->for($provider)->requery((string) ($attempt->provider_reference ?? ''), (string) $tx->reference); }
        catch (Throwable $exception) { report($exception); return; }
        try {
            if ($result['outcome'] === 'successful') {
                $snapshot = json_decode($tx->price_snapshot, true) ?: [];
                $actualCost = $result['data']['actual_cost_minor'] ?? null;
                if ($actualCost !== null && (! is_numeric($actualCost) || (int) $actualCost < 0 || (int) $actualCost > (int) $tx->sell_minor)) {
                    $this->flagManualReview($tx, 'Supplier reported success on requery with out-of-range cost; finance review required.');
                    return;
                }
                $fulfilment = array_filter([
                    'purchased_code' => $result['data']['purchased_code'] ?? null,
                    'provider_reference' => $result['provider_reference'] ?? $attempt->provider_reference,
                ], fn ($value) => $value !== null && $value !== '');
                $transactions->settleSuccessful((int) $tx->id,
                    (int) ($actualCost ?? $snapshot['cost_minor'] ?? $tx->cost_minor),
                    $fulfilment !== [] ? $fulfilment : null);
            } elseif ($result['outcome'] === 'failed') {
                $transactions->markAttemptConfirmedFailure((int) $tx->id, ($result['message'] ?? null) ?: 'Provider confirmed failure on requery.');
                SubmitVtuTransaction::dispatch((int) $tx->id)->afterCommit();
            } else {
                $transactions->markPending((int) $tx->id, ($result['provider_reference'] ?? null) ?: $attempt->provider_reference);
                // Escalate long-pending transactions once for manual review.
                if ($tx->created_at && now()->diffInHours($tx->created_at) >= 24) {
                    $this->flagManualReview($tx, 'Transaction pending for over 24 hours without a definitive supplier outcome.');
                }
            }
        } catch (Throwable $exception) {
            // A concurrent settle/requery may have won the race; that is safe.
            report($exception);
        }
    }

    private function flagManualReview(object $tx, string $reason): void
    {
        $exists = DB::table('outbox_events')->where('event_type', 'transaction.manual_review_required')
            ->where('aggregate_type', 'transaction')->where('aggregate_id', (string) $tx->id)
            ->where('status', 'pending')->exists();
        if ($exists) return;
        DB::table('outbox_events')->insert(['event_uuid' => (string) Str::uuid(), 'event_type' => 'transaction.manual_review_required',
            'aggregate_type' => 'transaction', 'aggregate_id' => (string) $tx->id,
            'payload' => json_encode(['reference' => $tx->reference, 'reason' => $reason]),
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
