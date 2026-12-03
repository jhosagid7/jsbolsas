<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('raw_material_transfers')) {
            return;
        }

        if (!Schema::hasColumn('raw_material_transfers', 'sync_id')) {
            Schema::table('raw_material_transfers', function (Blueprint $table) {
                $table->string('sync_id', 64)->nullable()->unique()->after('id');
            });
        }

        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS tmp_keep_raw_material_transfer_ids');
            DB::statement("
                CREATE TEMPORARY TABLE tmp_keep_raw_material_transfer_ids (
                    id BIGINT UNSIGNED PRIMARY KEY
                ) AS
                SELECT MIN(id) AS id
                FROM raw_material_transfers
                GROUP BY
                    raw_material_id,
                    from_warehouse,
                    to_warehouse,
                    sacos_transferred,
                    weight_kg,
                    transferred_at,
                    COALESCE(notes, '')
            ");

            DB::statement('
                DELETE t FROM raw_material_transfers t
                LEFT JOIN tmp_keep_raw_material_transfer_ids k ON t.id = k.id
                WHERE k.id IS NULL
            ');

            DB::statement('DROP TEMPORARY TABLE IF EXISTS tmp_keep_raw_material_transfer_ids');

            DB::statement("
                UPDATE raw_material_transfers
                SET sync_id = CONCAT(
                    'TRANS-',
                    SUBSTRING(
                        MD5(CONCAT_WS('|',
                            raw_material_id,
                            from_warehouse,
                            to_warehouse,
                            sacos_transferred,
                            weight_kg,
                            COALESCE(transferred_at, ''),
                            COALESCE(notes, '')
                        )),
                        1,
                        24
                    )
                )
                WHERE sync_id IS NULL OR sync_id = ''
            ");
        } else {
            DB::statement("
                DELETE FROM raw_material_transfers
                WHERE id NOT IN (
                    SELECT MIN(id)
                    FROM raw_material_transfers
                    GROUP BY
                        raw_material_id,
                        from_warehouse,
                        to_warehouse,
                        sacos_transferred,
                        weight_kg,
                        transferred_at,
                        COALESCE(notes, '')
                )
            ");

            $rows = DB::table('raw_material_transfers')
                ->whereNull('sync_id')
                ->orWhere('sync_id', '')
                ->get(['id', 'raw_material_id', 'from_warehouse', 'to_warehouse', 'sacos_transferred', 'weight_kg', 'transferred_at', 'notes']);

            foreach ($rows as $row) {
                $fingerprint = implode('|', [
                    $row->raw_material_id,
                    $row->from_warehouse,
                    $row->to_warehouse,
                    $row->sacos_transferred,
                    $row->weight_kg,
                    $row->transferred_at ?? '',
                    $row->notes ?? '',
                ]);

                DB::table('raw_material_transfers')
                    ->where('id', $row->id)
                    ->update(['sync_id' => 'TRANS-' . substr(md5($fingerprint), 0, 24)]);
            }
        }
    }

    public function down(): void
    {
        // Migración de saneamiento de datos: no se eliminan registros ni se revierte sync_id (propiedad de 2026_10_15_000001).
    }
};
