<?php

namespace Tests\Feature;

use App\Http\Controllers\PlatformIntegrationsWebController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlatformSupplierCatalogueRouteTest extends TestCase
{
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
