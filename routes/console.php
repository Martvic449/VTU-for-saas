<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('platform:status', function () {
    $checks = [];
    try {
        DB::select('select 1');
        $checks['database'] = 'ok';
    } catch (Throwable) {
        $checks['database'] = 'failed';
    }
    if ($checks['database'] === 'ok') {
        $checks['pending_transactions'] = DB::table('transactions')->whereIn('status', ['reserved', 'submitted', 'pending'])->count();
        $checks['oldest_pending_transaction_at'] = DB::table('transactions')->whereIn('status', ['reserved', 'submitted', 'pending'])->min('created_at');
        $checks['outbox_backlog'] = DB::table('outbox_events')->whereIn('status', ['pending', 'processing'])->count();
        $checks['failed_jobs'] = \Illuminate\Support\Facades\Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 'table_missing';
        $checks['open_risk_events'] = DB::table('risk_events')->where('status', 'open')->count();
    }
    $checks['provider_environment'] = config('providers.environment', 'sandbox');
    $checks['payment_gateways_enabled'] = config('payment_gateways.enabled', []);
    foreach ($checks as $key => $value) {
        $this->line($key.': '.(is_array($value) ? implode(',', $value) : (string) ($value ?? 'none')));
    }
    $this->info('Status only: this does not indicate production readiness or live supplier/payment approval.');
    return $checks['database'] === 'ok' ? self::SUCCESS : self::FAILURE;
})->purpose('Display database, queue backlog and pending-work status without secrets');

Schedule::command('vtu:dispatch-reserved --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('vtu:requery-pending --limit=100')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('payments:requery-pending --limit=100')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('payments:expire-stale --limit=100')->hourly()->withoutOverlapping();
Schedule::command('webhooks:retry-due --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('outbox:process --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('subscriptions:lifecycle')->hourly()->withoutOverlapping();
Schedule::command('ledger:reconcile')->dailyAt('02:15')->withoutOverlapping();
