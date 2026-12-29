<?php

namespace App\Services\Reconciliation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Internal ledger reconciliation. This proves internal consistency only;
 * gateway settlement, supplier float and bank-statement reconciliation still
 * require partner files/APIs and accountant sign-off.
 */
final class LedgerReconciliationService
{
    public function run(): array
    {
        // Recover a crashed/stuck run so finance is not blocked forever.
        DB::table('reconciliation_runs')->where('scope', 'ledger')->where('status', 'running')
            ->where('started_at', '<=', now()->subHour())
            ->update(['status' => 'failed', 'exception_summary' => 'Run exceeded one hour and was marked failed for investigation.',
                'finished_at' => now(), 'updated_at' => now()]);

        $runId = DB::table('reconciliation_runs')->insertGetId([
            'scope' => 'ledger', 'status' => 'running', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $imbalanced = DB::table('ledger_journals')->join('ledger_entries', 'ledger_entries.ledger_journal_id', '=', 'ledger_journals.id')
                ->where('ledger_journals.status', 'posted')->groupBy('ledger_journals.id')
                ->havingRaw("SUM(CASE WHEN ledger_entries.side = 'debit' THEN ledger_entries.amount_minor ELSE 0 END) <> SUM(CASE WHEN ledger_entries.side = 'credit' THEN ledger_entries.amount_minor ELSE 0 END)")
                ->pluck('ledger_journals.id')->map(fn ($id) => (int) $id)->all();
            $zeroEntry = DB::table('ledger_journals')->leftJoin('ledger_entries', 'ledger_entries.ledger_journal_id', '=', 'ledger_journals.id')
                ->where('ledger_journals.status', 'posted')->whereNull('ledger_entries.id')
                ->pluck('ledger_journals.id')->map(fn ($id) => (int) $id)->all();
            $currencyMismatch = DB::table('ledger_entries')->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.ledger_journal_id')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.ledger_account_id')
                ->where(function ($q) {
                    $q->whereColumn('ledger_entries.currency', '!=', 'ledger_journals.currency')
                        ->orWhereColumn('ledger_entries.currency', '!=', 'ledger_accounts.currency');
                })->distinct()->pluck('ledger_journals.id')->map(fn ($id) => (int) $id)->all();
            $orphanEntries = DB::table('ledger_entries')->leftJoin('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.ledger_journal_id')
                ->whereNull('ledger_journals.id')->pluck('ledger_entries.id')->map(fn ($id) => (int) $id)->all();

            $negativeWallets = [];
            $walletRows = DB::table('wallets')->join('wallet_ledger_accounts', 'wallet_ledger_accounts.wallet_id', '=', 'wallets.id')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'wallet_ledger_accounts.ledger_account_id')
                ->select('wallets.id', 'ledger_accounts.id as account_id', 'ledger_accounts.normal_side')->get();
            foreach ($walletRows as $wallet) {
                $debits = (int) DB::table('ledger_entries')->where('ledger_account_id', $wallet->account_id)->where('side', 'debit')->sum('amount_minor');
                $credits = (int) DB::table('ledger_entries')->where('ledger_account_id', $wallet->account_id)->where('side', 'credit')->sum('amount_minor');
                $balance = $wallet->normal_side === 'credit' ? $credits - $debits : $debits - $credits;
                if ($balance < 0) $negativeWallets[] = ['wallet_id' => (int) $wallet->id, 'balance_minor' => $balance];
            }

            $successfulWithoutJournal = DB::table('deposits')->where('status', 'successful')->whereNull('ledger_journal_id')
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $journalWithoutSuccess = DB::table('deposits')->whereNotNull('ledger_journal_id')->where('status', '!=', 'successful')
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $depositAmountMismatch = [];
            $creditedDeposits = DB::table('deposits')->join('wallet_ledger_accounts', 'wallet_ledger_accounts.wallet_id', '=', 'deposits.wallet_id')
                ->where('deposits.status', 'successful')->whereNotNull('deposits.ledger_journal_id')
                ->select('deposits.id', 'deposits.amount_minor', 'deposits.ledger_journal_id', 'wallet_ledger_accounts.ledger_account_id')->get();
            foreach ($creditedDeposits as $deposit) {
                $credited = (int) DB::table('ledger_entries')->where('ledger_journal_id', $deposit->ledger_journal_id)
                    ->where('ledger_account_id', $deposit->ledger_account_id)->where('side', 'credit')->sum('amount_minor');
                if ($credited !== (int) $deposit->amount_minor) $depositAmountMismatch[] = (int) $deposit->id;
            }

            $staleHours = max(1, (int) config('finance.reconciliation_stale_transaction_hours', 24));
            $staleTransactions = DB::table('transactions')->whereIn('status', ['reserved', 'submitted', 'pending'])
                ->where('created_at', '<=', now()->subHours($staleHours))->orderBy('created_at')->limit(100)
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $openReservationMinor = (int) DB::table('transactions')->whereIn('status', ['reserved', 'submitted', 'pending'])->sum('sell_minor');
            $suspenseBalance = $this->accountBalance('PLATFORM_SUSPENSE_NGN');
            $suspenseMismatchMinor = $suspenseBalance === null ? null : $suspenseBalance - $openReservationMinor;
            $clearingBalance = $this->accountBalance('PAYMENT_CLEARING_NGN');

            $exceptions = [
                'imbalanced_journal_ids' => array_slice($imbalanced, 0, 100),
                'zero_entry_journal_ids' => array_slice($zeroEntry, 0, 100),
                'currency_mismatch_journal_ids' => array_slice($currencyMismatch, 0, 100),
                'orphan_entry_ids' => array_slice($orphanEntries, 0, 100),
                'negative_wallets' => array_slice($negativeWallets, 0, 100),
                'successful_deposits_without_journal_ids' => array_slice($successfulWithoutJournal, 0, 100),
                'deposit_journal_without_success_ids' => array_slice($journalWithoutSuccess, 0, 100),
                'deposit_amount_mismatch_ids' => array_slice($depositAmountMismatch, 0, 100),
                'stale_open_transaction_ids' => $staleTransactions,
                'open_reservation_minor' => $openReservationMinor,
                'suspense_balance_minor' => $suspenseBalance,
                'suspense_mismatch_minor' => $suspenseMismatchMinor,
                'payment_clearing_balance_minor' => $clearingBalance,
            ];
            $hasExceptions = $imbalanced !== [] || $zeroEntry !== [] || $currencyMismatch !== [] || $orphanEntries !== []
                || $negativeWallets !== [] || $successfulWithoutJournal !== [] || $journalWithoutSuccess !== []
                || $depositAmountMismatch !== [] || $staleTransactions !== []
                || $suspenseBalance === null || $suspenseMismatchMinor !== 0
                || ($clearingBalance !== null && $clearingBalance < 0);
            $result = [
                'journals_checked' => DB::table('ledger_journals')->where('status', 'posted')->count(),
                'imbalanced_journal_ids' => $imbalanced,
                'exceptions' => $exceptions,
                'has_exceptions' => $hasExceptions,
            ];
            DB::table('reconciliation_runs')->where('id', $runId)->update([
                'status' => $hasExceptions ? 'exceptions' : 'completed', 'summary' => json_encode($result),
                'exception_summary' => $hasExceptions ? 'Reconciliation exceptions require finance investigation. See summary JSON for IDs and balances.' : null,
                'finished_at' => now(), 'updated_at' => now(),
            ]);
            if ($hasExceptions) {
                DB::table('outbox_events')->insert([
                    'event_uuid' => (string) Str::uuid(), 'event_type' => 'reconciliation.exceptions',
                    'aggregate_type' => 'reconciliation_run', 'aggregate_id' => (string) $runId,
                    'payload' => json_encode(['run_id' => $runId, 'exceptions' => $exceptions]),
                    'status' => 'pending', 'attempts' => 0, 'available_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return ['run_id' => $runId] + $result;
        } catch (Throwable $exception) {
            DB::table('reconciliation_runs')->where('id', $runId)->update([
                'status' => 'failed', 'exception_summary' => substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(), 'updated_at' => now(),
            ]);
            throw $exception;
        }
    }

    private function accountBalance(string $code): ?int
    {
        $account = DB::table('ledger_accounts')->where('code', $code)->first();
        if (! $account) return null;
        $debits = (int) DB::table('ledger_entries')->where('ledger_account_id', $account->id)->where('side', 'debit')->sum('amount_minor');
        $credits = (int) DB::table('ledger_entries')->where('ledger_account_id', $account->id)->where('side', 'credit')->sum('amount_minor');
        return $account->normal_side === 'credit' ? $credits - $debits : $debits - $credits;
    }
}
