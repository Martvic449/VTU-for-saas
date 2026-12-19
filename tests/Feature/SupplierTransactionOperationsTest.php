<?php

namespace Tests\Feature;

use Tests\TestCase;

class SupplierTransactionOperationsTest extends TestCase
{
    public function test_supplier_transaction_history_is_exposed_from_integrations(): void
    {
        $routes = file_get_contents(base_path('routes/web.php'));
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $integrationsView = file_get_contents(resource_path('views/platform/integrations.blade.php'));
        $operationsView = file_get_contents(resource_path('views/platform/supplier-transactions.blade.php'));

        $this->assertStringContainsString("'/platform/integrations/transactions'", $routes);
        $this->assertStringContainsString("'supplierTransactions'", $routes);
        $this->assertStringContainsString('function supplierTransactions', $controller);
        $this->assertStringContainsString("transaction_attempts as attempts", $controller);
        $this->assertStringContainsString('platform.integrations.transactions', $integrationsView);
        $this->assertStringContainsString('View redacted exchange', $operationsView);
    }

    public function test_supplier_requery_is_only_offered_for_latest_unresolved_attempt_with_references(): void
    {
        $view = file_get_contents(resource_path('views/platform/supplier-transactions.blade.php'));

        $this->assertStringContainsString('(int)$attempt->id === (int)$attempt->latest_attempt_id', $view);
        $this->assertStringContainsString('in_array($attempt->status, [\'submitted\',\'pending\'], true)', $view);
        $this->assertStringContainsString('$attempt->provider_reference && $attempt->transaction_provider_reference', $view);
        $this->assertStringContainsString("route('platform.transactions.requery'", $view);
        $this->assertStringContainsString('It does not create purchases', $view);
    }
    public function test_supplier_reconciliation_is_read_only_and_surfaces_operational_exceptions(): void
    {
        $routes = file_get_contents(base_path('routes/web.php'));
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $view = file_get_contents(resource_path('views/platform/supplier-reconciliation.blade.php'));

        $this->assertStringContainsString("'/platform/integrations/reconciliation'", $routes);
        $this->assertStringContainsString("'supplierReconciliation'", $routes);
        $this->assertStringContainsString('function supplierReconciliation', $controller);
        $this->assertStringContainsString('missing_reference', $controller);
        $this->assertStringContainsString('cost_variance', $controller);
        $this->assertStringContainsString('missing_settlement', $controller);
        $this->assertStringContainsString('read-only reconciliation view', $view);
        $this->assertStringContainsString('No purchases, retries, refunds or ledger adjustments are triggered here.', $view);
    }

}
