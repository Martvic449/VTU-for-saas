<?php

namespace Tests\Feature;

use App\Http\Controllers\PlatformIntegrationsWebController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlatformSupplierCatalogueRouteTest extends TestCase
{

    public function test_pricing_page_query_selects_supplier_product_code_for_display(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));

        $this->assertStringContainsString(
            "'ps.provider_product_code as provider_product_code'",
            $controller
        );
    }

    public function test_supplier_catalogue_mapping_path_resolves_to_mapping_handler(): void
    {
        $matched = Route::getRoutes()->match(
            Request::create('/platform/integrations/providers/1/catalogue/map', 'POST')
        );

        $this->assertSame(
            PlatformIntegrationsWebController::class.'@mapSupplierCatalogueItem',
            $matched->getActionName()
        );
    }

    public function test_bulk_supplier_catalogue_mapping_route_resolves_to_bulk_handler(): void
    {
        $matched = Route::getRoutes()->match(
            Request::create('/platform/integrations/providers/1/catalogue/bulk-map', 'POST')
        );

        $this->assertSame(
            PlatformIntegrationsWebController::class.'@bulkMapSupplierCatalogueItems',
            $matched->getActionName()
        );
    }

    public function test_bulk_mapping_and_activation_use_atomic_transactions_and_existing_guards(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/PlatformIntegrationsWebController.php'));
        $this->assertStringContainsString('public function bulkMapSupplierCatalogueItems', $controller);
        $this->assertStringContainsString('public function bulkActivateMappings', $controller);
        $this->assertStringContainsString('$this->mapSupplierCatalogueItem($request, $provider, $audit);', $controller);
        $this->assertStringContainsString('$this->updateStatus($request, \'mapping\', (int) $id, $audit, false);', $controller);
        $this->assertStringContainsString('DB::transaction(function () use ($request, $provider, $data, $audit)', $controller);
        $this->assertStringContainsString('DB::transaction(function () use ($request, $data, $audit)', $controller);
    }

    public function test_bulk_mapping_activation_route_resolves_to_bulk_handler(): void
    {
        $matched = Route::getRoutes()->match(
            Request::create('/platform/integrations/mappings/bulk-activate', 'POST')
        );

        $this->assertSame(
            PlatformIntegrationsWebController::class.'@bulkActivateMappings',
            $matched->getActionName()
        );
    }

    public function test_supplier_catalogue_resource_path_still_resolves_to_catalogue_handler(): void
    {
        $matched = Route::getRoutes()->match(
            Request::create('/platform/integrations/providers/1/catalogue/services', 'POST')
        );

        $this->assertSame(
            PlatformIntegrationsWebController::class.'@inspectSupplierCatalogue',
            $matched->getActionName()
        );
    }
}
