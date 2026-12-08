<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BagProduct;
use App\Models\CloudSyncDeletion;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PosProductSyncController extends Controller
{
    /**
     * Recibe 1 o varios productos desde jspos-sales.
     * Si el producto ya existe en JSBolsas: actualiza SOLO identidad/etiquetado
     * (sku, pos_product_id, name, category, is_variable_quantity, is_active, pos_reference_price)
     * y NUNCA toca cost, price, price_tier_*, fórmulas ni medidas técnicas.
     */
    public function pushProducts(Request $request): JsonResponse
    {
        $request->validate([
            'products'                       => 'required|array|min:1',
            'products.*.name'                => 'required|string|max:255',
            'products.*.sku'                 => 'nullable|string|max:50',
            'products.*.id'                  => 'nullable|integer',
            'products.*.pos_product_id'      => 'nullable|integer',
            'products.*.category'            => 'nullable|string|max:255',
            'products.*.category_name'       => 'nullable|string|max:255',
            'products.*.price'               => 'nullable|numeric',
            'products.*.pos_reference_price' => 'nullable|numeric',
            'products.*.is_variable_quantity'=> 'nullable|boolean',
            'products.*.is_active'           => 'nullable|boolean',
            'products.*.deleted'             => 'nullable|boolean',
            'products.*.deleted_at'          => 'nullable|string',
        ]);

        $productsInput = $request->input('products', []);
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $skipped = 0;

        DB::beginTransaction();
        try {
            foreach ($productsInput as $item) {
                $posId = null;
                if (isset($item['pos_product_id']) && is_numeric($item['pos_product_id']) && (int) $item['pos_product_id'] > 0) {
                    $posId = (int) $item['pos_product_id'];
                } elseif (isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                    $posId = (int) $item['id'];
                }

                $incomingSku = strtoupper(trim((string) ($item['sku'] ?? '')));
                if ($incomingSku === '' && $posId !== null) {
                    $incomingSku = 'POS-' . $posId;
                }
                if ($incomingSku === '') {
                    continue;
                }

                $existing = BagProduct::where('sku', $incomingSku)->first();
                if (!$existing && $posId !== null) {
                    $existing = BagProduct::where('pos_product_id', $posId)->first();
                }

                $name = trim((string) $item['name']);

                $incomingCategory = null;
                if (array_key_exists('category', $item)) {
                    $incomingCategory = $item['category'] !== null ? trim((string) $item['category']) : null;
                } elseif (array_key_exists('category_name', $item)) {
                    $incomingCategory = $item['category_name'] !== null ? trim((string) $item['category_name']) : null;
                }

                $posRefPrice = null;
                $hasPosRefPrice = false;
                if (array_key_exists('pos_reference_price', $item) && $item['pos_reference_price'] !== null && $item['pos_reference_price'] !== '') {
                    $posRefPrice = (float) $item['pos_reference_price'];
                    $hasPosRefPrice = true;
                } elseif (array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== '') {
                    $posRefPrice = (float) $item['price'];
                    $hasPosRefPrice = true;
                }

                $isDeleted = (isset($item['deleted']) && (bool) $item['deleted'])
                    || (array_key_exists('deleted_at', $item) && trim((string) $item['deleted_at']) !== '');
                $hasIncomingIsActive = $isDeleted || (array_key_exists('is_active', $item) && $item['is_active'] !== null);
                $incomingIsActive = $isDeleted
                    ? false
                    : ($hasIncomingIsActive ? (bool) $item['is_active'] : null);

                if ($existing) {
                    $updates = [
                        'name'                 => $name,
                        'is_variable_quantity' => array_key_exists('is_variable_quantity', $item)
                            ? (bool) $item['is_variable_quantity']
                            : (bool) $existing->is_variable_quantity,
                        'is_active'            => $incomingIsActive !== null
                            ? $incomingIsActive
                            : (bool) $existing->is_active,
                    ];

                    if ($posId !== null) {
                        $updates['pos_product_id'] = $posId;
                    }

                    if ($incomingCategory !== null && $incomingCategory !== '') {
                        $updates['category'] = $incomingCategory;
                    }

                    if ($hasPosRefPrice) {
                        $updates['pos_reference_price'] = $posRefPrice;
                    }

                    if ($existing->sku !== $incomingSku) {
                        $skuCollision = BagProduct::where('sku', $incomingSku)
                            ->where('id', '!=', $existing->id)
                            ->exists();
                        if (!$skuCollision) {
                            $updates['sku'] = $incomingSku;
                        }
                    }

                    if (!$this->posFieldsChanged($existing, $updates)) {
                        $unchanged++;
                        continue;
                    }

                    $existing->fill($updates);
                    $existing->save();
                    $updated++;
                } else {
                    if ($incomingIsActive === false) {
                        $skipped++;
                        continue;
                    }

                    if (Schema::hasTable('cloud_sync_deletions')) {
                        CloudSyncDeletion::where('entity_type', 'product')
                            ->where('sync_id', $incomingSku)
                            ->delete();
                    }

                    $isVariable = array_key_exists('is_variable_quantity', $item)
                        ? (bool) $item['is_variable_quantity']
                        : false;
                    $isActive = $incomingIsActive ?? true;

                    BagProduct::create([
                        'sku'                  => $incomingSku,
                        'pos_product_id'       => $posId,
                        'name'                 => $name,
                        'category'             => ($incomingCategory !== null && $incomingCategory !== '') ? $incomingCategory : 'General',
                        'sale_unit'            => $isVariable ? 'KG' : 'BULTO',
                        'millar_per_bulto'     => 1.0000,
                        'unit_weight_kg'       => $isVariable ? 1.0000 : 0.0000,
                        'real_total_weight_kg' => $isVariable ? 1.0000 : 0.0000,
                        'cost'                 => 0.0000,
                        'price'                => 0.0000,
                        'price_tier_1'         => 0.0000,
                        'price_tier_2'         => 0.0000,
                        'price_tier_3'         => 0.0000,
                        'pos_reference_price'  => $hasPosRefPrice ? $posRefPrice : null,
                        'is_variable_quantity' => $isVariable,
                        'is_active'            => $isActive,
                    ]);

                    $created++;
                }
            }

            DB::commit();

            return response()->json([
                'success'     => true,
                'created'     => $created,
                'updated'     => $updated,
                'unchanged'   => $unchanged,
                'skipped'     => $skipped,
                'server_time' => now()->utc()->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al sincronizar productos desde POS: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Entrega productos nuevos o modificados en JSBolsas hacia jspos-sales
     * (solo identidad/etiquetado, excluyendo bobinas internas de extrusión y sin precios/costos).
     */
    public function pullProducts(Request $request): JsonResponse
    {
        $sinceStr = $request->query('since');
        $since = null;

        if (!empty($sinceStr)) {
            try {
                $since = Carbon::parse($sinceStr)->timezone(config('app.timezone'));
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Formato de fecha since inválido.',
                ], 422);
            }
        }

        $query = BagProduct::query()
            ->where(function ($q) {
                $q->whereNull('sku')
                    ->orWhere('sku', 'not like', 'BOB-%');
            })
            ->where(function ($q) {
                $q->whereNull('category')
                    ->orWhere('category', 'not like', '%Bobina Extrusi%');
            })
            ->orderBy('updated_at', 'asc')
            ->orderBy('id', 'asc');

        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        $products = $query->get()
            ->reject(fn (BagProduct $p) => $p->isInternalExtrusionBobina())
            ->values()
            ->map(function (BagProduct $p) {
                return [
                    'sku'                  => strtoupper(trim((string) $p->sku)),
                    'pos_product_id'       => $p->pos_product_id !== null ? (int) $p->pos_product_id : null,
                    'name'                 => $p->name,
                    'category'             => $p->category,
                    'sale_unit'            => $p->sale_unit,
                    'millar_per_bulto'     => (float) $p->millar_per_bulto,
                    'is_variable_quantity' => (bool) $p->is_variable_quantity,
                    'is_active'            => (bool) $p->is_active,
                    'updated_at'           => $p->updated_at ? $p->updated_at->copy()->utc()->toIso8601String() : null,
                ];
            })
            ->all();

        return response()->json([
            'success'     => true,
            'count'       => count($products),
            'server_time' => now()->utc()->toIso8601String(),
            'products'    => $products,
        ]);
    }

    protected function posFieldsChanged(BagProduct $existing, array $updates): bool
    {
        foreach ($updates as $key => $newVal) {
            $curVal = $existing->$key;
            if ($key === 'pos_reference_price') {
                if (($curVal === null) !== ($newVal === null)) {
                    return true;
                }
                if ($curVal !== null && abs((float) $curVal - (float) $newVal) > 0.00005) {
                    return true;
                }
            } elseif ($key === 'pos_product_id') {
                if (($curVal === null) !== ($newVal === null)) {
                    return true;
                }
                if ($curVal !== null && (int) $curVal !== (int) $newVal) {
                    return true;
                }
            } elseif (in_array($key, ['is_variable_quantity', 'is_active'], true)) {
                if ((bool) $curVal !== (bool) $newVal) {
                    return true;
                }
            } else {
                if ((string) ($curVal ?? '') !== (string) ($newVal ?? '')) {
                    return true;
                }
            }
        }

        return false;
    }
}
