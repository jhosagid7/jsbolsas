<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\User;
use App\Models\BagShift;
use App\Models\BagMachine;
use App\Models\BagProduct;
use App\Models\BagProduction;
use App\Models\RawMaterial;
use App\Models\RawMaterialStock;
use App\Models\RawMaterialTransfer;
use App\Models\ProductionFormula;
use App\Models\FormulaVersion;
use App\Models\FormulaItem;
use App\Models\CloudSyncLog;
use App\Models\BagCostSetting;
use App\Models\RawMaterialAudit;
use App\Models\CloudSyncDeletion;
use App\Models\CloudSyncState;

class CloudSyncService
{
    public const PUSH_CHUNK_SIZE = 150;
    public const BULK_HTTP_TIMEOUT_SECONDS = 60;

    protected string $cloudUrl;
    protected string $syncToken;
    protected string $nodeRole;

    /** @var array<string, int>|null */
    protected ?array $importUserIdsByEmail = null;
    protected ?int $importFallbackUserId = null;

    /** @var array<string, int>|null */
    protected ?array $importMachineIdsByCode = null;
    protected ?int $importFallbackMachineId = null;

    /** @var array<string, int>|null */
    protected ?array $importProductIdsBySku = null;
    protected ?int $importFallbackProductId = null;

    public function __construct()
    {
        $this->cloudUrl = rtrim((string) config('services.cloud_sync.url', ''), '/');
        $this->syncToken = trim((string) config('services.cloud_sync.token', ''));
        $this->nodeRole = trim((string) config('services.cloud_sync.node_role', 'local')) ?: 'local';
    }

    public static function isEnabled(): bool
    {
        $url = trim((string) config('services.cloud_sync.url', ''));
        $token = trim((string) config('services.cloud_sync.token', ''));
        $role = trim((string) config('services.cloud_sync.node_role', 'local')) ?: 'local';

        return $role === 'local' && $url !== '' && $token !== '';
    }

    public function isConfigured(): bool
    {
        return $this->cloudUrl !== '' && $this->syncToken !== '';
    }

    public function getCloudUrl(): string
    {
        return $this->cloudUrl;
    }

    public function getNodeRole(): string
    {
        return $this->nodeRole;
    }

    public function getSyncToken(): string
    {
        return $this->syncToken;
    }

    /**
     * Prueba conectividad y latencia contra el endpoint de Handshake
     */
    public function pingCloud(): array
    {
        if (!$this->isConfigured()) {
            return [
                'connected'  => false,
                'latency_ms' => 0,
                'message'    => 'Sincronización con VPS no configurada (CLOUD_SYNC_URL / CLOUD_SYNC_TOKEN).',
            ];
        }

        $start = microtime(true);
        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->withHeaders([
                    'X-Sync-Token' => $this->syncToken,
                    'Accept'       => 'application/json',
                ])
                ->post("{$this->cloudUrl}/api/cloud-sync/handshake", [
                    'node_role'   => $this->nodeRole,
                    'timestamp'   => now()->utc()->toIso8601String(),
                    'app_version' => trim((string) @file_get_contents(base_path('version.txt'))) ?: '2.3.7',
                ]);

            $latency = round((microtime(true) - $start) * 1000, 1);

            if ($response->successful()) {
                return [
                    'connected'   => true,
                    'latency_ms'  => $latency,
                    'message'     => 'Conexión exitosa con VPS en la nube',
                    'server_time' => $response->json('server_time'),
                ];
            }

            return [
                'connected'  => false,
                'latency_ms' => $latency,
                'message'    => 'VPS respondió con error: ' . $response->status(),
            ];
        } catch (\Exception $e) {
            return [
                'connected'  => false,
                'latency_ms' => 0,
                'message'    => 'Sin conexión a internet o VPS inalcanzable: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Obtiene la última fecha/hora de sincronización exitosa
     */
    public function getLastSyncTime(): ?Carbon
    {
        // Si el catálogo básico local está vacío, forzar sincronización total desde el inicio
        if (RawMaterial::count() === 0 || BagProduct::count() === 0) {
            return null;
        }

        $lastLog = CloudSyncLog::where('status', 'success')
            ->latest('synced_at')
            ->first();

        return $lastLog ? Carbon::parse($lastLog->synced_at) : null;
    }

    public function getLastPushCursor(): ?Carbon
    {
        $saved = CloudSyncState::getValue('cloud_sync_last_pushed_at');
        if (!empty($saved)) {
            try {
                return Carbon::parse($saved)->timezone(config('app.timezone'));
            } catch (\Throwable $e) {
            }
        }

        // Fallback seguro tras actualizar a v2.3.3+: evitar re-subir miles de registros históricos si cloud_sync_logs ya tiene éxito previo
        $lastPushLog = CloudSyncLog::where('status', 'success')
            ->whereIn('direction', ['both', 'push'])
            ->latest('synced_at')
            ->first();

        if ($lastPushLog && $lastPushLog->synced_at) {
            return Carbon::parse($lastPushLog->synced_at)->timezone(config('app.timezone'));
        }

        return $this->getLastSyncTime();
    }

    public function getLastPullCursor(): ?Carbon
    {
        if (RawMaterial::count() === 0 || BagProduct::count() === 0) {
            return null;
        }

        $saved = CloudSyncState::getValue('cloud_sync_last_pulled_server_time');
        if (!empty($saved)) {
            try {
                return Carbon::parse($saved)->timezone(config('app.timezone'));
            } catch (\Throwable $e) {
            }
        }

        return $this->getLastSyncTime();
    }

    /**
     * Calcula la cantidad de registros locales pendientes por subir
     */
    public function getPendingCount(): int
    {
        // En el nodo Cloud (VPS central), el servidor es el receptor de las plantas.
        // No tiene registros pendientes por subir a nadie; está en la nube.
        if ($this->nodeRole === 'cloud') {
            return 0;
        }

        $lastSync = $this->getLastPushCursor();
        $dateThreshold = $lastSync ?: now()->subDays(30);

        $pendingProds = BagProduction::where('updated_at', '>', $dateThreshold)->count();
        $pendingShifts = BagShift::where('updated_at', '>', $dateThreshold)->count();
        $pendingTransfers = RawMaterialTransfer::where('updated_at', '>', $dateThreshold)->count();
        $pendingRaw = RawMaterial::where('updated_at', '>', $dateThreshold)->count();
        $pendingFormulas = ProductionFormula::where('updated_at', '>', $dateThreshold)->count();
        $pendingProducts = BagProduct::where('updated_at', '>', $dateThreshold)->count();
        $pendingAudits = Schema::hasTable('raw_material_audits') ? RawMaterialAudit::where('updated_at', '>', $dateThreshold)->count() : 0;
        $pendingDeletions = Schema::hasTable('cloud_sync_deletions') ? CloudSyncDeletion::where('updated_at', '>', $dateThreshold)->count() : 0;
        $pendingCosts = (Schema::hasTable('bag_cost_settings') && BagCostSetting::where('updated_at', '>', $dateThreshold)->exists()) ? 1 : 0;

        return $pendingProds + $pendingShifts + $pendingTransfers + $pendingRaw + $pendingFormulas + $pendingProducts + $pendingAudits + $pendingDeletions + $pendingCosts;
    }

    /**
     * Serializa un BagProduct completo para sincronización técnica entre nodos JSBolsas
     */
    public function formatBagProductPayload(BagProduct $pr): array
    {
        $rawRealWeight = $pr->getRawOriginal('real_total_weight_kg');

        return [
            'sku'                         => strtoupper(trim((string) $pr->sku)),
            'pos_product_id'              => $pr->pos_product_id !== null ? (int) $pr->pos_product_id : null,
            'name'                        => $pr->name,
            'category'                    => $pr->category,
            'material_type'               => $pr->material_type,
            'formula_code'                => $pr->formula?->code,
            'sale_unit'                   => $pr->sale_unit,
            'millar_per_bulto'            => (float) $pr->millar_per_bulto,
            'width_inch'                  => $pr->width_inch !== null ? (float) $pr->width_inch : null,
            'length_inch'                 => $pr->length_inch !== null ? (float) $pr->length_inch : null,
            'gusset_cm'                   => $pr->gusset_cm !== null ? (float) $pr->gusset_cm : null,
            'gauge_caliber'               => $pr->gauge_caliber !== null ? (float) $pr->gauge_caliber : null,
            'unit_weight_kg'              => (float) $pr->unit_weight_kg,
            'real_total_weight_kg'        => $rawRealWeight !== null ? (float) $rawRealWeight : 0.0,
            'margin_percentage'           => (float) $pr->margin_percentage,
            'cost'                        => (float) $pr->cost,
            'price'                       => (float) $pr->price,
            'price_tier_1'                => (float) $pr->price_tier_1,
            'price_tier_2'                => (float) $pr->price_tier_2,
            'price_tier_3'                => (float) $pr->price_tier_3,
            'pos_reference_price'         => $pr->pos_reference_price !== null ? (float) $pr->pos_reference_price : null,
            'target_units_per_shift'      => (int) $pr->target_units_per_shift,
            'target_daily_profit'         => (float) $pr->target_daily_profit,
            'is_variable_quantity'        => (bool) $pr->is_variable_quantity,
            'is_composite_rolls'          => (bool) $pr->is_composite_rolls,
            'suggested_rolls_per_package' => (int) ($pr->suggested_rolls_per_package ?? 9),
            'is_active'                   => (bool) $pr->is_active,
            'updated_at'                  => $pr->updated_at ? $pr->updated_at->copy()->utc()->toIso8601String() : null,
        ];
    }

    /**
     * Empaqueta registros modificados desde una fecha específica
     */
    public function exportDeltas(?Carbon $since = null): array
    {
        $queryDate = $since ? $since->copy()->timezone(config('app.timezone')) : Carbon::createFromTimestamp(0);

        // 1. Turnos operativos
        $shifts = BagShift::with(['user', 'machine'])
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($s) {
                return [
                    'sync_id'        => $s->sync_id ?: ('SHIFT-' . $s->id),
                    'user_email'     => $s->user?->email,
                    'machine_code'   => $s->machine?->code,
                    'shift_type'     => $s->shift_type,
                    'start_time'     => $s->start_time ? $s->start_time->toISOString() : null,
                    'end_time'       => $s->end_time ? $s->end_time->toISOString() : null,
                    'status'         => $s->status,
                    'total_packages' => (float)$s->total_packages,
                    'total_weight'   => (float)$s->total_weight,
                    'notes'          => $s->notes,
                    'updated_at'     => $s->updated_at ? $s->updated_at->toISOString() : null,
                ];
            })->toArray();

        // 2. Producciones y pesajes (bobinas, bultos, mermas)
        $productions = BagProduction::with(['user', 'product', 'machine', 'shift', 'formula'])
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($p) {
                return [
                    'sync_id'                  => $p->sync_id ?: ('PROD-' . $p->id),
                    'shift_sync_id'            => $p->shift?->sync_id,
                    'product_sku'              => $p->product?->sku,
                    'machine_code'             => $p->machine?->code,
                    'user_email'               => $p->user?->email,
                    'formula_code'             => $p->formula?->code,
                    'quantity'                 => (float)$p->quantity,
                    'weight'                   => (float)$p->weight,
                    'original_weight'          => (float)$p->original_weight,
                    'waste_weight_kg'          => (float)$p->waste_weight_kg,
                    'is_waste_record'          => (bool)$p->is_waste_record,
                    'recorded_at'              => $p->recorded_at ? $p->recorded_at->toISOString() : null,
                    'status'                   => $p->status,
                    'is_printed'               => (bool)$p->is_printed,
                    'weight_quality_grade'     => $p->weight_quality_grade,
                    'weight_deviation_percent' => (float)$p->weight_deviation_percent,
                    'completed_packages_count' => (float)$p->completed_packages_count,
                    'fractional_units'         => (float)$p->fractional_units,
                    'is_package_completed'     => (bool)$p->is_package_completed,
                    'labor_earned_amount'      => (float)$p->labor_earned_amount,
                    'labor_retained_amount'    => (float)$p->labor_retained_amount,
                    'qr_code'                  => $p->qr_code,
                    'metadata'                 => $p->metadata,
                    'updated_at'               => $p->updated_at ? $p->updated_at->toISOString() : null,
                ];
            })->toArray();

        // 3. Materias Primas y Stocks
        $rawMaterials = RawMaterial::where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($rm) {
                return [
                    'code'           => $rm->code,
                    'name'           => $rm->name,
                    'description'    => $rm->description,
                    'base_price'     => (float) $rm->base_price,
                    'transport_cost' => (float) $rm->transport_cost,
                    'surcharge'      => (float) $rm->surcharge,
                    'final_price'    => (float) $rm->final_price,
                    'is_active'      => (bool) $rm->is_active,
                    'updated_at'     => $rm->updated_at ? $rm->updated_at->copy()->utc()->toIso8601String() : null,
                ];
            })->toArray();

        $stocks = RawMaterialStock::with('rawMaterial')
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($st) {
                return [
                    'raw_material_code' => $st->rawMaterial?->code,
                    'warehouse_type'    => $st->warehouse_type,
                    'sacos_count'       => (float)$st->sacos_count,
                    'total_kg'          => (float)$st->total_kg,
                    'updated_at'        => $st->updated_at ? $st->updated_at->toISOString() : null,
                ];
            })->toArray();

        // 4. Traslados entre depósitos
        $transfers = RawMaterialTransfer::with(['rawMaterial', 'transferredByUser'])
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($tr) {
                return [
                    'sync_id'               => $tr->sync_id ?: ('TRANS-' . $tr->id),
                    'raw_material_code'     => $tr->rawMaterial?->code,
                    'from_warehouse'        => $tr->from_warehouse,
                    'to_warehouse'          => $tr->to_warehouse,
                    'sacos_transferred'     => (float)$tr->sacos_transferred,
                    'weight_kg'             => (float)$tr->weight_kg,
                    'transferred_by_email'  => $tr->transferredByUser?->email,
                    'transferred_at'        => $tr->transferred_at ? $tr->transferred_at->toISOString() : null,
                    'notes'                 => $tr->notes,
                    'updated_at'            => $tr->updated_at ? $tr->updated_at->toISOString() : null,
                ];
            })->toArray();

        // 5. Fórmulas de Mezcla (con receta activa e ingredientes)
        $formulas = ProductionFormula::with(['currentVersion.items.rawMaterial'])
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($f) {
                $items = [];
                if ($f->currentVersion) {
                    foreach ($f->currentVersion->items as $it) {
                        $items[] = [
                            'raw_material_code' => $it->rawMaterial?->code,
                            'quantity_kg'       => (float) $it->quantity_kg,
                            'price_applied'     => (float) $it->price_applied,
                            'cost_per_kg'       => (float) $it->price_applied,
                        ];
                    }
                }
                return [
                    'code'        => $f->code ?: ('FORM-' . $f->id),
                    'name'        => $f->name,
                    'description' => $f->description,
                    'is_active'   => (bool) $f->is_active,
                    'items'       => $items,
                    'updated_at'  => $f->updated_at ? $f->updated_at->copy()->utc()->toIso8601String() : null,
                ];
            })->toArray();

        // 6. Catálogo de Productos / Medidas de Bolsas y Bobinas (Ficha técnica completa)
        $products = BagProduct::with('formula')
            ->where('updated_at', '>=', $queryDate)
            ->get()
            ->map(fn (BagProduct $pr) => $this->formatBagProductPayload($pr))
            ->toArray();

        // 8. Máquinas y Líneas de Producción
        $machines = BagMachine::where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($m) {
                return [
                    'name'       => $m->name,
                    'code'       => $m->code,
                    'type'       => $m->type,
                    'is_active'  => (bool)$m->is_active,
                    'updated_at' => $m->updated_at ? $m->updated_at->toISOString() : null,
                ];
            })->toArray();

        // 9. Usuarios y Operarios de Fábrica
        $users = User::where('updated_at', '>=', $queryDate)
            ->get()
            ->map(function ($u) {
                return [
                    'name'                 => $u->name,
                    'email'                => $u->email,
                    'password'             => $u->getRawOriginal('password'),
                    'phone'                => $u->phone,
                    'profile'              => $u->profile ?: $u->role ?: 'operario',
                    'role'                 => $u->role ?: $u->profile ?: 'operario',
                    'status'               => $u->status ?? 'Active',
                    'weekly_salary'        => (float)$u->weekly_salary,
                    'work_days_per_week'   => (int)$u->work_days_per_week,
                    'pay_partial_packages' => (bool)$u->pay_partial_packages,
                    'updated_at'           => $u->updated_at ? $u->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })->toArray();

        // 10. Arqueos y Balances de Masa Semanal de Materia Prima
        $audits = [];
        if (Schema::hasTable('raw_material_audits')) {
            $audits = RawMaterialAudit::with('auditedByUser')
                ->where('updated_at', '>=', $queryDate)
                ->get()
                ->map(function ($a) {
                    return [
                        'sync_id'                  => $a->sync_id ?: ('AUDIT-' . $a->id),
                        'audit_date'               => $a->audit_date ? $a->audit_date->format('Y-m-d') : null,
                        'period_start'             => $a->period_start ? $a->period_start->format('Y-m-d') : null,
                        'period_end'               => $a->period_end ? $a->period_end->format('Y-m-d') : null,
                        'initial_plant_kg'         => (float)$a->initial_plant_kg,
                        'transferred_to_plant_kg'  => (float)$a->transferred_to_plant_kg,
                        'final_counted_plant_kg'   => (float)$a->final_counted_plant_kg,
                        'consumed_kg'              => (float)$a->consumed_kg,
                        'good_production_kg'       => (float)$a->good_production_kg,
                        'waste_purga_kg'           => (float)$a->waste_purga_kg,
                        'variance_kg'              => (float)$a->variance_kg,
                        'variance_percentage'      => (float)$a->variance_percentage,
                        'status'                   => $a->status,
                        'audited_by_email'         => $a->auditedByUser?->email,
                        'notes'                    => $a->notes,
                        'updated_at'               => $a->updated_at ? $a->updated_at->toISOString() : null,
                    ];
                })->toArray();
        }

        // 11. Costos Generales de Fábrica y Precio $/kg de Resina
        $costSettings = null;
        if (Schema::hasTable('bag_cost_settings')) {
            $settings = BagCostSetting::first();
            if ($settings && (!$since || ($settings->updated_at && $settings->updated_at >= $queryDate))) {
                $costSettings = [
                    'resin_price_per_kg'   => (float)$settings->resin_price_per_kg,
                    'shift_fixed_cost'     => (float)$settings->shift_fixed_cost,
                    'daily_profit_target'  => (float)$settings->daily_profit_target,
                    'margin_40_multiplier' => (float)$settings->margin_40_multiplier,
                    'margin_45_multiplier' => (float)$settings->margin_45_multiplier,
                    'margin_50_multiplier' => (float)$settings->margin_50_multiplier,
                    'margin_60_multiplier' => (float)$settings->margin_60_multiplier,
                    'tier1_multiplier'     => (float)$settings->tier1_multiplier,
                    'tier2_multiplier'     => (float)$settings->tier2_multiplier,
                    'tier3_multiplier'     => (float)$settings->tier3_multiplier,
                    'updated_at'           => $settings->updated_at ? $settings->updated_at->toISOString() : null,
                ];
            }
        }

        // 12. Registros Eliminados (Tombstones para eliminación sincronizada)
        $deletions = [];
        if (Schema::hasTable('cloud_sync_deletions')) {
            $deletions = CloudSyncDeletion::where('updated_at', '>=', $queryDate)
                ->get()
                ->map(function ($d) {
                    return [
                        'entity_type' => $d->entity_type,
                        'sync_id'     => $d->sync_id,
                        'updated_at'  => $d->updated_at ? $d->updated_at->copy()->utc()->toIso8601String() : null,
                    ];
                })->toArray();
        }

        return [
            'users'         => $users,
            'machines'      => $machines,
            'shifts'        => $shifts,
            'productions'   => $productions,
            'raw_materials' => $rawMaterials,
            'stocks'        => $stocks,
            'transfers'     => $transfers,
            'formulas'      => $formulas,
            'products'      => $products,
            'audits'        => $audits,
            'cost_settings' => $costSettings,
            'deletions'     => $deletions,
        ];
    }

    /**
     * Importa registros recibidos aplicando resolución de conflictos LWW (updated_at),
     * anti-ping-pong por comparación de valores reales, precarga en memoria (sin N+1)
     * y tombstones sin resurrección.
     */
    public function importDeltas(array $payload, bool $forceOverwrite = false): int
    {
        $processed = 0;

        $hasDeletions = !empty($payload['deletions']) && is_array($payload['deletions']);
        $hasUsers = !empty($payload['users']) && is_array($payload['users']);
        $hasMachines = !empty($payload['machines']) && is_array($payload['machines']);
        $hasRawMaterials = !empty($payload['raw_materials']) && is_array($payload['raw_materials']);
        $hasStocks = !empty($payload['stocks']) && is_array($payload['stocks']);
        $hasFormulas = !empty($payload['formulas']) && is_array($payload['formulas']);
        $hasProducts = !empty($payload['products']) && is_array($payload['products']);
        $hasShifts = !empty($payload['shifts']) && is_array($payload['shifts']);
        $hasProductions = !empty($payload['productions']) && is_array($payload['productions']);
        $hasTransfers = !empty($payload['transfers']) && is_array($payload['transfers']);
        $hasAudits = !empty($payload['audits']) && is_array($payload['audits']);
        $hasCostSettings = !empty($payload['cost_settings']) && is_array($payload['cost_settings']);

        $needsDeletions = $hasDeletions || $hasProducts || $hasShifts || $hasProductions || $hasTransfers;
        $hasDeletionsTable = $needsDeletions && Schema::hasTable('cloud_sync_deletions');

        $needsUsers = $hasUsers || $hasShifts || $hasProductions || $hasTransfers || $hasAudits;
        $hasUserStatusCol = $hasUsers && Schema::hasColumn('users', 'status');
        $hasUserRoleCol = $hasUsers && Schema::hasColumn('users', 'role');

        $needsMachines = $hasMachines || $hasShifts || $hasProductions;
        $needsRawMaterials = $hasRawMaterials || $hasStocks || $hasFormulas || $hasTransfers;
        $needsProducts = $hasProducts || $hasProductions || ($hasDeletions && collect($payload['deletions'])->contains('entity_type', 'product'));

        DB::beginTransaction();
        try {
            // ── Precarga en memoria (evita N+1 queries en lotes grandes) ──
            $deletionsByTypeSync = [];
            $deletedNonProductSyncIds = [];
            $productTombstonesBySku = [];
            if ($hasDeletionsTable) {
                foreach (CloudSyncDeletion::all() as $delRow) {
                    if ($delRow->entity_type === 'product') {
                        $uDelSku = strtoupper(trim((string) $delRow->sync_id));
                        $productTombstonesBySku[$uDelSku] = $delRow;
                        $deletionsByTypeSync['product|' . $uDelSku] = $delRow;
                    } else {
                        $deletedNonProductSyncIds[$delRow->sync_id] = true;
                        $deletionsByTypeSync[$delRow->entity_type . '|' . $delRow->sync_id] = $delRow;
                    }
                }
            }

            $usersByEmail = [];
            if ($needsUsers) {
                $this->importUserIdsByEmail = [];
                $this->importFallbackUserId = null;
                foreach (User::all() as $u) {
                    $emailKey = strtolower(trim((string) $u->email));
                    if ($emailKey !== '') {
                        $usersByEmail[$emailKey] = $u;
                        $this->importUserIdsByEmail[$emailKey] = (int) $u->id;
                    }
                    if ($this->importFallbackUserId === null) {
                        $this->importFallbackUserId = (int) $u->id;
                    }
                }
            }

            $machinesByCode = [];
            if ($needsMachines) {
                $this->importMachineIdsByCode = [];
                $this->importFallbackMachineId = null;
                foreach (BagMachine::all() as $m) {
                    $machinesByCode[$m->code] = $m;
                    $this->importMachineIdsByCode[$m->code] = (int) $m->id;
                    if ($this->importFallbackMachineId === null) {
                        $this->importFallbackMachineId = (int) $m->id;
                    }
                }
            }

            $rawMaterialsByCode = $needsRawMaterials
                ? RawMaterial::all()->keyBy('code')->all()
                : [];

            $stocksByKey = [];
            if ($hasStocks) {
                foreach (RawMaterialStock::all() as $st) {
                    $stocksByKey[$st->raw_material_id . ':' . $st->warehouse_type] = $st;
                }
            }

            $formulasByCode = [];
            $formulaIdsByCode = [];
            if ($hasFormulas) {
                foreach (ProductionFormula::with('currentVersion.items.rawMaterial')->get() as $f) {
                    if (!empty($f->code)) {
                        $formulasByCode[$f->code] = $f;
                        $formulaIdsByCode[$f->code] = (int) $f->id;
                    }
                }
            } elseif ($hasProducts || $hasProductions) {
                foreach (ProductionFormula::pluck('id', 'code')->all() as $fCode => $fId) {
                    if (!empty($fCode)) {
                        $formulaIdsByCode[(string) $fCode] = (int) $fId;
                    }
                }
            }

            $productsBySku = [];
            $productsByPosId = [];
            if ($needsProducts) {
                $this->importProductIdsBySku = [];
                $this->importFallbackProductId = null;
                foreach (BagProduct::all() as $p) {
                    $uSku = strtoupper(trim((string) $p->sku));
                    if ($uSku !== '') {
                        $productsBySku[$uSku] = $p;
                        $this->importProductIdsBySku[$uSku] = (int) $p->id;
                    }
                    $posId = $p->pos_product_id !== null ? (int) $p->pos_product_id : 0;
                    if ($posId > 0) {
                        if (!isset($productsByPosId[$posId])) {
                            $productsByPosId[$posId] = $p;
                        } else {
                            $cachedIsTemp = preg_match('/^POS-\d+$/i', (string) $productsByPosId[$posId]->sku) === 1;
                            $currentIsTemp = preg_match('/^POS-\d+$/i', $uSku) === 1;
                            if ($cachedIsTemp && !$currentIsTemp) {
                                $productsByPosId[$posId] = $p;
                            }
                        }
                    }
                    if ($this->importFallbackProductId === null) {
                        $this->importFallbackProductId = (int) $p->id;
                    }
                }
            }

            // -1. Procesar eliminaciones primero para limpiar registros eliminados en otros nodos
            if ($hasDeletions && $hasDeletionsTable) {
                foreach ($payload['deletions'] as $del) {
                    $entityType = $del['entity_type'] ?? '';
                    $syncId = trim((string) ($del['sync_id'] ?? ''));
                    if ($syncId === '') {
                        continue;
                    }

                    $delUtc = !empty($del['updated_at']) ? $this->parseUtc($del['updated_at']) : null;

                    if ($entityType === 'production') {
                        BagProduction::where('sync_id', $syncId)->delete();
                        $delKey = 'production|' . $syncId;
                        if (!isset($deletionsByTypeSync[$delKey])) {
                            $deletionsByTypeSync[$delKey] = CloudSyncDeletion::firstOrCreate([
                                'entity_type' => $entityType,
                                'sync_id'     => $syncId,
                            ]);
                        }
                        $deletedNonProductSyncIds[$syncId] = true;
                        $processed++;
                    } elseif ($entityType === 'shift') {
                        BagShift::where('sync_id', $syncId)->delete();
                        $delKey = 'shift|' . $syncId;
                        if (!isset($deletionsByTypeSync[$delKey])) {
                            $deletionsByTypeSync[$delKey] = CloudSyncDeletion::firstOrCreate([
                                'entity_type' => $entityType,
                                'sync_id'     => $syncId,
                            ]);
                        }
                        $deletedNonProductSyncIds[$syncId] = true;
                        $processed++;
                    } elseif ($entityType === 'product') {
                        $sku = strtoupper($syncId);
                        $existingProd = $productsBySku[$sku] ?? null;
                        $shouldDelete = true;

                        if ($existingProd && !$forceOverwrite && $delUtc && $existingProd->updated_at) {
                            if ($existingProd->updated_at->copy()->utc()->gt($delUtc)) {
                                $shouldDelete = false;
                            }
                        }

                        if ($shouldDelete) {
                            if ($existingProd) {
                                BagProduct::$suppressSyncTombstone = true;
                                try {
                                    $deletedId = (int) $existingProd->id;
                                    $deletedPosId = ($existingProd->pos_product_id !== null && (int) $existingProd->pos_product_id > 0)
                                        ? (int) $existingProd->pos_product_id
                                        : null;
                                    $existingProd->delete();
                                } finally {
                                    BagProduct::$suppressSyncTombstone = false;
                                }
                                unset($productsBySku[$sku], $this->importProductIdsBySku[$sku]);
                                if ($deletedPosId !== null && isset($productsByPosId[$deletedPosId]) && (int) $productsByPosId[$deletedPosId]->id === $deletedId) {
                                    unset($productsByPosId[$deletedPosId]);
                                }
                                if ($this->importFallbackProductId === $deletedId) {
                                    $this->importFallbackProductId = !empty($this->importProductIdsBySku)
                                        ? reset($this->importProductIdsBySku)
                                        : null;
                                }
                            }

                            $tombstoneKey = 'product|' . $sku;
                            $tombstone = $productTombstonesBySku[$sku] ?? ($deletionsByTypeSync[$tombstoneKey] ?? CloudSyncDeletion::firstOrNew([
                                'entity_type' => 'product',
                                'sync_id'     => $sku,
                            ]));
                            $targetTs = $delUtc
                                ? $delUtc->copy()->timezone(config('app.timezone'))
                                : now();
                            if ($this->nodeRole === 'cloud') {
                                $nowLocal = now();
                                if ($nowLocal->gt($targetTs)) {
                                    $targetTs = $nowLocal;
                                }
                            }
                            if (!$tombstone->exists || !$tombstone->updated_at || $targetTs->gt($tombstone->updated_at)) {
                                $tombstone->timestamps = false;
                                if (!$tombstone->exists) {
                                    $tombstone->created_at = $targetTs;
                                }
                                $tombstone->updated_at = $targetTs;
                                $tombstone->save();
                            }
                            $tombstoneWasCached = isset($productTombstonesBySku[$sku]);
                            $productTombstonesBySku[$sku] = $tombstone;
                            $deletionsByTypeSync[$tombstoneKey] = $tombstone;
                            if ($existingProd || !$tombstoneWasCached) {
                                $processed++;
                            }
                        }
                    } else {
                        $delKey = $entityType . '|' . $syncId;
                        if (!isset($deletionsByTypeSync[$delKey])) {
                            $deletionsByTypeSync[$delKey] = CloudSyncDeletion::firstOrCreate([
                                'entity_type' => $entityType,
                                'sync_id'     => $syncId,
                            ]);
                        }
                        $deletedNonProductSyncIds[$syncId] = true;
                        $processed++;
                    }
                }
            }

            // 0. Usuarios y Operarios de Fábrica
            if ($hasUsers) {
                foreach ($payload['users'] as $uData) {
                    $rawEmail = trim((string) ($uData['email'] ?? ''));
                    if ($rawEmail === '') continue;
                    $emailKey = strtolower($rawEmail);
                    $profileVal = $uData['profile'] ?? $uData['role'] ?? 'operario';
                    $existingUser = $usersByEmail[$emailKey] ?? null;

                    if ($existingUser) {
                        $updateData = [
                            'name'                 => $uData['name'] ?? $existingUser->name,
                            'phone'                => $uData['phone'] ?? $existingUser->phone,
                            'profile'              => $profileVal,
                            'weekly_salary'        => (float) ($uData['weekly_salary'] ?? $existingUser->weekly_salary),
                            'work_days_per_week'   => (int) ($uData['work_days_per_week'] ?? $existingUser->work_days_per_week),
                            'pay_partial_packages' => (bool) ($uData['pay_partial_packages'] ?? $existingUser->pay_partial_packages),
                        ];
                        if (!empty($uData['password'])) {
                            $updateData['password'] = $uData['password'];
                        }
                        if ($hasUserStatusCol && !empty($uData['status'])) {
                            $updateData['status'] = $uData['status'];
                        }
                        if ($hasUserRoleCol) {
                            $updateData['role'] = $profileVal;
                        }

                        if (!$this->userAttributesChanged($existingUser, $updateData)) {
                            continue;
                        }
                        $existingUser->update($updateData);
                    } else {
                        $insertData = [
                            'name'                 => $uData['name'] ?? 'Usuario Fábrica',
                            'email'                => $rawEmail,
                            'password'             => $uData['password'] ?? bcrypt('password123'),
                            'phone'                => $uData['phone'] ?? null,
                            'profile'              => $profileVal,
                            'weekly_salary'        => (float) ($uData['weekly_salary'] ?? 90.00),
                            'work_days_per_week'   => (int) ($uData['work_days_per_week'] ?? 6),
                            'pay_partial_packages' => (bool) ($uData['pay_partial_packages'] ?? false),
                            'created_at'           => now(),
                            'updated_at'           => now(),
                        ];
                        if ($hasUserStatusCol) {
                            $insertData['status'] = $uData['status'] ?? 'Active';
                        }
                        if ($hasUserRoleCol) {
                            $insertData['role'] = $profileVal;
                        }
                        $newUserId = (int) DB::table('users')->insertGetId($insertData);
                        $newUser = User::find($newUserId);
                        if ($newUser) {
                            $usersByEmail[$emailKey] = $newUser;
                        }
                        $this->importUserIdsByEmail[$emailKey] = $newUserId;
                        if ($this->importFallbackUserId === null) {
                            $this->importFallbackUserId = $newUserId;
                        }
                    }
                    $processed++;
                }
            }

            // 0.1 Máquinas y Líneas de Producción
            if ($hasMachines) {
                foreach ($payload['machines'] as $mData) {
                    if (empty($mData['code'])) continue;
                    $mCode = (string) $mData['code'];
                    $attrs = [
                        'name'      => $mData['name'] ?? $mCode,
                        'type'      => in_array($mData['type'] ?? '', ['extrusora', 'selladora']) ? $mData['type'] : 'selladora',
                        'is_active' => (bool) ($mData['is_active'] ?? true),
                    ];
                    $existingMachine = $machinesByCode[$mCode] ?? null;
                    if ($existingMachine) {
                        if (
                            (string) ($existingMachine->name ?? '') === (string) $attrs['name']
                            && (string) ($existingMachine->type ?? '') === (string) $attrs['type']
                            && (bool) $existingMachine->is_active === $attrs['is_active']
                        ) {
                            continue;
                        }
                        $existingMachine->update($attrs);
                    } else {
                        $createdMachine = BagMachine::create(array_merge(['code' => $mCode], $attrs));
                        $machinesByCode[$mCode] = $createdMachine;
                        $this->importMachineIdsByCode[$mCode] = (int) $createdMachine->id;
                        if ($this->importFallbackMachineId === null) {
                            $this->importFallbackMachineId = (int) $createdMachine->id;
                        }
                    }
                    $processed++;
                }
            }

            // 1. Materias Primas
            if ($hasRawMaterials) {
                foreach ($payload['raw_materials'] as $matData) {
                    if (empty($matData['code'])) continue;
                    $matCode = (string) $matData['code'];

                    $basePrice = (float) ($matData['base_price'] ?? $matData['cost_per_kg'] ?? 0);
                    $transport = (float) ($matData['transport_cost'] ?? $matData['shipping_cost_per_kg'] ?? 0.13);
                    $surcharge = (float) ($matData['surcharge'] ?? $matData['customs_cost_per_kg'] ?? 0.13);
                    $finalPrice = array_key_exists('final_price', $matData)
                        ? (float) $matData['final_price']
                        : RawMaterial::calculateFinalPrice($basePrice, $transport, $surcharge);

                    $existingMat = $rawMaterialsByCode[$matCode] ?? null;
                    $incomingUtc = !empty($matData['updated_at']) ? $this->parseUtc($matData['updated_at']) : null;

                    if ($existingMat && !$forceOverwrite && $incomingUtc && $existingMat->updated_at) {
                        if ($existingMat->updated_at->copy()->utc()->gt($incomingUtc)) {
                            continue;
                        }
                    }

                    $attrs = [
                        'name'           => $matData['name'] ?? $matCode,
                        'description'    => $matData['description'] ?? ($existingMat?->description),
                        'base_price'     => $basePrice,
                        'transport_cost' => $transport,
                        'surcharge'      => $surcharge,
                        'final_price'    => $finalPrice,
                        'is_active'      => (bool) ($matData['is_active'] ?? true),
                    ];

                    if ($existingMat) {
                        if (!$this->rawMaterialAttributesChanged($existingMat, $attrs)) {
                            continue;
                        }
                        $existingMat->fill($attrs);
                        $this->saveWithNodeTimestamp($existingMat, $incomingUtc);
                    } else {
                        $mat = new RawMaterial(array_merge(['code' => $matCode], $attrs));
                        $this->saveWithNodeTimestamp($mat, $incomingUtc);
                        $rawMaterialsByCode[$matCode] = $mat;
                    }

                    $processed++;
                }
            }

            // 2. Existencias de Materias Primas por Depósito
            if ($hasStocks) {
                foreach ($payload['stocks'] as $stData) {
                    $matCode = $stData['raw_material_code'] ?? null;
                    if (empty($matCode) || empty($stData['warehouse_type'])) continue;
                    $mat = $rawMaterialsByCode[$matCode] ?? null;
                    if (!$mat) continue;

                    $stockKey = $mat->id . ':' . $stData['warehouse_type'];
                    $sacosCount = (float) ($stData['sacos_count'] ?? 0);
                    $totalKg = (float) ($stData['total_kg'] ?? 0);
                    $existingStock = $stocksByKey[$stockKey] ?? null;

                    if ($existingStock) {
                        if (
                            abs((float) $existingStock->sacos_count - $sacosCount) <= 0.00005
                            && abs((float) $existingStock->total_kg - $totalKg) <= 0.00005
                        ) {
                            continue;
                        }
                        $existingStock->update([
                            'sacos_count' => $sacosCount,
                            'total_kg'    => $totalKg,
                        ]);
                    } else {
                        $createdStock = RawMaterialStock::create([
                            'raw_material_id' => $mat->id,
                            'warehouse_type'  => $stData['warehouse_type'],
                            'sacos_count'     => $sacosCount,
                            'total_kg'        => $totalKg,
                        ]);
                        $stocksByKey[$stockKey] = $createdStock;
                    }
                    $processed++;
                }
            }

            // 3. Fórmulas de Mezcla (SIEMPRE antes de Productos para resolver formula_code)
            if ($hasFormulas) {
                foreach ($payload['formulas'] as $fData) {
                    if (empty($fData['code'])) continue;
                    $fCode = (string) $fData['code'];
                    $incomingUtc = !empty($fData['updated_at']) ? $this->parseUtc($fData['updated_at']) : null;

                    $formula = $formulasByCode[$fCode] ?? null;

                    if ($formula && !$forceOverwrite && $incomingUtc && $formula->updated_at) {
                        if ($formula->updated_at->copy()->utc()->gt($incomingUtc)) {
                            continue;
                        }
                    }

                    $formulaAttrs = [
                        'name'        => $fData['name'] ?? $fCode,
                        'description' => $fData['description'] ?? '',
                        'is_active'   => (bool) ($fData['is_active'] ?? true),
                    ];

                    $changed = false;
                    if (!$formula) {
                        $formula = new ProductionFormula(array_merge(['code' => $fCode], $formulaAttrs));
                        $this->saveWithNodeTimestamp($formula, $incomingUtc);
                        $formulasByCode[$fCode] = $formula;
                        $formulaIdsByCode[$fCode] = (int) $formula->id;
                        $changed = true;
                    } elseif (
                        (string) ($formula->name ?? '') !== (string) $formulaAttrs['name']
                        || (string) ($formula->description ?? '') !== (string) $formulaAttrs['description']
                        || (bool) $formula->is_active !== $formulaAttrs['is_active']
                    ) {
                        $formula->fill($formulaAttrs);
                        $this->saveWithNodeTimestamp($formula, $incomingUtc);
                        $changed = true;
                    }

                    if (!empty($fData['items']) && is_array($fData['items'])) {
                        $itemsPayload = [];
                        foreach ($fData['items'] as $item) {
                            $rmCode = $item['raw_material_code'] ?? null;
                            if (empty($rmCode)) continue;
                            $rm = $rawMaterialsByCode[$rmCode] ?? null;
                            if ($rm) {
                                $itemsPayload[] = [
                                    'raw_material_id' => $rm->id,
                                    'quantity_kg'     => (float) ($item['quantity_kg'] ?? 0),
                                ];
                            }
                        }

                        if (!empty($itemsPayload) && $this->formulaItemsDiffer($formula, $itemsPayload)) {
                            $formula->createNewVersion($itemsPayload, null, 'Sincronizado vía CloudSync');
                            if ($this->nodeRole !== 'cloud' && $incomingUtc !== null) {
                                $formula->timestamps = false;
                                $formula->updated_at = $incomingUtc->copy()->timezone(config('app.timezone'));
                                $formula->save();
                                $formula->timestamps = true;
                            }
                            $formula->load('currentVersion.items.rawMaterial');
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        $processed++;
                    }
                }
            }

            // 4. Catálogo de Productos (Ficha técnica completa + match por pos_product_id + LWW + Anti-ping-pong + Tombstone)
            if ($hasProducts) {
                foreach ($payload['products'] as $prodData) {
                    $sku = strtoupper(trim((string) ($prodData['sku'] ?? '')));
                    if ($sku === '') continue;

                    $incomingUtc = !empty($prodData['updated_at']) ? $this->parseUtc($prodData['updated_at']) : null;
                    $incomingPosId = (array_key_exists('pos_product_id', $prodData) && $prodData['pos_product_id'] !== null && $prodData['pos_product_id'] !== '' && (int) $prodData['pos_product_id'] > 0)
                        ? (int) $prodData['pos_product_id']
                        : null;

                    if ($hasDeletionsTable && isset($productTombstonesBySku[$sku])) {
                        $tombstone = $productTombstonesBySku[$sku];
                        $tombstoneUtc = $tombstone->updated_at ? $tombstone->updated_at->copy()->utc() : null;
                        if (!$incomingUtc || ($tombstoneUtc && $tombstoneUtc->gte($incomingUtc))) {
                            continue;
                        }
                        $tombstone->delete();
                        unset($productTombstonesBySku[$sku], $deletionsByTypeSync['product|' . $sku]);
                    }

                    $existing = $productsBySku[$sku] ?? null;
                    if (!$existing && $incomingPosId !== null && isset($productsByPosId[$incomingPosId])) {
                        $existing = $productsByPosId[$incomingPosId];
                    }

                    if ($existing && !$forceOverwrite && $incomingUtc && $existing->updated_at) {
                        if ($existing->updated_at->copy()->utc()->gt($incomingUtc)) {
                            continue;
                        }
                    }

                    $attrs = $this->mapProductPayloadToAttributes($prodData, $existing, $formulaIdsByCode);

                    if ($existing) {
                        $oldSku = strtoupper(trim((string) $existing->sku));
                        $oldPosId = ($existing->pos_product_id !== null && (int) $existing->pos_product_id > 0)
                            ? (int) $existing->pos_product_id
                            : null;

                        if ($oldSku !== $sku && !isset($productsBySku[$sku])) {
                            $attrs['sku'] = $sku;
                        }

                        if (!$this->productAttributesChanged($existing, $attrs)) {
                            continue;
                        }

                        $existing->fill($attrs);
                        $this->saveWithNodeTimestamp($existing, $incomingUtc);

                        $finalSku = strtoupper(trim((string) $existing->sku));
                        if ($oldSku !== '' && $oldSku !== $finalSku) {
                            unset($productsBySku[$oldSku], $this->importProductIdsBySku[$oldSku]);
                        }
                        if ($finalSku !== '') {
                            $productsBySku[$finalSku] = $existing;
                            $this->importProductIdsBySku[$finalSku] = (int) $existing->id;
                        }

                        $newPosId = ($existing->pos_product_id !== null && (int) $existing->pos_product_id > 0)
                            ? (int) $existing->pos_product_id
                            : null;
                        if ($oldPosId !== null && $oldPosId !== $newPosId && isset($productsByPosId[$oldPosId]) && (int) $productsByPosId[$oldPosId]->id === (int) $existing->id) {
                            unset($productsByPosId[$oldPosId]);
                        }
                        if ($newPosId !== null) {
                            $productsByPosId[$newPosId] = $existing;
                        }
                    } else {
                        $product = new BagProduct(array_merge(['sku' => $sku], $attrs));
                        $this->saveWithNodeTimestamp($product, $incomingUtc);
                        $productsBySku[$sku] = $product;
                        $this->importProductIdsBySku[$sku] = (int) $product->id;
                        $newPosId = ($product->pos_product_id !== null && (int) $product->pos_product_id > 0)
                            ? (int) $product->pos_product_id
                            : null;
                        if ($newPosId !== null) {
                            $productsByPosId[$newPosId] = $product;
                        }
                        if ($this->importFallbackProductId === null) {
                            $this->importFallbackProductId = (int) $product->id;
                        }
                    }

                    $processed++;
                }
            }

            // 5. Turnos de Operarios
            $shiftIdsBySyncId = [];
            if ($hasShifts) {
                $shiftSyncIds = [];
                foreach ($payload['shifts'] as $sData) {
                    if (!empty($sData['sync_id'])) {
                        $shiftSyncIds[] = $sData['sync_id'];
                    }
                }
                $existingShifts = $this->fetchModelsBySyncIdMap(BagShift::class, $shiftSyncIds);
                foreach ($existingShifts as $sKey => $sModel) {
                    $shiftIdsBySyncId[$sKey] = (int) $sModel->id;
                }

                foreach ($payload['shifts'] as $sData) {
                    if (empty($sData['sync_id'])) continue;
                    $syncId = (string) $sData['sync_id'];
                    if (isset($deletedNonProductSyncIds[$syncId])) {
                        continue;
                    }

                    $existingShift = $existingShifts[$syncId] ?? null;
                    $startTime = !empty($sData['start_time'])
                        ? $this->parseLocalTimestamp($sData['start_time'])
                        : ($existingShift && $existingShift->start_time ? $existingShift->start_time->copy() : now());
                    $endTime = !empty($sData['end_time'])
                        ? $this->parseLocalTimestamp($sData['end_time'])
                        : null;

                    $attrs = [
                        'user_id'        => $this->resolveUserId($sData['user_email'] ?? null),
                        'machine_id'     => $this->resolveMachineId($sData['machine_code'] ?? null),
                        'shift_type'     => in_array($sData['shift_type'] ?? '', ['diurno', 'nocturno']) ? $sData['shift_type'] : 'diurno',
                        'start_time'     => $startTime ?: now(),
                        'end_time'       => $endTime,
                        'status'         => in_array($sData['status'] ?? '', ['open', 'closed']) ? $sData['status'] : 'open',
                        'total_packages' => (float) ($sData['total_packages'] ?? 0),
                        'total_weight'   => (float) ($sData['total_weight'] ?? 0),
                        'notes'          => $sData['notes'] ?? null,
                    ];

                    if ($existingShift) {
                        if (!$this->shiftAttributesChanged($existingShift, $attrs)) {
                            continue;
                        }
                        $existingShift->fill($attrs);
                        $existingShift->save();
                    } else {
                        $createdShift = BagShift::create(array_merge(['sync_id' => $syncId], $attrs));
                        $existingShifts[$syncId] = $createdShift;
                        $shiftIdsBySyncId[$syncId] = (int) $createdShift->id;
                    }
                    $processed++;
                }
            }

            // 6. Producciones (Bobinas, Bultos, Mermas) — Precarga masiva O(1)
            if ($hasProductions) {
                $prodSyncIds = [];
                $referencedShiftSyncIds = [];
                foreach ($payload['productions'] as $pData) {
                    if (!empty($pData['sync_id'])) {
                        $prodSyncIds[] = $pData['sync_id'];
                    }
                    if (!empty($pData['shift_sync_id'])) {
                        $referencedShiftSyncIds[] = $pData['shift_sync_id'];
                    }
                }

                $existingProductions = $this->fetchModelsBySyncIdMap(BagProduction::class, $prodSyncIds);
                $missingShiftIds = array_values(array_diff(array_unique($referencedShiftSyncIds), array_keys($shiftIdsBySyncId)));
                foreach (array_chunk($missingShiftIds, 500) as $idChunk) {
                    foreach (BagShift::whereIn('sync_id', $idChunk)->pluck('id', 'sync_id')->all() as $sKey => $sId) {
                        $shiftIdsBySyncId[$sKey] = (int) $sId;
                    }
                }
                $fallbackShiftId = null;

                foreach ($payload['productions'] as $pData) {
                    if (empty($pData['sync_id'])) continue;
                    $syncId = (string) $pData['sync_id'];
                    if (isset($deletedNonProductSyncIds[$syncId])) {
                        continue;
                    }

                    $shiftSyncKey = $pData['shift_sync_id'] ?? null;
                    if (!empty($shiftSyncKey) && isset($shiftIdsBySyncId[$shiftSyncKey])) {
                        $shiftId = $shiftIdsBySyncId[$shiftSyncKey];
                    } else {
                        if ($fallbackShiftId === null) {
                            $fallbackShiftId = (int) (BagShift::latest('id')->value('id') ?: 1);
                        }
                        $shiftId = $fallbackShiftId;
                    }

                    $fCode = $pData['formula_code'] ?? null;
                    $formulaId = (!empty($fCode) && isset($formulaIdsByCode[$fCode]))
                        ? (int) $formulaIdsByCode[$fCode]
                        : null;

                    $existing = $existingProductions[$syncId] ?? null;
                    $recordedAt = !empty($pData['recorded_at'])
                        ? $this->parseLocalTimestamp($pData['recorded_at'])
                        : ($existing && $existing->recorded_at ? $existing->recorded_at->copy() : now());
                    $qrCode = !empty($pData['qr_code'])
                        ? (string) $pData['qr_code']
                        : ($existing && !empty($existing->qr_code) ? (string) $existing->qr_code : ('PKG-' . strtoupper(Str::random(10))));

                    $attrs = [
                        'bag_shift_id'             => $shiftId,
                        'product_id'               => $this->resolveProductId($pData['product_sku'] ?? null),
                        'machine_id'               => $this->resolveMachineId($pData['machine_code'] ?? null),
                        'user_id'                  => $this->resolveUserId($pData['user_email'] ?? null),
                        'production_formula_id'    => $formulaId,
                        'quantity'                 => (float) ($pData['quantity'] ?? 1),
                        'weight'                   => (float) ($pData['weight'] ?? 0),
                        'original_weight'          => (float) ($pData['original_weight'] ?? $pData['weight'] ?? 0),
                        'waste_weight_kg'          => (float) ($pData['waste_weight_kg'] ?? 0),
                        'is_waste_record'          => (bool) ($pData['is_waste_record'] ?? false),
                        'recorded_at'              => $recordedAt ?: now(),
                        'status'                   => in_array($pData['status'] ?? '', ['pending_review', 'approved', 'rejected']) ? $pData['status'] : 'pending_review',
                        'is_printed'               => (bool) ($pData['is_printed'] ?? false),
                        'weight_quality_grade'     => $pData['weight_quality_grade'] ?? 'B',
                        'weight_deviation_percent' => (float) ($pData['weight_deviation_percent'] ?? 0),
                        'completed_packages_count' => (float) ($pData['completed_packages_count'] ?? 1),
                        'fractional_units'         => (float) ($pData['fractional_units'] ?? 0),
                        'is_package_completed'     => (bool) ($pData['is_package_completed'] ?? true),
                        'labor_earned_amount'      => (float) ($pData['labor_earned_amount'] ?? 0),
                        'labor_retained_amount'    => (float) ($pData['labor_retained_amount'] ?? 0),
                        'qr_code'                  => $qrCode,
                        'metadata'                 => is_array($pData['metadata'] ?? null) ? $pData['metadata'] : [],
                    ];

                    if ($existing) {
                        if (!$this->productionAttributesChanged($existing, $attrs)) {
                            continue;
                        }
                        $existing->fill($attrs);
                        $existing->save();
                    } else {
                        $createdProd = BagProduction::create(array_merge(['sync_id' => $syncId], $attrs));
                        $existingProductions[$syncId] = $createdProd;
                    }
                    $processed++;
                }
            }

            // 7. Traslados de Materia Prima
            if ($hasTransfers) {
                $trSyncIds = array_values(array_filter(array_map(fn ($t) => $t['sync_id'] ?? null, $payload['transfers'])));
                $existingTransfers = $this->fetchModelsBySyncIdMap(RawMaterialTransfer::class, $trSyncIds);

                foreach ($payload['transfers'] as $trData) {
                    if (empty($trData['sync_id'])) continue;
                    $syncId = (string) $trData['sync_id'];
                    if (isset($deletedNonProductSyncIds[$syncId])) {
                        continue;
                    }
                    $trMat = $rawMaterialsByCode[$trData['raw_material_code'] ?? ''] ?? null;
                    if (!$trMat) continue;

                    $existingTr = $existingTransfers[$syncId] ?? null;
                    $transferredAt = !empty($trData['transferred_at'])
                        ? $this->parseLocalTimestamp($trData['transferred_at'])
                        : ($existingTr && $existingTr->transferred_at ? $existingTr->transferred_at->copy() : now());

                    $attrs = [
                        'raw_material_id'   => $trMat->id,
                        'from_warehouse'    => $trData['from_warehouse'] ?? 'principal',
                        'to_warehouse'      => $trData['to_warehouse'] ?? 'planta',
                        'sacos_transferred' => (float) ($trData['sacos_transferred'] ?? 0),
                        'weight_kg'         => (float) ($trData['weight_kg'] ?? 0),
                        'transferred_by'    => !empty($trData['transferred_by_email']) ? $this->resolveUserId($trData['transferred_by_email']) : null,
                        'transferred_at'    => $transferredAt ?: now(),
                        'notes'             => $trData['notes'] ?? null,
                    ];

                    if ($existingTr) {
                        if (!$this->transferAttributesChanged($existingTr, $attrs)) {
                            continue;
                        }
                        $existingTr->fill($attrs);
                        $existingTr->save();
                    } else {
                        $createdTr = RawMaterialTransfer::create(array_merge(['sync_id' => $syncId], $attrs));
                        $existingTransfers[$syncId] = $createdTr;
                    }
                    $processed++;
                }
            }

            // 8. Arqueos y Balances de Masa Semanal de Materia Prima
            if ($hasAudits && Schema::hasTable('raw_material_audits')) {
                $auditSyncIds = array_values(array_filter(array_map(fn ($a) => $a['sync_id'] ?? null, $payload['audits'])));
                $existingAudits = $this->fetchModelsBySyncIdMap(RawMaterialAudit::class, $auditSyncIds);

                foreach ($payload['audits'] as $aData) {
                    if (empty($aData['sync_id'])) continue;
                    $syncId = (string) $aData['sync_id'];
                    $attrs = [
                        'audit_date'              => $aData['audit_date'] ?? now()->toDateString(),
                        'period_start'            => $aData['period_start'] ?? now()->subDays(7)->toDateString(),
                        'period_end'              => $aData['period_end'] ?? now()->toDateString(),
                        'initial_plant_kg'        => (float) ($aData['initial_plant_kg'] ?? 0),
                        'transferred_to_plant_kg' => (float) ($aData['transferred_to_plant_kg'] ?? 0),
                        'final_counted_plant_kg'  => (float) ($aData['final_counted_plant_kg'] ?? 0),
                        'consumed_kg'             => (float) ($aData['consumed_kg'] ?? 0),
                        'good_production_kg'      => (float) ($aData['good_production_kg'] ?? 0),
                        'waste_purga_kg'          => (float) ($aData['waste_purga_kg'] ?? 0),
                        'variance_kg'             => (float) ($aData['variance_kg'] ?? 0),
                        'variance_percentage'     => (float) ($aData['variance_percentage'] ?? 0),
                        'status'                  => $aData['status'] ?? 'approved',
                        'audited_by'              => !empty($aData['audited_by_email']) ? $this->resolveUserId($aData['audited_by_email']) : null,
                        'notes'                   => $aData['notes'] ?? null,
                    ];

                    $existingAudit = $existingAudits[$syncId] ?? null;
                    if ($existingAudit) {
                        if (!$this->auditAttributesChanged($existingAudit, $attrs)) {
                            continue;
                        }
                        $existingAudit->fill($attrs);
                        $existingAudit->save();
                    } else {
                        $createdAudit = RawMaterialAudit::create(array_merge(['sync_id' => $syncId], $attrs));
                        $existingAudits[$syncId] = $createdAudit;
                    }
                    $processed++;
                }
            }

            // 9. Costos Generales de Fábrica y Precio $/kg de Resina
            if ($hasCostSettings && Schema::hasTable('bag_cost_settings')) {
                $csData = $payload['cost_settings'];
                $settings = BagCostSetting::getSettings();
                $costAttrs = [
                    'resin_price_per_kg'   => (float) ($csData['resin_price_per_kg'] ?? $settings->resin_price_per_kg),
                    'shift_fixed_cost'     => (float) ($csData['shift_fixed_cost'] ?? $settings->shift_fixed_cost),
                    'daily_profit_target'  => (float) ($csData['daily_profit_target'] ?? $settings->daily_profit_target),
                    'margin_40_multiplier' => (float) ($csData['margin_40_multiplier'] ?? $settings->margin_40_multiplier),
                    'margin_45_multiplier' => (float) ($csData['margin_45_multiplier'] ?? $settings->margin_45_multiplier),
                    'margin_50_multiplier' => (float) ($csData['margin_50_multiplier'] ?? $settings->margin_50_multiplier),
                    'margin_60_multiplier' => (float) ($csData['margin_60_multiplier'] ?? $settings->margin_60_multiplier),
                    'tier1_multiplier'     => (float) ($csData['tier1_multiplier'] ?? $settings->tier1_multiplier),
                    'tier2_multiplier'     => (float) ($csData['tier2_multiplier'] ?? $settings->tier2_multiplier),
                    'tier3_multiplier'     => (float) ($csData['tier3_multiplier'] ?? $settings->tier3_multiplier),
                ];

                if ($this->floatFieldsDiffer($settings, $costAttrs, array_keys($costAttrs), 0.00005)) {
                    $settings->update($costAttrs);
                    $processed++;
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al importar deltas en CloudSyncService: ' . $e->getMessage());
            throw $e;
        } finally {
            $this->importUserIdsByEmail = null;
            $this->importFallbackUserId = null;
            $this->importMachineIdsByCode = null;
            $this->importFallbackMachineId = null;
            $this->importProductIdsBySku = null;
            $this->importFallbackProductId = null;
        }

        return $processed;
    }

    public function countPayloadItems(array $payload): int
    {
        return count($payload['machines'] ?? [])
            + count($payload['shifts'] ?? [])
            + count($payload['productions'] ?? [])
            + count($payload['raw_materials'] ?? [])
            + count($payload['stocks'] ?? [])
            + count($payload['transfers'] ?? [])
            + count($payload['formulas'] ?? [])
            + count($payload['products'] ?? [])
            + count($payload['audits'] ?? [])
            + count($payload['deletions'] ?? [])
            + (!empty($payload['cost_settings']) ? 1 : 0)
            + count($payload['users'] ?? []);
    }

    /**
     * Divide un payload grande en lotes ordenados por dependencias FK
     * para evitar timeouts HTTP cuando existen miles de registros históricos.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildPushChunks(array $payload, int $chunkSize = self::PUSH_CHUNK_SIZE): array
    {
        $chunkSize = max(1, $chunkSize);
        $totalItems = $this->countPayloadItems($payload);
        if ($totalItems === 0) {
            return [];
        }

        if ($totalItems <= $chunkSize) {
            return [$payload];
        }

        $chunks = [];
        $currentChunk = [];
        $currentCount = 0;

        $flush = function () use (&$chunks, &$currentChunk, &$currentCount): void {
            if ($currentCount > 0 && !empty($currentChunk)) {
                $chunks[] = $currentChunk;
            }
            $currentChunk = [];
            $currentCount = 0;
        };

        $appendKeySlice = function (string $key, array $items) use (&$currentChunk, &$currentCount, $chunkSize, $flush): void {
            if (empty($items)) {
                return;
            }
            foreach (array_chunk($items, $chunkSize) as $slice) {
                $sliceLen = count($slice);
                if ($currentCount > 0 && ($currentCount + $sliceLen) > $chunkSize) {
                    $flush();
                }
                if (!isset($currentChunk[$key])) {
                    $currentChunk[$key] = [];
                }
                foreach ($slice as $row) {
                    $currentChunk[$key][] = $row;
                }
                $currentCount += $sliceLen;
                if ($currentCount >= $chunkSize) {
                    $flush();
                }
            }
        };

        // 1. Primer lote(s) livianos: catálogos, fórmulas (antes que productos), costos y eliminaciones
        foreach (['deletions', 'users', 'machines', 'raw_materials', 'stocks', 'formulas'] as $key) {
            if (!empty($payload[$key]) && is_array($payload[$key])) {
                $appendKeySlice($key, $payload[$key]);
            }
        }

        if (!empty($payload['cost_settings']) && is_array($payload['cost_settings'])) {
            if ($currentCount >= $chunkSize) {
                $flush();
            }
            $currentChunk['cost_settings'] = $payload['cost_settings'];
            $currentCount += 1;
            if ($currentCount >= $chunkSize) {
                $flush();
            }
        }

        if (!empty($payload['products']) && is_array($payload['products'])) {
            $appendKeySlice('products', $payload['products']);
        }

        $flush();

        // 2. Lotes transaccionales pesados en orden estricto (shifts siempre antes que productions)
        foreach (['shifts', 'productions', 'transfers', 'audits'] as $key) {
            if (!empty($payload[$key]) && is_array($payload[$key])) {
                $appendKeySlice($key, $payload[$key]);
                $flush();
            }
        }

        $flush();

        return $chunks;
    }

    /**
     * Sube los deltas locales al VPS en lotes ordenados con tolerancia a cargas masivas
     */
    public function pushDeltas(?Carbon $since = null, int $chunkSize = self::PUSH_CHUNK_SIZE): array
    {
        if (!$this->isConfigured()) {
            return [
                'pushed'  => 0,
                'chunks'  => 0,
                'skipped' => true,
                'message' => 'Sincronización con VPS no configurada (CLOUD_SYNC_URL / CLOUD_SYNC_TOKEN).',
            ];
        }

        $syncStartedAt = now()->utc()->toIso8601String();
        $cursor = $since ?: $this->getLastPushCursor();
        $effectiveSince = $cursor ? $cursor->copy()->subSeconds(5) : null;
        $payload = $this->exportDeltas($effectiveSince);
        $totalItems = $this->countPayloadItems($payload);

        if ($totalItems === 0) {
            CloudSyncState::setValue('cloud_sync_last_pushed_at', $syncStartedAt);
            return [
                'pushed'  => 0,
                'chunks'  => 0,
                'message' => 'No hay registros locales pendientes por subir.',
            ];
        }

        $chunks = $this->buildPushChunks($payload, $chunkSize);
        $totalChunks = count($chunks);

        foreach ($chunks as $idx => $chunkPayload) {
            $chunkNum = $idx + 1;
            $response = Http::connectTimeout(5)
                ->timeout(self::BULK_HTTP_TIMEOUT_SECONDS)
                ->withHeaders([
                    'X-Sync-Token' => $this->syncToken,
                    'Accept'       => 'application/json',
                ])
                ->post("{$this->cloudUrl}/api/cloud-sync/push", [
                    'node_role' => $this->nodeRole,
                    'payload'   => $chunkPayload,
                ]);

            if (!$response->successful()) {
                throw new \Exception("El VPS rechazó el lote {$chunkNum}/{$totalChunks}: " . $response->body());
            }
        }

        CloudSyncState::setValue('cloud_sync_last_pushed_at', $syncStartedAt);

        return [
            'pushed'  => $totalItems,
            'chunks'  => $totalChunks,
            'message' => "Se subieron {$totalItems} registros al VPS en {$totalChunks} lote(s) con éxito.",
        ];
    }

    /**
     * Descarga los deltas nuevos desde el VPS y los aplica localmente
     */
    public function pullDeltas(?Carbon $since = null, bool $forceFull = false): array
    {
        if (!$this->isConfigured()) {
            return [
                'pulled'  => 0,
                'skipped' => true,
                'message' => 'Sincronización con VPS no configurada (CLOUD_SYNC_URL / CLOUD_SYNC_TOKEN).',
            ];
        }

        if ($forceFull || RawMaterial::count() === 0 || BagProduct::count() === 0) {
            $querySince = null;
        } else {
            $lastPull = $since ?: $this->getLastPullCursor();
            $querySince = $lastPull ? $lastPull->copy()->subSeconds(60) : null;
        }

        $response = Http::connectTimeout(5)
            ->timeout(self::BULK_HTTP_TIMEOUT_SECONDS)
            ->withHeaders([
                'X-Sync-Token' => $this->syncToken,
                'Accept'       => 'application/json',
            ])
            ->post("{$this->cloudUrl}/api/cloud-sync/pull", [
                'node_role' => $this->nodeRole,
                'since'     => $querySince ? $querySince->copy()->utc()->toIso8601String() : null,
            ]);

        if (!$response->successful()) {
            throw new \Exception('El VPS falló al responder la consulta de bajada: ' . $response->body());
        }

        $cloudPayload = $response->json('payload') ?: [];
        $imported = $this->importDeltas($cloudPayload, $forceFull);
        $serverTime = $response->json('server_time') ?: now()->utc()->toIso8601String();
        CloudSyncState::setValue('cloud_sync_last_pulled_server_time', (string) $serverTime);

        return [
            'pulled'      => $imported,
            'server_time' => $serverTime,
            'message'     => "Se descargaron y actualizaron {$imported} registros desde el VPS.",
        ];
    }

    /**
     * Push instantáneo no bloqueante de 1 solo BagProduct al VPS
     */
    public function pushSingleProduct(BagProduct $product): array
    {
        if (!self::isEnabled()) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Sincronización instantánea deshabilitada o no configurada.',
            ];
        }

        $product->loadMissing('formula.currentVersion.items.rawMaterial');

        $payload = [
            'products' => [$this->formatBagProductPayload($product)],
        ];

        if ($product->formula) {
            $formula = $product->formula;
            $items = [];
            if ($formula->currentVersion) {
                foreach ($formula->currentVersion->items as $it) {
                    $items[] = [
                        'raw_material_code' => $it->rawMaterial?->code,
                        'quantity_kg'       => (float) $it->quantity_kg,
                        'price_applied'     => (float) $it->price_applied,
                        'cost_per_kg'       => (float) $it->price_applied,
                    ];
                }
            }
            $payload['formulas'] = [[
                'code'        => $formula->code ?: ('FORM-' . $formula->id),
                'name'        => $formula->name,
                'description' => $formula->description,
                'is_active'   => (bool) $formula->is_active,
                'items'       => $items,
                'updated_at'  => $formula->updated_at ? $formula->updated_at->copy()->utc()->toIso8601String() : null,
            ]];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->syncToken,
                'Accept'       => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->cloudUrl}/api/cloud-sync/push", [
                'node_role' => $this->nodeRole,
                'payload'   => $payload,
            ]);

            if ($response->successful()) {
                Log::info("Cloud Instant Sync: Producto {$product->sku} sincronizado con VPS.");
                return ['success' => true, 'count' => 1, 'data' => $response->json()];
            }

            Log::warning("Cloud Instant Sync Warning ({$product->sku}): " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::warning("Cloud Instant Sync Exception ({$product->sku}): " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Push instantáneo no bloqueante del tombstone de eliminación de 1 producto
     */
    public function pushProductDeletion(string $sku): array
    {
        $normalizedSku = strtoupper(trim($sku));
        if ($normalizedSku === '') {
            return ['success' => false, 'skipped' => true, 'message' => 'SKU vacío.'];
        }

        if (!self::isEnabled()) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Sincronización instantánea deshabilitada o no configurada.',
            ];
        }

        $tombstone = Schema::hasTable('cloud_sync_deletions')
            ? CloudSyncDeletion::where('entity_type', 'product')->where('sync_id', $normalizedSku)->first()
            : null;

        $payload = [
            'deletions' => [[
                'entity_type' => 'product',
                'sync_id'     => $normalizedSku,
                'updated_at'  => ($tombstone?->updated_at ?: now())->copy()->utc()->toIso8601String(),
            ]],
        ];

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->syncToken,
                'Accept'       => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->cloudUrl}/api/cloud-sync/push", [
                'node_role' => $this->nodeRole,
                'payload'   => $payload,
            ]);

            if ($response->successful()) {
                Log::info("Cloud Instant Sync: Eliminación de {$normalizedSku} enviada al VPS.");
                return ['success' => true, 'count' => 1, 'data' => $response->json()];
            }

            Log::warning("Cloud Instant Sync Deletion Warning ({$normalizedSku}): " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::warning("Cloud Instant Sync Deletion Exception ({$normalizedSku}): " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Ciclo completo de Sincronización Bidireccional (Push + Pull)
     */
    public function syncAll(bool $forceFull = false): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Sincronización con VPS no configurada (CLOUD_SYNC_URL / CLOUD_SYNC_TOKEN).',
            ];
        }

        $ping = $this->pingCloud();
        if (!$ping['connected']) {
            CloudSyncLog::create([
                'node_role'      => $this->nodeRole,
                'direction'      => 'both',
                'status'         => 'failed',
                'records_pushed' => 0,
                'records_pulled' => 0,
                'error_message'  => $ping['message'],
                'synced_at'      => now(),
            ]);

            return [
                'success' => false,
                'message' => $ping['message'],
            ];
        }

        $recordsPushed = 0;
        $recordsPulled = 0;
        $pushError = null;
        $pullError = null;

        // 1. Subida (Push) aislada: una falla aquí NO debe bloquear la descarga del catálogo
        try {
            $pushRes = $this->pushDeltas();
            $recordsPushed = (int) ($pushRes['pushed'] ?? 0);
        } catch (\Throwable $e) {
            $pushError = $e->getMessage();
            Log::warning('CloudSync pushDeltas falló (continuando con pullDeltas): ' . $pushError);
        }

        // 2. Bajada (Pull) siempre se ejecuta aunque pushDeltas falle o haga timeout
        try {
            $pullRes = $this->pullDeltas(null, $forceFull);
            $recordsPulled = (int) ($pullRes['pulled'] ?? 0);
        } catch (\Throwable $e) {
            $pullError = $e->getMessage();
            Log::warning('CloudSync pullDeltas falló: ' . $pullError);
        }

        if ($pushError === null && $pullError === null) {
            CloudSyncLog::create([
                'node_role'      => $this->nodeRole,
                'direction'      => 'both',
                'status'         => 'success',
                'records_pushed' => $recordsPushed,
                'records_pulled' => $recordsPulled,
                'synced_at'      => now(),
            ]);

            return [
                'success'        => true,
                'partial'        => false,
                'records_pushed' => $recordsPushed,
                'records_pulled' => $recordsPulled,
                'push_error'     => null,
                'pull_error'     => null,
                'message'        => "Sincronización completada: {$recordsPushed} subidos, {$recordsPulled} bajados.",
            ];
        }

        $isPartial = ($pushError === null) !== ($pullError === null);
        $errorParts = [];
        if ($pushError !== null) {
            $errorParts[] = 'Push: ' . $pushError;
        }
        if ($pullError !== null) {
            $errorParts[] = 'Pull: ' . $pullError;
        }
        $combinedError = implode(' | ', $errorParts);

        CloudSyncLog::create([
            'node_role'      => $this->nodeRole,
            'direction'      => 'both',
            'status'         => $isPartial ? 'partial' : 'failed',
            'records_pushed' => $recordsPushed,
            'records_pulled' => $recordsPulled,
            'error_message'  => $combinedError,
            'synced_at'      => now(),
        ]);

        return [
            'success'        => false,
            'partial'        => $isPartial,
            'records_pushed' => $recordsPushed,
            'records_pulled' => $recordsPulled,
            'push_error'     => $pushError,
            'pull_error'     => $pullError,
            'message'        => $isPartial
                ? "Sincronización parcial ({$recordsPushed} subidos, {$recordsPulled} bajados): {$combinedError}"
                : "Error durante la sincronización: {$combinedError}",
        ];
    }

    protected function parseUtc(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value)->utc();
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function saveWithNodeTimestamp(\Illuminate\Database\Eloquent\Model $model, ?Carbon $incomingUtc): void
    {
        if ($this->nodeRole === 'cloud') {
            if ($incomingUtc !== null && $incomingUtc->gt(now()->utc())) {
                $localTs = $incomingUtc->copy()->timezone(config('app.timezone'));
                $model->timestamps = false;
                if (!$model->exists && !$model->created_at) {
                    $model->created_at = $localTs;
                }
                $model->updated_at = $localTs;
                $model->save();
                $model->timestamps = true;
                return;
            }

            $model->save();
            return;
        }

        if ($incomingUtc !== null) {
            $localTs = $incomingUtc->copy()->timezone(config('app.timezone'));
            $model->timestamps = false;
            if (!$model->exists && !$model->created_at) {
                $model->created_at = $localTs;
            }
            $model->updated_at = $localTs;
            $model->save();
            $model->timestamps = true;
            return;
        }

        $model->save();
    }

    protected function mapProductPayloadToAttributes(array $prodData, ?BagProduct $existing = null, ?array $formulaIdsByCode = null): array
    {
        $formulaId = $existing ? $existing->production_formula_id : null;
        if (array_key_exists('formula_code', $prodData)) {
            $fCode = trim((string) ($prodData['formula_code'] ?? ''));
            if ($fCode === '') {
                $formulaId = null;
            } elseif ($formulaIdsByCode !== null) {
                $formulaId = $formulaIdsByCode[$fCode] ?? null;
            } else {
                $formulaId = ProductionFormula::where('code', $fCode)->value('id');
            }
        } elseif (array_key_exists('production_formula_id', $prodData)) {
            $formulaId = $prodData['production_formula_id'] ? (int) $prodData['production_formula_id'] : null;
        }

        $nullableFloat = function (string $key) use ($prodData, $existing): ?float {
            if (array_key_exists($key, $prodData)) {
                return ($prodData[$key] !== null && $prodData[$key] !== '') ? (float) $prodData[$key] : null;
            }
            return ($existing && $existing->$key !== null) ? (float) $existing->$key : null;
        };

        $rawExistingRealWeight = $existing ? $existing->getRawOriginal('real_total_weight_kg') : null;

        return [
            'pos_product_id'              => array_key_exists('pos_product_id', $prodData)
                ? ($prodData['pos_product_id'] !== null && $prodData['pos_product_id'] !== '' ? (int) $prodData['pos_product_id'] : null)
                : ($existing?->pos_product_id),
            'name'                        => array_key_exists('name', $prodData)
                ? (string) $prodData['name']
                : ($existing ? (string) $existing->name : strtoupper(trim((string) $prodData['sku']))),
            'category'                    => array_key_exists('category', $prodData)
                ? $prodData['category']
                : ($existing ? $existing->category : 'General'),
            'material_type'               => array_key_exists('material_type', $prodData)
                ? $prodData['material_type']
                : ($existing ? $existing->material_type : 'Baja Densidad'),
            'production_formula_id'       => $formulaId,
            'sale_unit'                   => array_key_exists('sale_unit', $prodData)
                ? ((string) ($prodData['sale_unit'] ?: 'BULTO'))
                : ($existing ? (string) $existing->sale_unit : 'BULTO'),
            'millar_per_bulto'            => array_key_exists('millar_per_bulto', $prodData)
                ? (float) ($prodData['millar_per_bulto'] ?? 1)
                : ($existing ? (float) $existing->millar_per_bulto : 1.0),
            'width_inch'                  => $nullableFloat('width_inch'),
            'length_inch'                 => $nullableFloat('length_inch'),
            'gusset_cm'                   => $nullableFloat('gusset_cm'),
            'gauge_caliber'               => $nullableFloat('gauge_caliber'),
            'unit_weight_kg'              => array_key_exists('unit_weight_kg', $prodData)
                ? (float) ($prodData['unit_weight_kg'] ?? 0)
                : ($existing ? (float) $existing->unit_weight_kg : 0.0),
            'real_total_weight_kg'        => array_key_exists('real_total_weight_kg', $prodData)
                ? (float) ($prodData['real_total_weight_kg'] ?? 0)
                : ($rawExistingRealWeight !== null ? (float) $rawExistingRealWeight : 0.0),
            'margin_percentage'           => array_key_exists('margin_percentage', $prodData)
                ? (float) ($prodData['margin_percentage'] ?? 45.0)
                : ($existing ? (float) $existing->margin_percentage : 45.0),
            'cost'                        => array_key_exists('cost', $prodData)
                ? (float) ($prodData['cost'] ?? 0)
                : ($existing ? (float) $existing->cost : 0.0),
            'price'                       => array_key_exists('price', $prodData)
                ? (float) ($prodData['price'] ?? 0)
                : ($existing ? (float) $existing->price : 0.0),
            'price_tier_1'                => array_key_exists('price_tier_1', $prodData)
                ? (float) ($prodData['price_tier_1'] ?? 0)
                : ($existing ? (float) $existing->price_tier_1 : 0.0),
            'price_tier_2'                => array_key_exists('price_tier_2', $prodData)
                ? (float) ($prodData['price_tier_2'] ?? 0)
                : ($existing ? (float) $existing->price_tier_2 : 0.0),
            'price_tier_3'                => array_key_exists('price_tier_3', $prodData)
                ? (float) ($prodData['price_tier_3'] ?? 0)
                : ($existing ? (float) $existing->price_tier_3 : 0.0),
            'pos_reference_price'         => $nullableFloat('pos_reference_price'),
            'target_units_per_shift'      => array_key_exists('target_units_per_shift', $prodData)
                ? (int) ($prodData['target_units_per_shift'] ?? 5)
                : ($existing ? (int) $existing->target_units_per_shift : 5),
            'target_daily_profit'         => array_key_exists('target_daily_profit', $prodData)
                ? (float) ($prodData['target_daily_profit'] ?? 105.0)
                : ($existing ? (float) $existing->target_daily_profit : 105.0),
            'is_variable_quantity'        => array_key_exists('is_variable_quantity', $prodData)
                ? (bool) $prodData['is_variable_quantity']
                : ($existing ? (bool) $existing->is_variable_quantity : false),
            'is_composite_rolls'          => array_key_exists('is_composite_rolls', $prodData)
                ? (bool) $prodData['is_composite_rolls']
                : ($existing ? (bool) $existing->is_composite_rolls : false),
            'suggested_rolls_per_package' => array_key_exists('suggested_rolls_per_package', $prodData)
                ? (int) ($prodData['suggested_rolls_per_package'] ?? 9)
                : ($existing ? (int) ($existing->suggested_rolls_per_package ?? 9) : 9),
            'is_active'                   => array_key_exists('is_active', $prodData)
                ? (bool) $prodData['is_active']
                : ($existing ? (bool) $existing->is_active : true),
        ];
    }

    protected function productAttributesChanged(BagProduct $existing, array $attrs): bool
    {
        $floatKeys = [
            'millar_per_bulto', 'width_inch', 'length_inch', 'gusset_cm', 'gauge_caliber',
            'unit_weight_kg', 'real_total_weight_kg', 'margin_percentage', 'cost', 'price',
            'price_tier_1', 'price_tier_2', 'price_tier_3', 'pos_reference_price', 'target_daily_profit',
        ];
        $intKeys = ['production_formula_id', 'pos_product_id', 'target_units_per_shift', 'suggested_rolls_per_package'];
        $boolKeys = ['is_variable_quantity', 'is_composite_rolls', 'is_active'];

        foreach ($attrs as $key => $newVal) {
            $curVal = $key === 'real_total_weight_kg'
                ? $existing->getRawOriginal('real_total_weight_kg')
                : $existing->$key;

            if (in_array($key, $floatKeys, true)) {
                if (($curVal === null) !== ($newVal === null)) {
                    return true;
                }
                if ($curVal !== null && abs((float) $curVal - (float) $newVal) > 0.00005) {
                    return true;
                }
            } elseif (in_array($key, $intKeys, true)) {
                if (($curVal === null) !== ($newVal === null)) {
                    return true;
                }
                if ($curVal !== null && (int) $curVal !== (int) $newVal) {
                    return true;
                }
            } elseif (in_array($key, $boolKeys, true)) {
                if ((bool) $curVal !== (bool) $newVal) {
                    return true;
                }
            } elseif ($key === 'sku') {
                if (strtoupper(trim((string) ($curVal ?? ''))) !== strtoupper(trim((string) ($newVal ?? '')))) {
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

    protected function rawMaterialAttributesChanged(RawMaterial $existing, array $attrs): bool
    {
        $floatKeys = ['base_price', 'transport_cost', 'surcharge', 'final_price'];
        foreach ($attrs as $key => $newVal) {
            $curVal = $existing->$key;
            if (in_array($key, $floatKeys, true)) {
                if (abs((float) $curVal - (float) $newVal) > 0.00005) {
                    return true;
                }
            } elseif ($key === 'is_active') {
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

    protected function formulaItemsDiffer(ProductionFormula $formula, array $itemsPayload): bool
    {
        $currentVersion = $formula->currentVersion;
        if (!$currentVersion) {
            return true;
        }

        $currentMap = [];
        foreach ($currentVersion->items as $it) {
            $currentMap[(int) $it->raw_material_id] = [
                'qty'   => (float) $it->quantity_kg,
                'price' => (float) $it->price_applied,
                'mat_price' => (float) ($it->rawMaterial?->final_price ?? $it->price_applied),
            ];
        }

        $incomingMap = [];
        foreach ($itemsPayload as $it) {
            $id = (int) $it['raw_material_id'];
            $incomingMap[$id] = ($incomingMap[$id] ?? 0.0) + (float) $it['quantity_kg'];
        }

        if (count($currentMap) !== count($incomingMap)) {
            return true;
        }

        foreach ($incomingMap as $matId => $qty) {
            if (!isset($currentMap[$matId])) {
                return true;
            }
            if (abs($currentMap[$matId]['qty'] - $qty) > 0.0001) {
                return true;
            }
            if (abs($currentMap[$matId]['price'] - $currentMap[$matId]['mat_price']) > 0.0001) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @param  array<int, string>  $syncIds
     * @return array<string, \Illuminate\Database\Eloquent\Model>
     */
    protected function fetchModelsBySyncIdMap(string $modelClass, array $syncIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($syncIds, fn ($id) => is_string($id) && $id !== '')));
        if (empty($uniqueIds)) {
            return [];
        }

        $map = [];
        foreach (array_chunk($uniqueIds, 500) as $chunk) {
            foreach ($modelClass::whereIn('sync_id', $chunk)->get() as $model) {
                $map[(string) $model->sync_id] = $model;
            }
        }

        return $map;
    }

    protected function parseLocalTimestamp(?string $value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->timezone(config('app.timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function timestampsDiffer(?Carbon $curTs, mixed $newTs): bool
    {
        $newCarbon = $newTs instanceof Carbon ? $newTs : null;
        if (($curTs === null) !== ($newCarbon === null)) {
            return true;
        }
        if ($curTs !== null && $curTs->copy()->utc()->timestamp !== $newCarbon->copy()->utc()->timestamp) {
            return true;
        }

        return false;
    }

    protected function floatFieldsDiffer(\Illuminate\Database\Eloquent\Model $model, array $attrs, array $floatKeys, float $tolerance = 0.0001): bool
    {
        foreach ($floatKeys as $key) {
            if (!array_key_exists($key, $attrs)) {
                continue;
            }
            if (abs((float) ($model->$key ?? 0) - (float) $attrs[$key]) > $tolerance) {
                return true;
            }
        }

        return false;
    }

    protected function userAttributesChanged(User $existing, array $attrs): bool
    {
        if ((string) ($existing->name ?? '') !== (string) ($attrs['name'] ?? '')) {
            return true;
        }
        if ((string) ($existing->phone ?? '') !== (string) ($attrs['phone'] ?? '')) {
            return true;
        }
        if ((string) ($existing->profile ?? '') !== (string) ($attrs['profile'] ?? '')) {
            return true;
        }
        if (abs((float) ($existing->weekly_salary ?? 0) - (float) ($attrs['weekly_salary'] ?? 0)) > 0.00005) {
            return true;
        }
        if ((int) ($existing->work_days_per_week ?? 0) !== (int) ($attrs['work_days_per_week'] ?? 0)) {
            return true;
        }
        if ((bool) $existing->pay_partial_packages !== (bool) ($attrs['pay_partial_packages'] ?? false)) {
            return true;
        }
        if (array_key_exists('password', $attrs) && (string) ($existing->getRawOriginal('password') ?? '') !== (string) $attrs['password']) {
            return true;
        }
        if (array_key_exists('status', $attrs) && (string) ($existing->status ?? '') !== (string) $attrs['status']) {
            return true;
        }
        if (array_key_exists('role', $attrs) && (string) ($existing->role ?? '') !== (string) $attrs['role']) {
            return true;
        }

        return false;
    }

    protected function shiftAttributesChanged(BagShift $existing, array $attrs): bool
    {
        if (
            (int) $existing->user_id !== (int) $attrs['user_id']
            || (int) $existing->machine_id !== (int) $attrs['machine_id']
            || (string) ($existing->shift_type ?? '') !== (string) $attrs['shift_type']
            || (string) ($existing->status ?? '') !== (string) $attrs['status']
            || (string) ($existing->notes ?? '') !== (string) ($attrs['notes'] ?? '')
        ) {
            return true;
        }

        if ($this->timestampsDiffer($existing->start_time, $attrs['start_time'])) {
            return true;
        }
        if ($this->timestampsDiffer($existing->end_time, $attrs['end_time'])) {
            return true;
        }

        return $this->floatFieldsDiffer($existing, $attrs, ['total_packages', 'total_weight'], 0.0001);
    }

    protected function normalizeMetadataArray(mixed $value): array
    {
        if (!is_array($value) || empty($value)) {
            return [];
        }

        $normalize = function (array $arr) use (&$normalize): array {
            $isList = array_is_list($arr);
            foreach ($arr as $k => $v) {
                if (is_array($v)) {
                    $arr[$k] = $normalize($v);
                } elseif (is_float($v) || is_int($v)) {
                    $arr[$k] = (string) round((float) $v, 6);
                }
            }
            if (!$isList) {
                ksort($arr);
            }

            return $arr;
        };

        return $normalize($value);
    }

    protected function productionAttributesChanged(BagProduction $existing, array $attrs): bool
    {
        foreach (['bag_shift_id', 'product_id', 'machine_id', 'user_id'] as $intKey) {
            if ((int) $existing->$intKey !== (int) $attrs[$intKey]) {
                return true;
            }
        }

        $curForm = $existing->production_formula_id !== null ? (int) $existing->production_formula_id : null;
        $newForm = $attrs['production_formula_id'] !== null ? (int) $attrs['production_formula_id'] : null;
        if ($curForm !== $newForm) {
            return true;
        }

        foreach (['is_waste_record', 'is_printed', 'is_package_completed'] as $boolKey) {
            if ((bool) $existing->$boolKey !== (bool) $attrs[$boolKey]) {
                return true;
            }
        }

        foreach (['status', 'weight_quality_grade', 'qr_code'] as $strKey) {
            if ((string) ($existing->$strKey ?? '') !== (string) ($attrs[$strKey] ?? '')) {
                return true;
            }
        }

        if ($this->timestampsDiffer($existing->recorded_at, $attrs['recorded_at'])) {
            return true;
        }

        $floatKeys = [
            'quantity', 'weight', 'original_weight', 'waste_weight_kg',
            'weight_deviation_percent', 'completed_packages_count', 'fractional_units',
            'labor_earned_amount', 'labor_retained_amount',
        ];
        if ($this->floatFieldsDiffer($existing, $attrs, $floatKeys, 0.0001)) {
            return true;
        }

        if ($this->normalizeMetadataArray($existing->metadata) !== $this->normalizeMetadataArray($attrs['metadata'])) {
            return true;
        }

        return false;
    }

    protected function transferAttributesChanged(RawMaterialTransfer $existing, array $attrs): bool
    {
        if (
            (int) $existing->raw_material_id !== (int) $attrs['raw_material_id']
            || (string) ($existing->from_warehouse ?? '') !== (string) $attrs['from_warehouse']
            || (string) ($existing->to_warehouse ?? '') !== (string) $attrs['to_warehouse']
            || ($existing->transferred_by !== null ? (int) $existing->transferred_by : null) !== ($attrs['transferred_by'] !== null ? (int) $attrs['transferred_by'] : null)
            || (string) ($existing->notes ?? '') !== (string) ($attrs['notes'] ?? '')
        ) {
            return true;
        }

        if ($this->timestampsDiffer($existing->transferred_at, $attrs['transferred_at'])) {
            return true;
        }

        return $this->floatFieldsDiffer($existing, $attrs, ['sacos_transferred', 'weight_kg'], 0.0001);
    }

    protected function auditAttributesChanged(RawMaterialAudit $existing, array $attrs): bool
    {
        $curAuditDate = $existing->audit_date ? Carbon::parse($existing->audit_date)->format('Y-m-d') : null;
        $curStart = $existing->period_start ? Carbon::parse($existing->period_start)->format('Y-m-d') : null;
        $curEnd = $existing->period_end ? Carbon::parse($existing->period_end)->format('Y-m-d') : null;

        if (
            $curAuditDate !== (string) $attrs['audit_date']
            || $curStart !== (string) $attrs['period_start']
            || $curEnd !== (string) $attrs['period_end']
            || (string) ($existing->status ?? '') !== (string) $attrs['status']
            || ($existing->audited_by !== null ? (int) $existing->audited_by : null) !== ($attrs['audited_by'] !== null ? (int) $attrs['audited_by'] : null)
            || (string) ($existing->notes ?? '') !== (string) ($attrs['notes'] ?? '')
        ) {
            return true;
        }

        $floatKeys = [
            'initial_plant_kg', 'transferred_to_plant_kg', 'final_counted_plant_kg',
            'consumed_kg', 'good_production_kg', 'waste_purga_kg',
            'variance_kg', 'variance_percentage',
        ];

        return $this->floatFieldsDiffer($existing, $attrs, $floatKeys, 0.0001);
    }

    /**
     * Resuelve de forma segura el ID de usuario o genera uno por defecto para evitar fallas por FK
     */
    protected function resolveUserId(?string $email): int
    {
        $emailKey = strtolower(trim((string) ($email ?? '')));

        if ($this->importUserIdsByEmail !== null) {
            if ($emailKey !== '' && isset($this->importUserIdsByEmail[$emailKey])) {
                return $this->importUserIdsByEmail[$emailKey];
            }
            if ($this->importFallbackUserId !== null) {
                return $this->importFallbackUserId;
            }
            $fallback = User::first();
            if (!$fallback) {
                $fallback = User::create([
                    'name'     => 'Operario Fábrica',
                    'email'    => trim((string) ($email ?: 'operario@plasticosmyf.com')),
                    'password' => bcrypt('password123'),
                ]);
            }
            $fbKey = strtolower(trim((string) $fallback->email));
            if ($fbKey !== '') {
                $this->importUserIdsByEmail[$fbKey] = (int) $fallback->id;
            }
            $this->importFallbackUserId = (int) $fallback->id;
            return $this->importFallbackUserId;
        }

        if ($emailKey !== '') {
            $user = User::where('email', trim((string) $email))->first();
            if ($user) {
                return $user->id;
            }
        }

        $fallback = User::first();
        if (!$fallback) {
            $fallback = User::create([
                'name'     => 'Operario Fábrica',
                'email'    => $email ?: 'operario@plasticosmyf.com',
                'password' => bcrypt('password123'),
            ]);
        }

        return $fallback->id;
    }

    /**
     * Resuelve de forma segura el ID de máquina o crea una máquina estándar para evitar null pointer
     */
    protected function resolveMachineId(?string $code): int
    {
        $codeStr = trim((string) ($code ?? ''));

        if ($this->importMachineIdsByCode !== null) {
            if ($codeStr !== '') {
                if (isset($this->importMachineIdsByCode[$codeStr])) {
                    return $this->importMachineIdsByCode[$codeStr];
                }
                $machine = BagMachine::create([
                    'name'      => 'Máquina ' . $codeStr,
                    'code'      => $codeStr,
                    'type'      => 'selladora',
                    'is_active' => true,
                ]);
                $this->importMachineIdsByCode[$codeStr] = (int) $machine->id;
                $this->importFallbackMachineId ??= (int) $machine->id;
                return (int) $machine->id;
            }
            if ($this->importFallbackMachineId !== null) {
                return $this->importFallbackMachineId;
            }
            $fallback = BagMachine::first() ?: BagMachine::create([
                'name'      => 'Máquina M01',
                'code'      => 'M01',
                'type'      => 'selladora',
                'is_active' => true,
            ]);
            $this->importMachineIdsByCode[$fallback->code] = (int) $fallback->id;
            $this->importFallbackMachineId = (int) $fallback->id;
            return $this->importFallbackMachineId;
        }

        if ($codeStr !== '') {
            $machine = BagMachine::where('code', $codeStr)->first();
            if (!$machine) {
                $machine = BagMachine::create([
                    'name'      => 'Máquina ' . $codeStr,
                    'code'      => $codeStr,
                    'type'      => 'selladora',
                    'is_active' => true,
                ]);
            }
            return $machine->id;
        }

        $fallback = BagMachine::first();
        if (!$fallback) {
            $fallback = BagMachine::create([
                'name'      => 'Máquina M01',
                'code'      => 'M01',
                'type'      => 'selladora',
                'is_active' => true,
            ]);
        }

        return $fallback->id;
    }

    /**
     * Resuelve de forma segura el ID de producto o crea un SKU genérico
     */
    protected function resolveProductId(?string $sku): int
    {
        $upperSku = strtoupper(trim((string) ($sku ?? '')));

        if ($this->importProductIdsBySku !== null) {
            if ($upperSku !== '' && isset($this->importProductIdsBySku[$upperSku])) {
                return $this->importProductIdsBySku[$upperSku];
            }
            if ($this->importFallbackProductId !== null) {
                return $this->importFallbackProductId;
            }
            $fallback = BagProduct::first() ?: BagProduct::create([
                'sku'              => $upperSku ?: 'PROD-GEN',
                'name'             => 'Bolsa Estándar',
                'category'         => 'General',
                'material_type'    => 'Baja Densidad',
                'width_inch'       => 10,
                'length_inch'      => 15,
                'gauge_caliber'    => 1,
                'unit_weight_kg'   => 0.01,
                'millar_per_bulto' => 1,
                'price'            => 1,
                'cost'             => 0.5,
                'is_active'        => true,
            ]);
            $fbSku = strtoupper(trim((string) $fallback->sku));
            if ($fbSku !== '') {
                $this->importProductIdsBySku[$fbSku] = (int) $fallback->id;
            }
            $this->importFallbackProductId = (int) $fallback->id;
            return $this->importFallbackProductId;
        }

        if ($upperSku !== '') {
            $product = BagProduct::where('sku', $upperSku)->first();
            if ($product) {
                return $product->id;
            }
        }

        $fallback = BagProduct::first();
        if (!$fallback) {
            $fallback = BagProduct::create([
                'sku'                    => $upperSku ?: 'PROD-GEN',
                'name'                   => 'Bolsa Estándar',
                'category'               => 'General',
                'material_type'          => 'Baja Densidad',
                'width_inch'             => 10,
                'length_inch'            => 15,
                'gauge_caliber'          => 1,
                'unit_weight_kg'         => 0.01,
                'millar_per_bulto'       => 1,
                'price'                  => 1,
                'cost'                   => 0.5,
                'is_active'              => true,
            ]);
        }

        return $fallback->id;
    }
}
