<?php

namespace Tests\Feature;

use App\Models\BagMachine;
use App\Models\BagMachineIncident;
use App\Models\BagProduct;
use App\Models\BagProduction;
use App\Models\BagShift;
use App\Models\CloudSyncDeletion;
use App\Models\CloudSyncLog;
use App\Models\CloudSyncState;
use App\Models\FormulaVersion;
use App\Models\FormulaVersionItem;
use App\Models\ProductionFormula;
use App\Models\RawMaterial;
use App\Models\RawMaterialTransfer;
use App\Models\User;
use App\Services\CloudSyncService;
use App\Services\UpdateService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductSyncRedesignTest extends TestCase
{
    use RefreshDatabase;

    protected string $cloudToken = 'test_cloud_token_abc123';
    protected string $posToken = 'test_pos_token_xyz789';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cloud_sync.url'       => 'https://bolsas.plasticosmyf.com',
            'services.cloud_sync.token'     => $this->cloudToken,
            'services.cloud_sync.node_role' => 'local',
            'services.pos_sync.token'       => $this->posToken,
        ]);
    }

    public function test_full_bag_product_technical_sheet_and_raw_material_roundtrip(): void
    {
        $rm = RawMaterial::create([
            'name'           => 'Polietileno Baja Densidad Virgen',
            'code'           => 'RM-LDPE-01',
            'description'    => 'Resina virgen grado extrusión',
            'base_price'     => 1.5000,
            'transport_cost' => 0.1500,
            'surcharge'      => 0.1000,
            'final_price'    => 1.7500,
            'is_active'      => true,
        ]);

        $formula = ProductionFormula::create([
            'name'        => 'Mezcla Transparente Estándar',
            'code'        => 'FORM-TRANS-01',
            'description' => '100% Virgen',
            'is_active'   => true,
        ]);
        $version = $formula->createNewVersion([
            ['raw_material_id' => $rm->id, 'quantity_kg' => 25.0],
        ], null, 'Inicial');

        $standard = BagProduct::create([
            'sku'                    => 'SKU-STD-2030',
            'pos_product_id'         => 101,
            'name'                   => 'BOLSA ALTA 20X30 C-2 (10 MILLARES)',
            'category'               => 'Bolsas',
            'material_type'          => 'Alta Densidad',
            'production_formula_id'  => $formula->id,
            'sale_unit'              => 'BULTO',
            'millar_per_bulto'       => 10.0000,
            'width_inch'             => 20.00,
            'length_inch'            => 30.00,
            'gusset_cm'              => 5.50,
            'gauge_caliber'          => 0.0020,
            'unit_weight_kg'         => 1.2000,
            'real_total_weight_kg'   => 18.5000,
            'margin_percentage'      => 48.25,
            'cost'                   => 32.3750,
            'price'                  => 45.0000,
            'price_tier_1'           => 49.5000,
            'price_tier_2'           => 52.6500,
            'price_tier_3'           => 54.4500,
            'pos_reference_price'    => 55.0000,
            'target_units_per_shift' => 8,
            'target_daily_profit'    => 130.0000,
            'is_variable_quantity'   => false,
            'is_composite_rolls'     => false,
            'suggested_rolls_per_package' => 9,
            'is_active'              => true,
        ]);

        $bobina = BagProduct::create([
            'sku'                         => 'SKU-BAMBI-COMP',
            'name'                        => 'BOBINA BAMBI COMPUESTA',
            'category'                    => 'Bobinas',
            'material_type'               => 'Baja Densidad',
            'production_formula_id'       => $formula->id,
            'sale_unit'                   => 'KG',
            'millar_per_bulto'            => 1.0000,
            'width_inch'                  => null,
            'length_inch'                 => null,
            'gusset_cm'                   => null,
            'gauge_caliber'               => null,
            'unit_weight_kg'              => 1.0000,
            'real_total_weight_kg'        => 1.0000,
            'margin_percentage'           => 45.00,
            'cost'                        => 1.7500,
            'price'                       => 3.5000,
            'price_tier_1'                => 3.8500,
            'price_tier_2'                => 4.0950,
            'price_tier_3'                => 4.2350,
            'target_units_per_shift'      => 12,
            'target_daily_profit'         => 105.0000,
            'is_variable_quantity'        => true,
            'is_composite_rolls'          => true,
            'suggested_rolls_per_package' => 12,
            'is_active'                   => true,
        ]);

        $service = app(CloudSyncService::class);
        $payload = $service->exportDeltas();

        $exportedStd = collect($payload['products'])->firstWhere('sku', 'SKU-STD-2030');
        $this->assertNotNull($exportedStd);
        $this->assertEquals('FORM-TRANS-01', $exportedStd['formula_code']);
        $this->assertEquals(18.5, $exportedStd['real_total_weight_kg']);
        $this->assertEquals(48.25, $exportedStd['margin_percentage']);
        $this->assertEquals(49.5, $exportedStd['price_tier_1']);
        $this->assertEquals(52.65, $exportedStd['price_tier_2']);
        $this->assertEquals(54.45, $exportedStd['price_tier_3']);
        $this->assertEquals(130.0, $exportedStd['target_daily_profit']);
        $this->assertEquals(55.0, $exportedStd['pos_reference_price']);
        $this->assertEquals(101, $exportedStd['pos_product_id']);

        $exportedBob = collect($payload['products'])->firstWhere('sku', 'SKU-BAMBI-COMP');
        $this->assertNotNull($exportedBob);
        $this->assertNull($exportedBob['width_inch']);
        $this->assertNull($exportedBob['length_inch']);
        $this->assertNull($exportedBob['gusset_cm']);
        $this->assertNull($exportedBob['gauge_caliber']);
        $this->assertTrue($exportedBob['is_composite_rolls']);
        $this->assertEquals(12, $exportedBob['suggested_rolls_per_package']);

        // Wipe local DB and simulate fresh import (formulas must import before products)
        BagProduct::$suppressSyncTombstone = true;
        BagProduct::query()->delete();
        BagProduct::$suppressSyncTombstone = false;
        FormulaVersionItem::query()->delete();
        FormulaVersion::query()->delete();
        ProductionFormula::query()->delete();
        RawMaterial::query()->delete();

        $imported = $service->importDeltas($payload);
        $this->assertGreaterThanOrEqual(4, $imported);

        $reimportedRm = RawMaterial::where('code', 'RM-LDPE-01')->first();
        $this->assertNotNull($reimportedRm);
        $this->assertEquals(1.5000, (float) $reimportedRm->base_price);
        $this->assertEquals(1.7500, (float) $reimportedRm->final_price);

        $reimportedFormula = ProductionFormula::where('code', 'FORM-TRANS-01')->first();
        $this->assertNotNull($reimportedFormula);
        $this->assertNotNull($reimportedFormula->current_version_id);

        $reimportedStd = BagProduct::where('sku', 'SKU-STD-2030')->first();
        $this->assertNotNull($reimportedStd);
        $this->assertEquals($reimportedFormula->id, $reimportedStd->production_formula_id);
        $this->assertEquals(18.5, (float) $reimportedStd->getRawOriginal('real_total_weight_kg'));
        $this->assertEquals(48.25, (float) $reimportedStd->margin_percentage);
        $this->assertEquals(49.5, (float) $reimportedStd->price_tier_1);
        $this->assertEquals(52.65, (float) $reimportedStd->price_tier_2);
        $this->assertEquals(54.45, (float) $reimportedStd->price_tier_3);
        $this->assertEquals(130.0, (float) $reimportedStd->target_daily_profit);
        $this->assertEquals(55.0, (float) $reimportedStd->pos_reference_price);

        $reimportedBob = BagProduct::where('sku', 'SKU-BAMBI-COMP')->first();
        $this->assertNotNull($reimportedBob);
        $this->assertNull($reimportedBob->width_inch);
        $this->assertNull($reimportedBob->length_inch);
        $this->assertNull($reimportedBob->gusset_cm);
        $this->assertNull($reimportedBob->gauge_caliber);
        $this->assertTrue((bool) $reimportedBob->is_composite_rolls);
        $this->assertEquals(12, $reimportedBob->suggested_rolls_per_package);
    }

    public function test_lww_conflict_resolution_and_anti_ping_pong_zero_write(): void
    {
        $t0 = Carbon::parse('2026-12-03 12:10:00', config('app.timezone'));
        $product = new BagProduct([
            'sku'   => 'SKU-LWW-01',
            'name'  => 'Bolsa LWW Original',
            'price' => 50.00,
            'cost'  => 25.00,
        ]);
        $product->timestamps = false;
        $product->created_at = $t0;
        $product->updated_at = $t0;
        $product->save();

        $service = app(CloudSyncService::class);

        // 1. Older payload must be ignored
        $olderPayload = [
            'products' => [[
                'sku'        => 'SKU-LWW-01',
                'name'       => 'Nombre Viejo',
                'price'      => 40.00,
                'cost'       => 20.00,
                'updated_at' => $t0->copy()->subMinutes(10)->utc()->toIso8601String(),
            ]],
        ];
        $this->assertEquals(0, $service->importDeltas($olderPayload, false));
        $this->assertEquals(50.00, (float) $product->fresh()->price);
        $this->assertEquals('Bolsa LWW Original', $product->fresh()->name);

        // 2. Newer payload must be applied and preserve timestamp on local
        $newerTime = $t0->copy()->addMinutes(10);
        $newerPayload = [
            'products' => [[
                'sku'        => 'SKU-LWW-01',
                'name'       => 'Bolsa LWW Actualizada',
                'price'      => 62.50,
                'cost'       => 30.00,
                'updated_at' => $newerTime->copy()->utc()->toIso8601String(),
            ]],
        ];
        $this->assertEquals(1, $service->importDeltas($newerPayload, false));
        $fresh = $product->fresh();
        $this->assertEquals(62.50, (float) $fresh->price);
        $this->assertEquals('Bolsa LWW Actualizada', $fresh->name);
        $this->assertEquals($newerTime->toDateTimeString(), $fresh->updated_at->toDateTimeString());

        // 3. Anti-ping-pong: re-importing identical attributes with even newer timestamp performs 0 writes
        $pingPongPayload = [
            'products' => [[
                'sku'        => 'SKU-LWW-01',
                'name'       => 'Bolsa LWW Actualizada',
                'price'      => 62.50,
                'cost'       => 30.00,
                'updated_at' => $newerTime->copy()->addMinutes(5)->utc()->toIso8601String(),
            ]],
        ];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $count = $service->importDeltas($pingPongPayload, false);
        $queries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        $this->assertEquals(0, $count);
        $updateQueries = array_filter($queries, fn ($q) => stripos($q, 'update `bag_products`') !== false);
        $this->assertEmpty($updateQueries, 'Anti-ping-pong must not execute UPDATE on bag_products when nothing changed');
        $this->assertEquals($newerTime->toDateTimeString(), $product->fresh()->updated_at->toDateTimeString());

        // 4. Force overwrite applies older payload when forced
        $this->assertEquals(1, $service->importDeltas($olderPayload, true));
        $this->assertEquals(40.00, (float) $product->fresh()->price);
    }

    public function test_product_deletion_tombstone_prevents_resurrection_and_allows_recreation(): void
    {
        $product = BagProduct::create([
            'sku'   => 'SKU-TOMB-01',
            'name'  => 'Bolsa Eliminable',
            'price' => 15.00,
            'cost'  => 8.00,
        ]);

        $product->delete();
        $this->assertDatabaseMissing('bag_products', ['sku' => 'SKU-TOMB-01']);
        $this->assertDatabaseHas('cloud_sync_deletions', [
            'entity_type' => 'product',
            'sync_id'     => 'SKU-TOMB-01',
        ]);

        $service = app(CloudSyncService::class);
        $deltas = $service->exportDeltas();
        $delItem = collect($deltas['deletions'])->firstWhere('sync_id', 'SKU-TOMB-01');
        $this->assertNotNull($delItem);
        $this->assertEquals('product', $delItem['entity_type']);

        // Stale product push with older updated_at must NOT resurrect
        $staleProductPayload = [
            'products' => [[
                'sku'        => 'SKU-TOMB-01',
                'name'       => 'Zombie',
                'price'      => 15.00,
                'updated_at' => now()->subMinutes(10)->utc()->toIso8601String(),
            ]],
        ];
        $this->assertEquals(0, $service->importDeltas($staleProductPayload));
        $this->assertDatabaseMissing('bag_products', ['sku' => 'SKU-TOMB-01']);

        // Intentional recreation with strictly newer timestamp clears tombstone and recreates product
        $recreatedPayload = [
            'products' => [[
                'sku'        => 'SKU-TOMB-01',
                'name'       => 'Bolsa Recreada',
                'price'      => 20.00,
                'updated_at' => now()->addMinutes(5)->utc()->toIso8601String(),
            ]],
        ];
        $this->assertEquals(1, $service->importDeltas($recreatedPayload));
        $this->assertDatabaseHas('bag_products', ['sku' => 'SKU-TOMB-01', 'name' => 'Bolsa Recreada']);
        $this->assertDatabaseMissing('cloud_sync_deletions', ['entity_type' => 'product', 'sync_id' => 'SKU-TOMB-01']);

        // Creating a product locally after a deletion also clears stale tombstone
        CloudSyncDeletion::create(['entity_type' => 'product', 'sync_id' => 'SKU-RECREATE-02']);
        BagProduct::create(['sku' => 'SKU-RECREATE-02', 'name' => 'Recreada Local', 'price' => 10]);
        $this->assertDatabaseMissing('cloud_sync_deletions', ['entity_type' => 'product', 'sync_id' => 'SKU-RECREATE-02']);
    }

    public function test_instant_push_hooks_and_quick_edit_preserves_bobina_flag(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($admin);

        Http::fake([
            'https://bolsas.plasticosmyf.com/api/cloud-sync/push' => Http::response(['success' => true], 200),
        ]);

        // 1. Store triggers instant single-product push
        $this->post(route('products.store'), [
            'name'                   => 'Bolsa Instantánea 30x40',
            'sku'                    => 'INST-3040',
            'sale_unit'              => 'BULTO',
            'millar_per_bulto'       => 10,
            'cost'                   => 10,
            'price'                  => 18,
            'is_variable_quantity'   => 0,
        ])->assertRedirect();

        Http::assertSent(function ($request) {
            $payload = $request['payload'] ?? [];
            return str_contains($request->url(), '/api/cloud-sync/push')
                && count($payload['products'] ?? []) === 1
                && ($payload['products'][0]['sku'] ?? '') === 'INST-3040';
        });

        // 2. Quick edit on bobina without is_variable_quantity preserves true flag + fires instant push
        $bobina = BagProduct::create([
            'sku'                  => 'INST-BOB-01',
            'name'                 => 'Bobina Original',
            'sale_unit'            => 'KG',
            'is_variable_quantity' => true,
            'cost'                 => 2.0,
            'price'                => 3.5,
        ]);

        $this->put(route('products.update', $bobina->id), [
            'name'  => 'Bobina Editada Rápido',
            'sku'   => 'INST-BOB-01',
            'cost'  => 2.2,
            'price' => 3.8,
        ])->assertRedirect();

        $this->assertTrue((bool) $bobina->fresh()->is_variable_quantity);
        $this->assertEquals('Bobina Editada Rápido', $bobina->fresh()->name);

        // 3. Technical update fires instant push
        $this->put(route('products.technical.update', $bobina->id), [
            'name'                   => 'Bobina Ficha Técnica',
            'sku'                    => 'INST-BOB-01',
            'sale_unit'              => 'KG',
            'millar_per_bulto'       => 1,
            'target_units_per_shift' => 10,
            'price'                  => 4.25,
            'is_variable_quantity'   => 1,
            'is_composite_rolls'     => 1,
            'suggested_rolls_per_package' => 8,
        ])->assertRedirect();

        $this->assertTrue((bool) $bobina->fresh()->is_composite_rolls);
        $this->assertEquals(8, $bobina->fresh()->suggested_rolls_per_package);

        // 4. Destroy fires instant deletion tombstone push
        $this->delete(route('products.destroy', $bobina->id))->assertRedirect();
        $this->assertDatabaseMissing('bag_products', ['sku' => 'INST-BOB-01']);

        Http::assertSent(function ($request) {
            $payload = $request['payload'] ?? [];
            return !empty($payload['deletions'])
                && ($payload['deletions'][0]['entity_type'] ?? '') === 'product'
                && ($payload['deletions'][0]['sync_id'] ?? '') === 'INST-BOB-01';
        });

        // 5. Unreachable VPS must NOT block UI when saving
        Http::fake([
            'https://bolsas.plasticosmyf.com/*' => fn () => throw new ConnectionException('Timed out'),
        ]);

        $this->post(route('products.store'), [
            'name' => 'Bolsa Offline',
            'sku'  => 'INST-OFFLINE',
            'cost' => 5,
            'price' => 9,
        ])->assertRedirect();

        $this->assertDatabaseHas('bag_products', ['sku' => 'INST-OFFLINE']);
    }

    public function test_incremental_cloud_sync_tick_runs_with_zero_pending_and_respects_cooldown(): void
    {
        $pastTime = now()->subMinutes(10);

        $admin = User::factory()->make(['role' => 'superadmin']);
        $admin->timestamps = false;
        $admin->created_at = $pastTime;
        $admin->updated_at = $pastTime;
        $admin->save();
        $this->actingAs($admin);

        // Age any pre-seeded records from migrations so pushDeltas() has truly 0 items to push
        foreach (['users', 'bag_machines', 'bag_cost_settings', 'production_formulas'] as $table) {
            \Illuminate\Support\Facades\DB::table($table)->update([
                'created_at' => $pastTime,
                'updated_at' => $pastTime,
            ]);
        }

        $rm = new RawMaterial([
            'name'        => 'Resina Base',
            'code'        => 'RM-BASE',
            'base_price'  => 1.0,
            'final_price' => 1.26,
        ]);
        $rm->timestamps = false;
        $rm->created_at = $pastTime;
        $rm->updated_at = $pastTime;
        $rm->save();

        $prod = new BagProduct([
            'sku'   => 'LOCAL-EXISTING',
            'name'  => 'Producto Local',
            'price' => 10,
            'cost'  => 5,
        ]);
        $prod->timestamps = false;
        $prod->created_at = $pastTime;
        $prod->updated_at = $pastTime;
        $prod->save();

        // Set cursors so pending_count == 0
        $cursorTs = now()->subMinutes(2)->utc()->toIso8601String();
        CloudSyncState::setValue('cloud_sync_last_pushed_at', $cursorTs);
        CloudSyncState::setValue('cloud_sync_last_pulled_server_time', $cursorTs);
        Cache::forget('cloud_sync_last_tick_at');

        $this->assertEquals(0, app(CloudSyncService::class)->getPendingCount());

        $newServerTime = now()->utc()->toIso8601String();
        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/cloud-sync/handshake' => Http::response(['success' => true], 200),
            'https://bolsas.plasticosmyf.com/api/cloud-sync/pull' => Http::response([
                'success'     => true,
                'server_time' => $newServerTime,
                'payload'     => [
                    'products' => [[
                        'sku'        => 'FROM-VPS-01',
                        'name'       => 'Creado en VPS',
                        'price'      => 22.00,
                        'cost'       => 12.00,
                        'updated_at' => now()->utc()->toIso8601String(),
                    ]],
                ],
            ], 200),
        ]);

        $res = $this->postJson(route('cloud_sync.tick'));
        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('records_pulled', 1);

        $this->assertDatabaseHas('bag_products', ['sku' => 'FROM-VPS-01', 'name' => 'Creado en VPS']);
        $this->assertEquals($newServerTime, CloudSyncState::getValue('cloud_sync_last_pulled_server_time'));

        // Verify pull was incremental (since != null) and push was not unnecessarily fired when pending == 0
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/cloud-sync/pull')
                && !empty($request['since']);
        });
        Http::assertNotSent(function ($request) {
            return str_contains($request->url(), '/api/cloud-sync/push');
        });

        // Second immediate tick must skip via cooldown
        $resCooldown = $this->postJson(route('cloud_sync.tick'));
        $resCooldown->assertStatus(200)->assertJsonPath('skipped', true);

        // Disabled isolation check
        config(['services.cloud_sync.token' => '']);
        $this->assertFalse(CloudSyncService::isEnabled());
        Cache::forget('cloud_sync_last_tick_at');
        $this->postJson(route('cloud_sync.tick'))->assertStatus(200)->assertJsonPath('skipped', true);
    }

    public function test_pos_push_products_endpoint_enforces_token_and_never_overwrites_factory_fields(): void
    {
        // 1. Auth checks
        $this->postJson('/api/sync/pos/products', ['products' => []])->assertStatus(401);
        $this->postJson('/api/sync/pos/products', ['products' => []], [
            'X-Sync-Token' => $this->cloudToken, // Wrong channel token when pos_sync.token is set
        ])->assertStatus(401);

        // Unconfigured token -> 500
        config(['services.pos_sync.token' => '', 'services.cloud_sync.token' => '']);
        $this->postJson('/api/sync/pos/products', ['products' => []], [
            'X-Sync-Token' => 'any',
        ])->assertStatus(500);

        // Restore POS token
        config(['services.pos_sync.token' => $this->posToken, 'services.cloud_sync.token' => $this->cloudToken]);

        $formula = ProductionFormula::create(['name' => 'Fórmula Pos Protect', 'code' => 'FORM-PROT', 'is_active' => true]);

        $existing = BagProduct::create([
            'sku'                         => 'SKU-POS-01',
            'name'                        => 'Nombre Original Fábrica',
            'category'                    => 'General',
            'material_type'               => 'Alta Densidad',
            'production_formula_id'       => $formula->id,
            'sale_unit'                   => 'BULTO',
            'millar_per_bulto'            => 10.0000,
            'width_inch'                  => 30.00,
            'length_inch'                 => 40.00,
            'gusset_cm'                   => 4.00,
            'gauge_caliber'               => 0.0025,
            'unit_weight_kg'              => 3.0000,
            'real_total_weight_kg'        => 30.0000,
            'margin_percentage'           => 50.00,
            'cost'                        => 12.3456,
            'price'                       => 20.0000,
            'price_tier_1'                => 22.0000,
            'price_tier_2'                => 23.4000,
            'price_tier_3'                => 24.2000,
            'target_units_per_shift'      => 8,
            'target_daily_profit'         => 120.0000,
            'is_variable_quantity'        => false,
            'is_composite_rolls'          => false,
            'suggested_rolls_per_package' => 9,
            'is_active'                   => true,
        ]);

        // POS pushes identity/status/price updates -> MUST NOT touch factory pricing or technical specs
        $posPayload = [
            'products' => [
                [
                    'id'                   => 777,
                    'sku'                  => 'sku-pos-01',
                    'name'                 => 'BOLSA COMERCIAL POS',
                    'category'             => 'BOLSAS COMERCIALES',
                    'cost'                 => 999.99,
                    'price'                => 55.50,
                    'is_variable_quantity' => true,
                    'is_active'            => false,
                ],
                [
                    'id'                   => 888,
                    'sku'                  => 'SKU-NEW-FROM-POS',
                    'name'                 => 'NUEVA BOLSA DESDE OFICINA',
                    'category'             => 'BOLSAS',
                    'cost'                 => 10.00,
                    'price'                => 18.75,
                    'is_variable_quantity' => false,
                    'is_active'            => true,
                ],
            ],
        ];

        $res = $this->postJson('/api/sync/pos/products', $posPayload, ['X-Sync-Token' => $this->posToken]);
        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('unchanged', 0);

        $existing->refresh();
        // Allowed fields updated:
        $this->assertEquals('BOLSA COMERCIAL POS', $existing->name);
        $this->assertEquals('BOLSAS COMERCIALES', $existing->category);
        $this->assertEquals(777, $existing->pos_product_id);
        $this->assertEquals(55.50, (float) $existing->pos_reference_price);
        $this->assertTrue((bool) $existing->is_variable_quantity);
        $this->assertFalse((bool) $existing->is_active);
        // Factory fields strictly protected:
        $this->assertEquals(12.3456, (float) $existing->cost);
        $this->assertEquals(20.0000, (float) $existing->price);
        $this->assertEquals(22.0000, (float) $existing->price_tier_1);
        $this->assertEquals(23.4000, (float) $existing->price_tier_2);
        $this->assertEquals(24.2000, (float) $existing->price_tier_3);
        $this->assertEquals(50.00, (float) $existing->margin_percentage);
        $this->assertEquals($formula->id, $existing->production_formula_id);
        $this->assertEquals(30.00, (float) $existing->width_inch);
        $this->assertEquals(40.00, (float) $existing->length_inch);
        $this->assertEquals(4.00, (float) $existing->gusset_cm);
        $this->assertEquals(0.0025, (float) $existing->gauge_caliber);
        $this->assertEquals(3.0000, (float) $existing->unit_weight_kg);
        $this->assertEquals(30.0000, (float) $existing->getRawOriginal('real_total_weight_kg'));
        $this->assertEquals('BULTO', $existing->sale_unit);
        $this->assertEquals(10.0000, (float) $existing->millar_per_bulto);
        $this->assertEquals(8, $existing->target_units_per_shift);
        $this->assertEquals(120.0000, (float) $existing->target_daily_profit);
        $this->assertEquals('Alta Densidad', $existing->material_type);

        // New POS product created with zero factory cost/price and pos_reference_price saved
        $newFromPos = BagProduct::where('sku', 'SKU-NEW-FROM-POS')->first();
        $this->assertNotNull($newFromPos);
        $this->assertEquals(888, $newFromPos->pos_product_id);
        $this->assertEquals(0.0, (float) $newFromPos->cost);
        $this->assertEquals(0.0, (float) $newFromPos->price);
        $this->assertEquals(18.75, (float) $newFromPos->pos_reference_price);

        // Re-sending identical payload results in unchanged=2 (anti-ping-pong)
        $resRepeat = $this->postJson('/api/sync/pos/products', $posPayload, ['X-Sync-Token' => $this->posToken]);
        $resRepeat->assertStatus(200)
            ->assertJsonPath('created', 0)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('unchanged', 2);

        // Renaming SKU while preserving pos_product_id updates existing without duplicate
        $resRename = $this->postJson('/api/sync/pos/products', [
            'products' => [[
                'id'   => 777,
                'sku'  => 'SKU-POS-RENAMED',
                'name' => 'BOLSA COMERCIAL POS',
            ]],
        ], ['X-Sync-Token' => $this->posToken]);
        $resRename->assertStatus(200)->assertJsonPath('updated', 1);
        $this->assertEquals(1, BagProduct::where('pos_product_id', 777)->count());
        $this->assertEquals('SKU-POS-RENAMED', BagProduct::where('pos_product_id', 777)->value('sku'));
    }

    public function test_pos_pull_products_endpoint_filters_since_excludes_internal_bobinas_and_omits_prices(): void
    {
        $this->getJson('/api/sync/pos/products')->assertStatus(401);

        $old = new BagProduct([
            'sku'   => 'SKU-OLD-01',
            'name'  => 'Bolsa Antigua',
            'price' => 10,
            'cost'  => 5,
        ]);
        $old->timestamps = false;
        $old->created_at = now()->subDays(3);
        $old->updated_at = now()->subDays(3);
        $old->save();

        BagProduct::create([
            'sku'                  => 'SKU-FRESH-01',
            'pos_product_id'       => 501,
            'name'                 => 'Bolsa Reciente 30x40',
            'category'             => 'Bolsas',
            'sale_unit'            => 'BULTO',
            'millar_per_bulto'     => 20,
            'is_variable_quantity' => false,
            'is_active'            => true,
            'cost'                 => 15.00,
            'price'                => 28.00,
            'price_tier_1'         => 30.80,
        ]);

        // Internal extrusion bobinas must be excluded
        BagProduct::create([
            'sku'                  => 'BOB-BAJA-22-C3-PL',
            'name'                 => 'BOBINA MANGA BAJA 22 CM C-3 PLANA',
            'category'             => 'Bobina Extrusión',
            'is_variable_quantity' => true,
        ]);
        BagProduct::create([
            'sku'                  => 'INT-MANGA-99',
            'name'                 => 'MANGA INTERNA EXTRUSION',
            'category'             => 'Bobina Extrusión',
            'is_variable_quantity' => true,
        ]);

        $since = now()->subMinutes(10)->utc()->toIso8601String();
        $res = $this->getJson('/api/sync/pos/products?since=' . urlencode($since), [
            'X-Sync-Token' => $this->posToken,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 1)
            ->assertJsonStructure(['success', 'count', 'server_time', 'products']);

        $prod = $res->json('products.0');
        $this->assertEquals('SKU-FRESH-01', $prod['sku']);
        $this->assertEquals(501, $prod['pos_product_id']);
        $this->assertEquals('Bolsa Reciente 30x40', $prod['name']);
        $this->assertEquals(20.0, $prod['millar_per_bulto']);
        $this->assertArrayNotHasKey('cost', $prod);
        $this->assertArrayNotHasKey('price', $prod);
        $this->assertArrayNotHasKey('price_tier_1', $prod);
    }

    public function test_update_service_run_migrations_creates_flag_file(): void
    {
        $ver = trim((string) File::get(base_path('version.txt')));
        $flagFile = storage_path('framework/migrated_' . str_replace('.', '_', $ver) . '.log');
        @unlink($flagFile);

        $ok = app(UpdateService::class)->runMigrations();
        $this->assertTrue($ok);
        $this->assertFileExists($flagFile);
    }

    public function test_update_service_falls_back_to_factory_migrations_when_legacy_migration_blocks_full_migrate(): void
    {
        $ver = trim((string) File::get(base_path('version.txt')));
        $flagFile = storage_path('framework/migrated_' . str_replace('.', '_', $ver) . '.log');
        @unlink($flagFile);

        $sanctumMigration = '2019_12_14_000001_create_personal_access_tokens_table';
        $targetMigration = '2026_12_03_000001_add_sync_fields_and_state_table';

        $hadSanctumRow = DB::table('migrations')->where('migration', $sanctumMigration)->first();

        try {
            // Simulate VPS condition: personal_access_tokens table already exists while its migration row is Pending
            DB::table('migrations')->where('migration', $sanctumMigration)->delete();
            Schema::dropIfExists('cloud_sync_states');
            DB::table('migrations')->where('migration', $targetMigration)->delete();

            $ok = app(UpdateService::class)->runMigrations();

            $this->assertTrue($ok);
            $this->assertTrue(Schema::hasTable('cloud_sync_states'));
            $this->assertTrue(DB::table('migrations')->where('migration', $targetMigration)->exists());
            $this->assertFileExists($flagFile);
        } finally {
            if ($hadSanctumRow && !DB::table('migrations')->where('migration', $sanctumMigration)->exists()) {
                DB::table('migrations')->insert([
                    'migration' => $sanctumMigration,
                    'batch'     => (int) ($hadSanctumRow->batch ?? 1),
                ]);
            }
            @unlink($flagFile);
        }
    }

    public function test_push_deltas_splits_large_payload_into_ordered_chunks_and_uses_log_fallback_cursor(): void
    {
        $service = app(CloudSyncService::class);

        // 1. When cloud_sync_states is empty (upgrade from v2.3.2), fallback to last successful push log even if RawMaterial is empty
        $this->assertEquals(0, RawMaterial::count());
        $logTime = now()->subMinutes(5);
        CloudSyncLog::create([
            'node_role'      => 'local',
            'direction'      => 'both',
            'status'         => 'success',
            'records_pushed' => 10,
            'records_pulled' => 2,
            'synced_at'      => $logTime,
        ]);

        $fallbackCursor = $service->getLastPushCursor();
        $this->assertNotNull($fallbackCursor);
        $this->assertLessThanOrEqual(2, abs($fallbackCursor->timestamp - $logTime->timestamp));

        // 2. Clear logs/cursors and create > chunkSize items to verify chunking order and state persistence
        CloudSyncLog::query()->delete();
        CloudSyncState::query()->delete();

        $user = User::factory()->create(['email' => 'chunk.op@bolsas.test', 'role' => 'operator']);
        $machine = BagMachine::create(['name' => 'Selladora Chunk', 'code' => 'SEL-CHUNK-01', 'type' => 'selladora', 'is_active' => true]);
        $formula = ProductionFormula::create(['name' => 'Formula Chunk', 'code' => 'FORM-CHUNK-01', 'description' => 'Test', 'is_active' => true]);
        $product = BagProduct::create([
            'sku'                   => 'SKU-CHUNK-01',
            'name'                  => 'Bolsa Chunk 20x30',
            'production_formula_id' => $formula->id,
            'unit_weight_kg'        => 2.0,
            'is_active'             => true,
        ]);
        $shift = BagShift::create([
            'sync_id'    => 'SHIFT-CHUNK-01',
            'user_id'    => $user->id,
            'machine_id' => $machine->id,
            'shift_type' => 'diurno',
            'start_time' => now()->subHour(),
            'status'     => 'open',
        ]);

        for ($i = 1; $i <= 5; $i++) {
            BagProduction::create([
                'sync_id'       => "PROD-CHUNK-{$i}",
                'bag_shift_id'  => $shift->id,
                'user_id'       => $user->id,
                'machine_id'    => $machine->id,
                'product_id'    => $product->id,
                'quantity'      => 1,
                'weight'        => 5.0 + $i,
                'original_weight' => 5.0 + $i,
                'qr_code'       => "QR-CHUNK-0{$i}",
            ]);
        }

        $sentPayloads = [];
        $attempt = 0;
        $failOnAttempt = null;
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$sentPayloads, &$attempt, &$failOnAttempt, $service) {
            if ($request->url() === 'https://bolsas.plasticosmyf.com/api/cloud-sync/push') {
                $attempt++;
                if ($failOnAttempt !== null && $attempt === $failOnAttempt) {
                    return Http::response(['success' => false, 'message' => 'Simulated timeout/error'], 500);
                }
                $payload = $request->data()['payload'] ?? [];
                $sentPayloads[] = $payload;
                $this->assertLessThanOrEqual(2, $service->countPayloadItems($payload));

                return Http::response(['success' => true, 'processed_count' => $service->countPayloadItems($payload)], 200);
            }

            return Http::response(['error' => 'unexpected'], 404);
        });

        $pushRes = $service->pushDeltas(null, 2);

        $this->assertGreaterThanOrEqual(3, $pushRes['chunks']);
        $this->assertCount($pushRes['chunks'], $sentPayloads);
        $this->assertNotNull(CloudSyncState::getValue('cloud_sync_last_pushed_at'));

        // Verify dependency order across chunks: formulas <= products, and shifts strictly before productions
        $formulaIdx = null;
        $productIdx = null;
        $shiftIdx = null;
        $firstProdIdx = null;
        $pushedProdIds = [];

        foreach ($sentPayloads as $idx => $chunk) {
            if (!empty($chunk['formulas']) && $formulaIdx === null) {
                $formulaIdx = $idx;
            }
            if (!empty($chunk['products']) && $productIdx === null) {
                $productIdx = $idx;
            }
            if (!empty($chunk['shifts']) && $shiftIdx === null) {
                $shiftIdx = $idx;
            }
            if (!empty($chunk['productions'])) {
                if ($firstProdIdx === null) {
                    $firstProdIdx = $idx;
                }
                foreach ($chunk['productions'] as $pRow) {
                    $pushedProdIds[] = $pRow['sync_id'];
                }
            }
        }

        $this->assertNotNull($formulaIdx);
        $this->assertNotNull($productIdx);
        $this->assertNotNull($shiftIdx);
        $this->assertNotNull($firstProdIdx);
        $this->assertLessThanOrEqual($productIdx, $formulaIdx);
        $this->assertLessThan($firstProdIdx, $shiftIdx);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertContains("PROD-CHUNK-{$i}", $pushedProdIds);
        }

        // 3. Partial chunk failure must NOT save cloud_sync_last_pushed_at
        CloudSyncState::where('key', 'cloud_sync_last_pushed_at')->delete();
        $attempt = 0;
        $failOnAttempt = 2;

        try {
            $service->pushDeltas(null, 2);
            $this->fail('Expected exception when second chunk failed.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('2/', $e->getMessage());
        }

        $this->assertNull(CloudSyncState::getValue('cloud_sync_last_pushed_at'));
    }

    public function test_sync_all_runs_pull_even_when_push_times_out_and_updates_products(): void
    {
        RawMaterial::create([
            'code'        => 'RM-EXIST-01',
            'name'        => 'Resina Existente',
            'base_price'  => 1.0,
            'final_price' => 1.26,
            'is_active'   => true,
        ]);

        $olderTs = now()->subHours(2);
        $existingProd = new BagProduct([
            'sku'            => 'SKU-TO-DEACTIVATE',
            'name'           => 'Bolsa Activa Antes',
            'unit_weight_kg' => 3.0,
            'price'          => 15.0,
            'is_active'      => true,
        ]);
        $existingProd->timestamps = false;
        $existingProd->created_at = $olderTs;
        $existingProd->updated_at = $olderTs;
        $existingProd->save();

        $newerUtc = now()->utc()->toIso8601String();

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/cloud-sync/handshake' => Http::response(['success' => true], 200),
            'https://bolsas.plasticosmyf.com/api/cloud-sync/push'      => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 25000 milliseconds'),
            'https://bolsas.plasticosmyf.com/api/cloud-sync/pull'      => Http::response([
                'success'     => true,
                'server_time' => $newerUtc,
                'payload'     => [
                    'products' => [
                        [
                            'sku'        => 'SKU-TO-DEACTIVATE',
                            'name'       => 'Bolsa Desactivada En VPS',
                            'is_active'  => false,
                            'updated_at' => $newerUtc,
                        ],
                        [
                            'sku'            => 'SKU-NEW-FROM-VPS',
                            'name'           => 'Producto Nuevo VPS',
                            'unit_weight_kg' => 4.5,
                            'price'          => 24.00,
                            'is_active'      => true,
                            'updated_at'     => $newerUtc,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = app(CloudSyncService::class)->syncAll(false);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['partial']);
        $this->assertSame(2, $result['records_pulled']);
        $this->assertNotEmpty($result['push_error']);
        $this->assertNull($result['pull_error']);

        $existingProd->refresh();
        $this->assertFalse((bool) $existingProd->is_active);
        $this->assertEquals('Bolsa Desactivada En VPS', $existingProd->name);
        $this->assertDatabaseHas('bag_products', ['sku' => 'SKU-NEW-FROM-VPS', 'is_active' => 1]);
        $this->assertNotNull(CloudSyncState::getValue('cloud_sync_last_pulled_server_time'));
        $this->assertNull(CloudSyncState::getValue('cloud_sync_last_pushed_at'));

        $latestLog = CloudSyncLog::latest('id')->first();
        $this->assertNotNull($latestLog);
        $this->assertSame('partial', $latestLog->status);
        $this->assertSame(2, (int) $latestLog->records_pulled);
    }

    public function test_import_deltas_preloads_maps_and_skips_unchanged_productions_without_n_plus_1(): void
    {
        $service = app(CloudSyncService::class);
        $recordedIso = now()->subMinutes(30)->utc()->startOfSecond()->toIso8601String();
        $shiftStartIso = now()->subHours(2)->utc()->startOfSecond()->toIso8601String();

        $productions = [];
        for ($i = 1; $i <= 30; $i++) {
            $productions[] = [
                'sync_id'                  => "PROD-BULK-{$i}",
                'shift_sync_id'            => 'SHIFT-BULK-01',
                'product_sku'              => 'SKU-BULK-01',
                'machine_code'             => 'EXT-BULK-01',
                'user_email'               => 'op.bulk@bolsas.test',
                'quantity'                 => 2,
                'weight'                   => 10.5,
                'original_weight'          => 10.5,
                'waste_weight_kg'          => 0.25,
                'is_waste_record'          => false,
                'recorded_at'              => $recordedIso,
                'status'                   => 'approved',
                'is_printed'               => true,
                'weight_quality_grade'     => 'A',
                'weight_deviation_percent' => 0.0,
                'completed_packages_count' => 2,
                'fractional_units'         => 0,
                'is_package_completed'     => true,
                'labor_earned_amount'      => 1.50,
                'labor_retained_amount'    => 0.0,
                'qr_code'                  => "QR-BULK-{$i}",
                'metadata'                 => ['batch' => 'B1', 'seq' => $i],
            ];
        }

        $payload = [
            'users' => [[
                'name'     => 'Operario Bulk',
                'email'    => 'op.bulk@bolsas.test',
                'password' => bcrypt('secret123'),
                'profile'  => 'operario',
                'role'     => 'operario',
                'status'   => 'Active',
            ]],
            'machines' => [[
                'code'      => 'EXT-BULK-01',
                'name'      => 'Extrusora Bulk 01',
                'type'      => 'extrusora',
                'is_active' => true,
            ]],
            'products' => [[
                'sku'            => 'SKU-BULK-01',
                'name'           => 'Bolsa Bulk 25x35',
                'unit_weight_kg' => 5.25,
                'is_active'      => true,
            ]],
            'shifts' => [[
                'sync_id'        => 'SHIFT-BULK-01',
                'user_email'     => 'op.bulk@bolsas.test',
                'machine_code'   => 'EXT-BULK-01',
                'shift_type'     => 'diurno',
                'start_time'     => $shiftStartIso,
                'end_time'       => null,
                'status'         => 'open',
                'total_packages' => 60,
                'total_weight'   => 315.0,
                'notes'          => 'Turno bulk',
            ]],
            'productions' => $productions,
        ];

        $firstImported = $service->importDeltas($payload);
        $this->assertSame(34, $firstImported);
        $this->assertSame(30, BagProduction::where('sync_id', 'like', 'PROD-BULK-%')->count());

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $secondImported = $service->importDeltas($payload);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(0, $secondImported);
        $this->assertLessThanOrEqual(25, count($queries), 'Expected preloaded O(1) maps with <= 25 queries, executed ' . count($queries));
    }

    public function test_raw_material_transfer_persists_sync_id_and_importing_three_times_creates_zero_duplicates(): void
    {
        $rm = RawMaterial::create([
            'code'        => 'RM-TR-01',
            'name'        => 'Resina Transfer Test',
            'base_price'  => 1.2,
            'final_price' => 1.46,
            'is_active'   => true,
        ]);
        $user = User::factory()->create(['email' => 'tr.op@bolsas.test', 'role' => 'operator']);

        // 1. Direct create without sync_id must autogenerate TRANS-...
        $autoCreated = RawMaterialTransfer::create([
            'raw_material_id'   => $rm->id,
            'from_warehouse'    => 'principal',
            'to_warehouse'      => 'planta',
            'sacos_transferred' => 2.0,
            'weight_kg'         => 50.0,
            'transferred_by'    => $user->id,
            'transferred_at'    => now()->subMinutes(10),
        ]);
        $this->assertNotEmpty($autoCreated->sync_id);
        $this->assertStringStartsWith('TRANS-', $autoCreated->sync_id);

        // 2. updateOrCreate with explicit sync_id must persist sync_id
        RawMaterialTransfer::updateOrCreate(
            ['sync_id' => 'TRANS-EXPLICIT-01'],
            [
                'raw_material_id'   => $rm->id,
                'from_warehouse'    => 'principal',
                'to_warehouse'      => 'planta',
                'sacos_transferred' => 1.0,
                'weight_kg'         => 25.0,
                'transferred_by'    => $user->id,
                'transferred_at'    => now()->subMinutes(5),
                'notes'             => 'Explicito',
            ]
        );
        $this->assertDatabaseHas('raw_material_transfers', ['sync_id' => 'TRANS-EXPLICIT-01']);

        // 3. Importing the exact same transfer payload 3 consecutive times creates 0 duplicates and skips unchanged writes
        $service = app(CloudSyncService::class);
        $payload = [
            'transfers' => [[
                'sync_id'              => 'TRANS-IMPORT-99',
                'raw_material_code'    => 'RM-TR-01',
                'from_warehouse'       => 'principal',
                'to_warehouse'         => 'planta',
                'sacos_transferred'    => 3.0,
                'weight_kg'            => 75.0,
                'transferred_by_email' => 'tr.op@bolsas.test',
                'transferred_at'       => now()->subMinutes(2)->utc()->startOfSecond()->toIso8601String(),
                'notes'                => 'Sincronizado una sola vez',
            ]],
        ];

        $this->assertSame(1, $service->importDeltas($payload));
        $this->assertSame(0, $service->importDeltas($payload));
        $this->assertSame(0, $service->importDeltas($payload));
        $this->assertSame(1, RawMaterialTransfer::where('sync_id', 'TRANS-IMPORT-99')->count());
        $this->assertSame(3, RawMaterialTransfer::count());
    }

    public function test_deduplicate_raw_material_transfers_migration_removes_clones_and_assigns_deterministic_sync_id(): void
    {
        $rm = RawMaterial::create([
            'code'        => 'RM-DEDUP-01',
            'name'        => 'Resina Deduplicacion',
            'base_price'  => 1.1,
            'final_price' => 1.36,
            'is_active'   => true,
        ]);

        $tsA = '2026-10-19 22:40:03';
        $tsB = '2026-10-20 10:15:00';

        // 6 identical clones of transfer A (with null sync_id)
        $minIdA = null;
        for ($i = 0; $i < 6; $i++) {
            $id = DB::table('raw_material_transfers')->insertGetId([
                'sync_id'           => null,
                'raw_material_id'   => $rm->id,
                'from_warehouse'    => 'principal',
                'to_warehouse'      => 'planta',
                'sacos_transferred' => 1.00,
                'weight_kg'         => 25.0000,
                'transferred_at'    => $tsA,
                'notes'             => null,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
            $minIdA ??= $id;
        }

        // 4 identical clones of transfer B (with null sync_id & notes)
        $minIdB = null;
        for ($i = 0; $i < 4; $i++) {
            $id = DB::table('raw_material_transfers')->insertGetId([
                'sync_id'           => null,
                'raw_material_id'   => $rm->id,
                'from_warehouse'    => 'principal',
                'to_warehouse'      => 'planta',
                'sacos_transferred' => 2.00,
                'weight_kg'         => 50.0000,
                'transferred_at'    => $tsB,
                'notes'             => 'Lote B',
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
            $minIdB ??= $id;
        }

        $this->assertSame(10, RawMaterialTransfer::count());

        $migration = require database_path('migrations/2026_12_03_000002_deduplicate_raw_material_transfers_and_fix_sync_id.php');
        $migration->up();

        $this->assertSame(2, RawMaterialTransfer::count());
        $keptIds = RawMaterialTransfer::orderBy('id')->pluck('id')->all();
        $this->assertSame([$minIdA, $minIdB], $keptIds);

        $expectedSyncA = 'TRANS-' . substr(md5("{$rm->id}|principal|planta|1.00|25.0000|{$tsA}|"), 0, 24);
        $expectedSyncB = 'TRANS-' . substr(md5("{$rm->id}|principal|planta|2.00|50.0000|{$tsB}|Lote B"), 0, 24);

        $this->assertSame($expectedSyncA, RawMaterialTransfer::find($minIdA)->sync_id);
        $this->assertSame($expectedSyncB, RawMaterialTransfer::find($minIdB)->sync_id);

        // Idempotent second run keeps identical state
        $migration->up();
        $this->assertSame(2, RawMaterialTransfer::count());
        $this->assertSame($expectedSyncA, RawMaterialTransfer::find($minIdA)->sync_id);
        $this->assertSame($expectedSyncB, RawMaterialTransfer::find($minIdB)->sync_id);
    }

    public function test_import_deltas_renames_existing_product_matched_by_pos_product_id_without_duplicating(): void
    {
        $service = app(CloudSyncService::class);

        $localProd = BagProduct::create([
            'sku'            => 'POS-707',
            'pos_product_id' => 707,
            'name'           => 'BOLSA DE HIELO 34X74 C-15 1 MILLAR',
            'category'       => 'Bolsas',
            'unit_weight_kg' => 8.0,
            'cost'           => 10.0,
            'price'          => 20.0,
            'is_active'      => true,
        ]);

        $newerUtc = now()->addMinutes(5)->utc()->toIso8601String();
        $payload = [
            'products' => [[
                'sku'                 => 'B04BH3474C15',
                'pos_product_id'      => 707,
                'name'                => 'BOLSA DE HIELO 34X74 C-15 1 MILLAR',
                'category'            => 'Bolsas',
                'unit_weight_kg'      => 8.0,
                'cost'                => 10.0,
                'price'               => 20.0,
                'pos_reference_price' => 25.0,
                'is_active'           => true,
                'updated_at'          => $newerUtc,
            ]],
        ];

        $imported = $service->importDeltas($payload);

        $this->assertSame(1, $imported);
        $this->assertSame(1, BagProduct::where('pos_product_id', 707)->count());
        $this->assertDatabaseMissing('bag_products', ['sku' => 'POS-707']);

        $localProd->refresh();
        $this->assertSame('B04BH3474C15', $localProd->sku);
        $this->assertEquals(25.0, (float) $localProd->pos_reference_price);

        // Re-importing same payload is idempotent (0 writes, 0 duplicates)
        $this->assertSame(0, $service->importDeltas($payload));
        $this->assertSame(1, BagProduct::where('pos_product_id', 707)->count());
    }

    public function test_deduplicate_bag_products_by_pos_product_id_migration_merges_fks_and_removes_pos_placeholder(): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $machine = BagMachine::create(['name' => 'Selladora Dedup', 'code' => 'SEL-DEDUP-1', 'type' => 'selladora', 'is_active' => true]);
        $shift = BagShift::create([
            'sync_id'    => 'SHIFT-DEDUP-01',
            'user_id'    => $user->id,
            'machine_id' => $machine->id,
            'shift_type' => 'diurno',
            'start_time' => now()->subHour(),
            'status'     => 'open',
        ]);

        // 1. Create orphan POS placeholder and real-SKU duplicate sharing pos_product_id = 707
        $tempPlaceholder = BagProduct::create([
            'sku'            => 'POS-707',
            'pos_product_id' => 707,
            'name'           => 'BOLSA DE HIELO 34X74 C-15 1 MILLAR',
            'unit_weight_kg' => 6.0,
            'cost'           => 11.50,
            'price'          => 21.00,
            'is_active'      => true,
        ]);

        $realProduct = BagProduct::create([
            'sku'            => 'B04BH3474C15',
            'pos_product_id' => 707,
            'name'           => 'BOLSA DE HIELO 34X74 C-15 1 MILLAR',
            'unit_weight_kg' => 0.0,
            'cost'           => 0.0,
            'price'          => 0.0,
            'is_active'      => true,
        ]);

        $production = BagProduction::create([
            'sync_id'      => 'PROD-FK-707',
            'bag_shift_id' => $shift->id,
            'user_id'      => $user->id,
            'machine_id'   => $machine->id,
            'product_id'   => $tempPlaceholder->id,
            'quantity'     => 1,
            'weight'       => 6.0,
        ]);

        $incident = BagMachineIncident::create([
            'machine_id'    => $machine->id,
            'production_id' => $production->id,
            'product_id'    => $tempPlaceholder->id,
            'user_id'       => $user->id,
            'title'         => 'Incidente de prueba FK',
            'description'   => 'Apuntaba al POS-707 temporal',
        ]);

        CloudSyncDeletion::query()->delete();

        $migration = require database_path('migrations/2026_12_03_000003_deduplicate_bag_products_by_pos_product_id.php');
        $migration->up();

        $this->assertSame(1, BagProduct::where('pos_product_id', 707)->count());
        $this->assertDatabaseMissing('bag_products', ['id' => $tempPlaceholder->id]);
        $this->assertDatabaseHas('bag_products', ['id' => $realProduct->id, 'sku' => 'B04BH3474C15']);

        // Technical specs preserved onto keeper when realProduct lacked them
        $realProduct->refresh();
        $this->assertEquals(11.50, (float) $realProduct->cost);
        $this->assertEquals(21.00, (float) $realProduct->price);
        $this->assertEquals(6.0, (float) $realProduct->unit_weight_kg);

        // Both foreign keys reassigned cleanly
        $this->assertSame($realProduct->id, $production->fresh()->product_id);
        $this->assertSame($realProduct->id, $incident->fresh()->product_id);

        // Zero false tombstones emitted
        $this->assertDatabaseMissing('cloud_sync_deletions', [
            'entity_type' => 'product',
            'sync_id'     => 'POS-707',
        ]);

        // Idempotent second run
        $migration->up();
        $this->assertSame(1, BagProduct::where('pos_product_id', 707)->count());
    }

    public function test_manual_sku_rename_without_pos_product_id_records_old_sku_tombstone(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($admin);

        $product = BagProduct::create([
            'sku'            => 'MANUAL-OLD-01',
            'name'           => 'Bolsa Manual Antes',
            'pos_product_id' => null,
            'unit_weight_kg' => 2.5,
            'cost'           => 5.0,
            'price'          => 10.0,
            'is_active'      => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/cloud-sync/push' => Http::response(['success' => true], 200),
        ]);

        $response = $this->put(route('products.update', $product->id), [
            'name'  => 'Bolsa Manual Renombrada',
            'sku'   => 'MANUAL-NEW-01',
            'cost'  => 5.5,
            'price' => 11.0,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('bag_products', [
            'id'   => $product->id,
            'sku'  => 'MANUAL-NEW-01',
            'name' => 'Bolsa Manual Renombrada',
        ]);
        $this->assertDatabaseMissing('bag_products', ['sku' => 'MANUAL-OLD-01']);
        $this->assertDatabaseHas('cloud_sync_deletions', [
            'entity_type' => 'product',
            'sync_id'     => 'MANUAL-OLD-01',
        ]);

        Http::assertSentCount(2);
    }

    public function test_pos_push_deactivates_existing_product_without_pos_id_skips_new_deleted_and_reactivates_on_restore(): void
    {
        $existing = BagProduct::create([
            'sku'            => 'B04PULP122030',
            'name'           => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
            'pos_product_id' => null,
            'unit_weight_kg' => 3.0,
            'cost'           => 15.50,
            'price'          => 25.00,
            'is_active'      => true,
        ]);

        $res = $this->postJson('/api/sync/pos/products', [
            'products' => [
                [
                    'id'             => 501,
                    'pos_product_id' => 501,
                    'sku'            => 'B04PULP122030',
                    'name'           => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
                    'is_active'      => false,
                    'deleted'        => true,
                ],
                [
                    'id'             => 999,
                    'pos_product_id' => 999,
                    'sku'            => 'B04OLDDELETED',
                    'name'           => 'BOLSA ELIMINADA HISTORICA POS',
                    'is_active'      => false,
                    'deleted'        => true,
                ],
            ],
        ], ['X-Sync-Token' => $this->posToken]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('created', 0)
            ->assertJsonPath('skipped', 1);

        $existing->refresh();
        $this->assertFalse((bool) $existing->is_active);
        $this->assertEquals(501, $existing->pos_product_id);
        $this->assertEquals(15.50, (float) $existing->cost);
        $this->assertEquals(25.00, (float) $existing->price);
        $this->assertDatabaseMissing('bag_products', ['sku' => 'B04OLDDELETED']);

        // Restaurar en POS vuelve a activar el registro existente sin duplicarlo
        $resRestore = $this->postJson('/api/sync/pos/products', [
            'products' => [
                [
                    'id'             => 501,
                    'pos_product_id' => 501,
                    'sku'            => 'B04PULP122030',
                    'name'           => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
                    'is_active'      => true,
                    'deleted'        => false,
                ],
            ],
        ], ['X-Sync-Token' => $this->posToken]);

        $resRestore->assertStatus(200)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('created', 0);

        $this->assertTrue((bool) $existing->fresh()->is_active);
    }

    public function test_label_generator_hides_and_blocks_inactive_catalog_products(): void
    {
        $user = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($user);

        BagProduct::create([
            'sku'            => 'B042030PULP',
            'name'           => 'BOLSA DE PULPA 20X30 C-15 (3 MILLARES)',
            'unit_weight_kg' => 3.0,
            'cost'           => 20.0,
            'price'          => 30.0,
            'is_active'      => true,
        ]);

        $inactive = BagProduct::create([
            'sku'            => 'B04PULP122030',
            'name'           => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
            'unit_weight_kg' => 3.0,
            'cost'           => 15.0,
            'price'          => 25.0,
            'is_active'      => false,
        ]);

        $indexRes = $this->get('/etiquetas');
        $indexRes->assertStatus(200)
            ->assertSee('B042030PULP')
            ->assertDontSee('B04PULP122030');

        $genRes = $this->post('/etiquetas/generate', [
            'items' => [
                [
                    'type' => 'catalog',
                    'id'   => $inactive->id,
                    'qty'  => 1,
                ],
            ],
        ]);

        $genRes->assertRedirect()
            ->assertSessionHas('error');

        $directUrl = route('labels.pdf.direct', [
            'data' => base64_encode(json_encode([
                'items' => [
                    [
                        'type' => 'catalog',
                        'id'   => $inactive->id,
                        'qty'  => 1,
                    ],
                ],
            ])),
        ]);
        $this->get($directUrl)->assertStatus(404);
    }
}
