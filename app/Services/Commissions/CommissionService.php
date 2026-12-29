<?php

namespace App\Services\Commissions;

use App\Services\Accounting\LedgerService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Commission accrual for a successful transaction, backed by a balanced
 * journal (debit commission expense / credit beneficiary wallet liability).
 * Exactly-once via the unique COMU-{reference}-{beneficiary} journal
 * reference; re-running with a different calculation version cannot double-pay.
 */
final class CommissionService
{
    public function __construct(private readonly LedgerService $ledger) {}

    public function postForSuccessfulTransaction(int $transactionId, int $beneficiaryUserId, int $amountMinor, string $version): bool
    {
        return DB::transaction(function () use ($transactionId, $beneficiaryUserId, $amountMinor, $version): bool {
            $transaction = DB::table('transactions')->where('id', $transactionId)->lockForUpdate()->first();
            if (! $transaction || $transaction->status !== 'successful') throw new RuntimeException('Commissions can only be calculated for successful transactions.');
            $margin = (int) $transaction->sell_minor - (int) $transaction->cost_minor;
            if ($amountMinor <= 0 || $amountMinor > $margin) throw new RuntimeException('Commission amount must be positive and no greater than the transaction margin.');
            if (! DB::table('users')->where('id', $beneficiaryUserId)->where('status', 'active')->exists()) {
                throw new RuntimeException('Commission beneficiary is not an active user.');
            }
            $reference = 'COMU-'.$transaction->reference.'-'.$beneficiaryUserId;
            if (DB::table('ledger_journals')->where('reference', $reference)->exists()) return false;

            $wallet = DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $beneficiaryUserId)
                ->whereNull('tenant_id')->where('currency', $transaction->currency)->where('status', 'active')->first();
            if (! $wallet) throw new RuntimeException('Commission beneficiary wallet is unavailable.');
            $mapping = DB::table('wallet_ledger_accounts')->where('wallet_id', $wallet->id)->first();
            $expense = DB::table('ledger_accounts')->where('code', 'COMMISSION_EXPENSE_NGN')->first();
            if (! $mapping || ! $expense) throw new RuntimeException('Commission accounts are not configured.');

            $this->ledger->post('commission.accrual', $transaction->currency, [
                ['account_id' => (int) $expense->id, 'side' => 'debit', 'amount_minor' => $amountMinor],
                ['account_id' => (int) $mapping->ledger_account_id, 'side' => 'credit', 'amount_minor' => $amountMinor],
            ], $reference, null, 'Commission for transaction '.$transaction->reference);

            DB::table('commissions')->insertOrIgnore([
                'tenant_id' => $transaction->tenant_id, 'transaction_id' => $transactionId,
                'beneficiary_user_id' => $beneficiaryUserId, 'amount_minor' => $amountMinor,
                'currency' => $transaction->currency, 'status' => 'paid', 'calculation_version' => $version,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return true;
        }, 3);
    }
}
