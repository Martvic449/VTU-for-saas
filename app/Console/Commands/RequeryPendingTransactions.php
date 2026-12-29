<?php
namespace App\Console\Commands;
use App\Jobs\RequeryVtuTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class RequeryPendingTransactions extends Command
{
    protected $signature = 'vtu:requery-pending {--limit=100}';
    protected $description = 'Queue safe status requery for pending VTU transactions; never resubmit an ambiguous purchase';
    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        // VTpass/configured_http can requery by client reference, so a missing
        // supplier reference must not strand those transactions. SMEPlug
        // without a reference is flagged by the requery job for manual review.
        $ids = DB::table('transactions')->join('providers', 'providers.id', '=', 'transactions.provider_id')
            ->whereIn('transactions.status', ['submitted', 'pending'])
            ->where('providers.environment', config('providers.environment', 'sandbox'))
            ->where('transactions.updated_at', '<=', now()->subMinutes(2))
            ->orderBy('transactions.updated_at')->limit($limit)
            ->pluck('transactions.id');
        foreach ($ids as $id) RequeryVtuTransaction::dispatch((int) $id);

        // Submitted rows older than five minutes with no supplier reference
        // become pending (ambiguous) and are surfaced once for manual review.
        $stale = DB::table('transactions')->where('status', 'submitted')->whereNull('provider_reference')
            ->where('updated_at', '<=', now()->subMinutes(5))->orderBy('updated_at')->limit(100)->get();
        $flagged = 0;
        foreach ($stale as $tx) {
            $didFlag = DB::transaction(function () use ($tx): bool {
                $locked = DB::table('transactions')->where('id', $tx->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'submitted' || $locked->provider_reference !== null) return false;
                DB::table('transactions')->where('id', $tx->id)->update(['status' => 'pending', 'updated_at' => now()]);
                $exists = DB::table('outbox_events')->where('event_type', 'transaction.manual_review_required')
                    ->where('aggregate_type', 'transaction')->where('aggregate_id', (string) $tx->id)
                    ->whereIn('status', ['pending', 'processing', 'processed'])->exists();
                if (! $exists) {
                    DB::table('outbox_events')->insert(['event_uuid' => (string) Str::uuid(), 'event_type' => 'transaction.manual_review_required',
                        'aggregate_type' => 'transaction', 'aggregate_id' => (string) $tx->id,
                        'payload' => json_encode(['reference' => $tx->reference, 'tenant_id' => $locked->tenant_id,
                            'reason' => 'Submission has no provider reference; outcome requires manual reconciliation']),
                        'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                }
                return true;
            }, 3);
            if ($didFlag) $flagged++;
        }
        $this->info('Queued '.$ids->count().' transaction requery job(s); flagged '.$flagged.' stale submission(s) for manual review.');
        return self::SUCCESS;
    }
}
