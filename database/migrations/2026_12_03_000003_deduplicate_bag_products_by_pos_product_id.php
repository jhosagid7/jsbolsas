<?php

use App\Models\BagProduct;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bag_products') || !Schema::hasColumn('bag_products', 'pos_product_id')) {
            return;
        }

        $duplicatePosIds = DB::table('bag_products')
            ->select('pos_product_id')
            ->whereNotNull('pos_product_id')
            ->where('pos_product_id', '>', 0)
            ->groupBy('pos_product_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('pos_product_id')
            ->all();

        if (empty($duplicatePosIds)) {
            return;
        }

        $hasProductions = Schema::hasTable('bag_productions') && Schema::hasColumn('bag_productions', 'product_id');
        $hasIncidents = Schema::hasTable('bag_machine_incidents') && Schema::hasColumn('bag_machine_incidents', 'product_id');

        foreach ($duplicatePosIds as $posId) {
            DB::transaction(function () use ($posId, $hasProductions, $hasIncidents) {
                $rows = BagProduct::where('pos_product_id', (int) $posId)->get();
                if ($rows->count() <= 1) {
                    return;
                }

                $sorted = $rows->sort(function (BagProduct $a, BagProduct $b) {
                    $aIsTemp = preg_match('/^POS-\d+$/i', trim((string) $a->sku)) === 1;
                    $bIsTemp = preg_match('/^POS-\d+$/i', trim((string) $b->sku)) === 1;
                    if ($aIsTemp !== $bIsTemp) {
                        return $aIsTemp ? 1 : -1;
                    }

                    $aHasSpec = $a->production_formula_id !== null
                        || (float) $a->cost > 0
                        || (float) $a->price > 0
                        || (float) $a->unit_weight_kg > 0;
                    $bHasSpec = $b->production_formula_id !== null
                        || (float) $b->cost > 0
                        || (float) $b->price > 0
                        || (float) $b->unit_weight_kg > 0;
                    if ($aHasSpec !== $bHasSpec) {
                        return $aHasSpec ? -1 : 1;
                    }

                    $aTs = $a->updated_at ? $a->updated_at->timestamp : 0;
                    $bTs = $b->updated_at ? $b->updated_at->timestamp : 0;
                    if ($aTs !== $bTs) {
                        return $bTs <=> $aTs;
                    }

                    return $b->id <=> $a->id;
                })->values();

                /** @var BagProduct $keeper */
                $keeper = $sorted->first();
                $duplicates = $sorted->slice(1);

                $keeperDirty = false;
                foreach ($duplicates as $dup) {
                    if ($keeper->production_formula_id === null && $dup->production_formula_id !== null) {
                        $keeper->production_formula_id = $dup->production_formula_id;
                        $keeperDirty = true;
                    }
                    if ((float) $keeper->cost <= 0 && (float) $dup->cost > 0) {
                        $keeper->cost = $dup->cost;
                        $keeperDirty = true;
                    }
                    if ((float) $keeper->price <= 0 && (float) $dup->price > 0) {
                        $keeper->price = $dup->price;
                        $keeperDirty = true;
                    }
                    if ((float) $keeper->unit_weight_kg <= 0 && (float) $dup->unit_weight_kg > 0) {
                        $keeper->unit_weight_kg = $dup->unit_weight_kg;
                        $keeperDirty = true;
                    }
                }

                if ($keeperDirty) {
                    $keeper->save();
                }

                BagProduct::$suppressSyncTombstone = true;
                try {
                    foreach ($duplicates as $dup) {
                        if ($hasProductions) {
                            DB::table('bag_productions')
                                ->where('product_id', $dup->id)
                                ->update(['product_id' => $keeper->id]);
                        }
                        if ($hasIncidents) {
                            DB::table('bag_machine_incidents')
                                ->where('product_id', $dup->id)
                                ->update(['product_id' => $keeper->id]);
                        }
                        $dup->delete();
                    }
                } finally {
                    BagProduct::$suppressSyncTombstone = false;
                }
            });
        }
    }

    public function down(): void
    {
        // Saneamiento de duplicados por pos_product_id: no reversible sin perder integridad referencial.
    }
};
