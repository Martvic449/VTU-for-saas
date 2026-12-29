<?php

namespace App\Services\Transactions;

use RuntimeException;

/**
 * Deprecated direct-status mutator.
 *
 * Transaction status changes have ledger side effects (reservation,
 * settlement, reversal, tenant markup and webhooks) and must go through
 * VtuTransactionService. This class is retained only so old references fail
 * safely instead of bypassing those invariants.
 */
final class TransactionStateMachine
{
    public function transition(int $transactionId, string $next, array $attributes = []): void
    {
        throw new RuntimeException('Direct transaction status transitions are disabled. Use VtuTransactionService so ledger settlement/refund invariants are preserved.');
    }

    public function canRetryProviderRequest(string $status): bool
    {
        // A submitted/pending outcome is ambiguous. It must be requeried, not blindly retried.
        return in_array($status, ['created', 'validated', 'reserved'], true);
    }
}
