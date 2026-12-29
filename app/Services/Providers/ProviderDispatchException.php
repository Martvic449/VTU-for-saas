<?php

namespace App\Services\Providers;

use RuntimeException;

/**
 * Thrown by a provider adapter BEFORE any network send (missing mapping,
 * credentials or invalid configuration). The purchase was definitively not
 * submitted, so the transaction must stay `reserved` for operator correction
 * — it must never be marked pending (ambiguous) or failed/refunded.
 */
final class ProviderDispatchException extends RuntimeException
{
}
