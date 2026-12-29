<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production-readiness hardening (2026-12-27 review):
 * - MFA replay counter + recovery codes storage.
 * - Encrypted fulfilment payload (electricity token / exam PIN) on transactions.
 * - KYC evidence_metadata must be text: the model uses an encrypted:array
 *   cast, whose base64 output is not valid JSON and MySQL strict mode
 *   rejects it in a json column.
 * - deposits.gateway_reference unique per gateway, not globally.
 * - Defence-in-depth uniques: one reversal per journal, one deposit per
 *   credit journal.
 * - Indexes for the scheduler/reconciliation query patterns.
 * - Revoke pre-existing Sanctum tokens: they were issued with the wildcard
 *   '*' ability, which passes every ability check including mfa:verified.
 *   New tokens use explicit abilities. Users simply sign in again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('mfa_last_counter')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
        });

        Schema::table('transactions', function (Blueprint $table): void {
            // Encrypted at rest (model cast): bearer instrument such as an
            // electricity token or exam PIN returned by the supplier.
            $table->text('fulfilment_data')->nullable();
            $table->index(['status', 'created_at'], 'transactions_status_created_idx');
            $table->index(['status', 'updated_at'], 'transactions_status_updated_idx');
            $table->index(['provider_id', 'provider_reference'], 'transactions_provider_ref_idx');
        });

        Schema::table('kyc_records', function (Blueprint $table): void {
            $table->text('evidence_metadata')->nullable()->change();
        });

        Schema::table('deposits', function (Blueprint $table): void {
            $table->dropUnique(['gateway_reference']);
            $table->unique(['gateway', 'gateway_reference'], 'deposits_gateway_ref_unique');
            $table->unique('ledger_journal_id', 'deposits_journal_unique');
            $table->index(['status', 'created_at'], 'deposits_status_created_idx');
        });

        Schema::table('ledger_journals', function (Blueprint $table): void {
            $table->unique('reversal_of_id', 'ledger_journals_reversal_unique');
        });

        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->index(['ledger_account_id', 'side'], 'ledger_entries_account_side_idx');
        });

        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->index(['status', 'next_attempt_at'], 'webhook_deliveries_due_idx');
            $table->index(['status', 'updated_at'], 'webhook_deliveries_stale_idx');
        });

        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->index(['status', 'available_at'], 'outbox_events_due_idx');
        });

        // Wildcard-ability tokens must not survive the ability-model change.
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->delete();
        }
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex('outbox_events_due_idx');
        });
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->dropIndex('webhook_deliveries_due_idx');
            $table->dropIndex('webhook_deliveries_stale_idx');
        });
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropIndex('ledger_entries_account_side_idx');
        });
        // MySQL may use these unique indexes to support the foreign keys.
        // Add plain indexes first so the uniques can be dropped on rollback.
        Schema::table('ledger_journals', function (Blueprint $table): void {
            $table->index('reversal_of_id', 'ledger_journals_reversal_idx');
        });
        Schema::table('deposits', function (Blueprint $table): void {
            $table->index('ledger_journal_id', 'deposits_journal_idx');
        });
        Schema::table('transactions', function (Blueprint $table): void {
            $table->index('provider_id', 'transactions_provider_idx');
        });
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->index('ledger_account_id', 'ledger_entries_account_idx');
        });
        Schema::table('ledger_journals', function (Blueprint $table): void {
            $table->dropUnique('ledger_journals_reversal_unique');
        });
        Schema::table('deposits', function (Blueprint $table): void {
            $table->dropIndex('deposits_status_created_idx');
            $table->dropUnique('deposits_journal_unique');
            $table->dropUnique('deposits_gateway_ref_unique');
            $table->unique('gateway_reference');
        });
        Schema::table('kyc_records', function (Blueprint $table): void {
            $table->json('evidence_metadata')->nullable()->change();
        });
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex('transactions_status_created_idx');
            $table->dropIndex('transactions_status_updated_idx');
            $table->dropIndex('transactions_provider_ref_idx');
            $table->dropColumn('fulfilment_data');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['mfa_last_counter', 'mfa_recovery_codes']);
        });
    }
};
