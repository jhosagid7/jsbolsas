<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bag_products')) {
            Schema::table('bag_products', function (Blueprint $table) {
                if (!Schema::hasColumn('bag_products', 'pos_product_id')) {
                    $table->unsignedBigInteger('pos_product_id')->nullable()->index()->after('sku');
                }

                if (!Schema::hasColumn('bag_products', 'pos_reference_price')) {
                    $table->decimal('pos_reference_price', 12, 4)->nullable()->after('price_tier_3');
                }
            });

            if (!$this->indexExists('bag_products', 'bag_products_updated_at_index')) {
                Schema::table('bag_products', function (Blueprint $table) {
                    $table->index('updated_at', 'bag_products_updated_at_index');
                });
            }
        }

        if (!Schema::hasTable('cloud_sync_states')) {
            Schema::create('cloud_sync_states', function (Blueprint $table) {
                $table->id();
                $table->string('key', 80)->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_sync_states');

        if (Schema::hasTable('bag_products')) {
            if ($this->indexExists('bag_products', 'bag_products_updated_at_index')) {
                Schema::table('bag_products', function (Blueprint $table) {
                    $table->dropIndex('bag_products_updated_at_index');
                });
            }

            Schema::table('bag_products', function (Blueprint $table) {
                if (Schema::hasColumn('bag_products', 'pos_reference_price')) {
                    $table->dropColumn('pos_reference_price');
                }
                if (Schema::hasColumn('bag_products', 'pos_product_id')) {
                    if ($this->indexExists('bag_products', 'bag_products_pos_product_id_index')) {
                        $table->dropIndex('bag_products_pos_product_id_index');
                    }
                    $table->dropColumn('pos_product_id');
                }
            });
        }
    }

    protected function indexExists(string $table, string $indexName): bool
    {
        try {
            $driver = DB::getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
                return !empty($rows);
            }

            if ($driver === 'sqlite') {
                $rows = DB::select("PRAGMA index_list('{$table}')");
                foreach ($rows as $row) {
                    if (($row->name ?? null) === $indexName) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }
};
