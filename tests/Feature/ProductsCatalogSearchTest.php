<?php

namespace Tests\Feature;

use App\Models\BagProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductsCatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_page_renders_smart_search_controls_and_product_search_attributes(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($admin);

        $activeProduct = BagProduct::create([
            'name'          => 'BOLSA VIVERO 10X22 C-7',
            'sku'           => 'B0410X22C7',
            'category'      => 'Vivero',
            'material_type' => 'Baja Densidad',
            'sale_unit'     => 'MILLAR',
            'width_inch'    => 10.0,
            'length_inch'   => 22.0,
            'gauge_caliber' => 7.0,
            'unit_weight_kg'=> 1.2,
            'cost'          => 2.50,
            'price'         => 5.00,
            'is_active'     => true,
        ]);

        $inactiveProduct = BagProduct::create([
            'name'           => 'BOBINA DE BAMBI (3.5CM X 1KG) C-18',
            'sku'            => 'B04BOBMB35MM',
            'category'       => 'Bobina',
            'sale_unit'      => 'KG',
            'unit_weight_kg' => 1.0,
            'cost'           => 1.40,
            'price'          => 4.57,
            'is_active'      => false,
        ]);

        $response = $this->get(route('products.index'));

        $response->assertStatus(200)
            ->assertSee('id="searchProductsCatalog"', false)
            ->assertSee('id="filterProductStatus"', false)
            ->assertSee('id="productsSearchCounter"', false)
            ->assertSee('id="visibleProductsCount"', false)
            ->assertSee('id="noProductsMatchRow"', false)
            ->assertSee('class="product-catalog-row"', false)
            ->assertSee('data-status="active"', false)
            ->assertSee('data-status="inactive"', false)
            ->assertSee('function matchSmartSearch', false)
            ->assertSee('BOLSA VIVERO 10X22 C-7')
            ->assertSee('B0410X22C7')
            ->assertSee('BOBINA DE BAMBI (3.5CM X 1KG) C-18')
            ->assertSee('B04BOBMB35MM')
            ->assertSee('10x22', false)
            ->assertSee('c-7 c7', false);

        $html = $response->getContent();
        $tbodyEndPos = strpos($html, '</tbody>');
        $firstEditModalPos = strpos($html, 'id="editProductModal' . $activeProduct->id . '"');
        $secondEditModalPos = strpos($html, 'id="editProductModal' . $inactiveProduct->id . '"');

        $this->assertNotFalse($tbodyEndPos);
        $this->assertNotFalse($firstEditModalPos);
        $this->assertNotFalse($secondEditModalPos);
        $this->assertGreaterThan($tbodyEndPos, $firstEditModalPos);
        $this->assertGreaterThan($tbodyEndPos, $secondEditModalPos);
    }

    public function test_catalog_page_prefills_query_and_status_from_url_parameters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        BagProduct::create([
            'name'      => 'BOLSA VIVERO 10X22 C-7',
            'sku'       => 'B0410X22C7',
            'cost'      => 2.00,
            'price'     => 4.00,
            'is_active' => true,
        ]);

        $responseFiltered = $this->get(route('products.index', [
            'q'      => '1022',
            'status' => 'active',
        ]));

        $responseFiltered->assertStatus(200)
            ->assertSee('value="1022"', false);

        $htmlFiltered = $responseFiltered->getContent();
        $this->assertMatchesRegularExpression('/<option\s+value="active"\s+selected>/i', $htmlFiltered);

        $responseInvalidStatus = $this->get(route('products.index', [
            'status' => 'invalid',
        ]));

        $responseInvalidStatus->assertStatus(200);
        $htmlInvalid = $responseInvalidStatus->getContent();
        $this->assertMatchesRegularExpression('/<option\s+value="all"\s+selected>/i', $htmlInvalid);
    }
}
