<?php

namespace App\Console\Commands;

use App\Services\Payments\DepositPostingService;
use App\Services\Payments\PaymentGatewayRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Close deposits that have been initiated/pending for over 72 hours.
 * Each one gets a final server-side gateway verification first: a verified
 * success is credited, a verified failure is closed, and anything else
 * (still pending / gateway unreachable / mismatch) is flagged for finance
 * review instead of being silently failed — the customer may have paid.
 */
final class ExpireStaleDeposits extends Command
{
    protected $signature = 'payments:expire-stale {--limit=100} {--hours=72}';
    protected $description = 'Final-verify and close wallet deposits stuck in initiated/pending beyond the expiry window.';

    public function handle(PaymentGatewayRegistry $gateways, DepositPostingService $posting): int
    {
        $enabled = $gateways->enabled();
        if ($enabled === []) return self::SUCCESS;
        $limit = max(1, min(500, (int) $this->option('limit')));
        $hours = max(1, (int) $this->option('hours'));
        $deposits = DB::table('deposits')->whereIn('status', ['initiated', 'pending'])
            ->whereIn('gateway', $enabled)
            ->where('created_at', '<=', now()->subHours($hours))
            ->orderBy('created_at')->limit($limit)->get();
        $closed = 0;
        foreach ($deposits as $deposit) {
            try {
                $verified = $gateways->for($deposit->gateway)->verify($deposit->reference);
                $eventId = 'expire-'.hash('sha256', $deposit->gateway.'|'.$deposit->reference.'|'.json_encode($verified));
                if (($verified['status'] ?? '') === 'successful'
                    && (int) ($verified['amount_minor'] ?? -1) === (int) $deposit->amount_minor
                    && strtoupper((string) ($verified['currency'] ?? '')) === $deposit->currency
                    && (string) ($verified['reference'] ?? '') === $deposit->reference) {
                    $posting->recordVerifiedSuccess($deposit->gateway, $eventId, $deposit->reference, $verified, false);
                    $closed++;
                } elseif (($verified['status'] ?? '') === 'failed'
                    && strtoupper((string) ($verified['currency'] ?? '')) === $deposit->currency
                    && (string) ($verified['reference'] ?? '') === $deposit->reference) {
                    $posting->recordVerifiedFailure($deposit->gateway, $eventId, $deposit->reference, $verified, false);
                    $closed++;
                } else {
                    $posting->flagUnderReview($deposit->gateway, $deposit->reference,
                        'Deposit exceeded the '.$hours.'-hour expiry window without a definitive gateway outcome.');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $this->info('Processed '.$deposits->count().' stale deposit(s); closed '.$closed.'.');
        return self::SUCCESS;
    }
}
