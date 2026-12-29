<?php

namespace App\Services\Transactions;

use Illuminate\Support\Collection;
use Throwable;

/** Decrypts owner-visible fulfilment data (token/PIN) for display only. */
final class FulfilmentPresenter
{
    public function present(Collection $transactions): Collection
    {
        foreach ($transactions as $transaction) {
            $transaction->fulfilment = null;
            if (empty($transaction->fulfilment_data) || ($transaction->status ?? null) !== 'successful') continue;
            try {
                $decoded = decrypt($transaction->fulfilment_data);
                $value = is_string($decoded) ? json_decode($decoded, true) : $decoded;
                $transaction->fulfilment = is_array($value) ? $value : null;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        return $transactions;
    }
}
