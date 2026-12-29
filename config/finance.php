<?php

return [
    // Maximum single manual wallet adjustment, in kobo (default ₦1,000,000).
    // Maker-checker approval is still required for every adjustment.
    'adjustment_cap_minor' => max(1, (int) env('WALLET_ADJUSTMENT_CAP_MINOR', 100000000)),
    // Hours a pending adjustment remains approvable.
    'adjustment_expiry_hours' => max(1, (int) env('WALLET_ADJUSTMENT_EXPIRY_HOURS', 72)),
    // Business-policy defaults: confirm with Martin before live launch.
    'subscription_grace_days' => max(0, (int) env('SUBSCRIPTION_GRACE_DAYS', 7)),
    'subscription_pending_payment_expiry_days' => max(1, (int) env('SUBSCRIPTION_PENDING_PAYMENT_EXPIRY_DAYS', 14)),
    'outbox_max_attempts' => max(1, (int) env('OUTBOX_MAX_ATTEMPTS', 5)),
    'reconciliation_stale_transaction_hours' => max(1, (int) env('RECONCILIATION_STALE_TRANSACTION_HOURS', 24)),
];
