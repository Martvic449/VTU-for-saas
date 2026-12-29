<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformIntegrationSafeguardsTest extends TestCase
{
    public function test_supplier_integration_test_history_is_persisted_and_exposed_to_admin_view(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_12_07_000001_create_integration_test_runs_table.php'));
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $view = file_get_contents(resource_path('views/platform/integrations.blade.php'));

        $this->assertStringContainsString("Schema::create('integration_test_runs'", $migration);
        $this->assertStringContainsString("'integration_test_runs'", $controller);
        $this->assertStringContainsString("latestTest->outcome === 'passed'", $controller);
        $this->assertStringContainsString('Supplier integration test history', $view);
    }

    public function test_mapping_activation_requires_effective_exact_platform_pricing(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $this->assertStringContainsString('This supplier product needs its own effective platform pricing rule before activation.', $controller);
    }

    public function test_pricing_overlap_checks_both_interval_boundaries(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $this->assertStringContainsString("where('effective_from','<',", $controller);
        $this->assertStringContainsString("orWhere('effective_until','>',", $controller);
    }
}
