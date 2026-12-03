<?php

namespace App\Http\Controllers;

use App\Models\BagCostSetting;
use App\Models\BagLabelPrint;
use App\Models\BagMachine;
use App\Models\BagMachineIncident;
use App\Models\BagProduct;
use App\Models\BagProduction;
use App\Models\BagShift;
use App\Models\CloudSyncDeletion;
use App\Models\FormulaVersion;
use App\Models\ProductionFormula;
use App\Models\RawMaterial;
use App\Models\RawMaterialAudit;
use App\Models\RawMaterialPriceHistory;
use App\Models\RawMaterialStock;
use App\Models\RawMaterialTransfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use App\Services\CloudSyncService;
use App\Services\DatabaseBackupService;
use App\Services\UpdateService;

class BagFactoryWebController extends Controller
{
    // ==================== AUTENTICACIÓN ====================
    public function showLogin()
    {
        if (Auth::check()) {
            if (Auth::user()?->isOperator()) {
                return redirect()->route('operator.station');
            }
            return redirect()->route('dashboard');
        }
        return view('login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();
            if (Auth::user()?->isOperator()) {
                return redirect()->route('operator.station');
            }
            return redirect()->route('dashboard');
        }

        return back()->withErrors([
            'email' => 'Las credenciales no coinciden con nuestros registros.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/');
    }

    protected function authorizeAdminOrSupervisor(): void
    {
        if (Auth::check() && Auth::user()->isOperator()) {
            abort(403, 'Acceso denegado: este módulo está reservado para supervisión y administración.');
        }
    }

    // ==================== DASHBOARD & RENDIMIENTO EN VIVO ====================
    public function dashboard(Request $request)
    {
        if (Auth::user()?->isOperator()) {
            return redirect()->route('operator.station');
        }

        $period = $request->get('period', 'today');
        $settings = BagCostSetting::getSettings();

        // Determinar Rango de Fechas según el Período
        if ($period === 'week') {
            $startDate = Carbon::now()->startOfWeek();
            $endDate = Carbon::now()->endOfWeek();
            $daysCount = 7;
            $periodLabel = 'Esta Semana';
            $targetTitle = 'Meta Utilidad Semanal';
        } elseif ($period === 'month') {
            $startDate = Carbon::now()->startOfMonth();
            $endDate = Carbon::now()->endOfMonth();
            $daysCount = (int)Carbon::now()->daysInMonth;
            $periodLabel = 'Este Mes (' . Carbon::now()->locale('es')->isoFormat('MMMM YYYY') . ')';
            $targetTitle = 'Meta Utilidad Mensual';
        } elseif ($period === 'custom' && $request->filled('start_date') && $request->filled('end_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $daysCount = max(1, (int)$startDate->diffInDays($endDate) + 1);
            $periodLabel = 'Rango: ' . $startDate->format('d/m/Y') . ' al ' . $endDate->format('d/m/Y');
            $targetTitle = "Meta del Período ($daysCount Días)";
        } else {
            $period = 'today';
            $startDate = Carbon::today()->startOfDay();
            $endDate = Carbon::today()->endOfDay();
            $daysCount = 1;
            $periodLabel = 'Hoy (' . Carbon::today()->format('d/m/Y') . ')';
            $targetTitle = 'Meta Utilidad Diaria';
        }

        $machineId = $request->get('machine_id');

        // Base Queries filtered by machine if requested
        $prodQuery = BagProduction::whereDate('recorded_at', '>=', $startDate)->whereDate('recorded_at', '<=', $endDate);
        if ($machineId) {
            $prodQuery->whereHas('shift', function ($q) use ($machineId) {
                $q->where('machine_id', $machineId);
            });
        }

        $shiftCountQuery = BagShift::whereDate('created_at', '>=', $startDate)->whereDate('created_at', '<=', $endDate);
        if ($machineId) {
            $shiftCountQuery->where('machine_id', $machineId);
        }

        // 1. Estadísticas Generales del Período
        $stats = [
            'today_kg'        => (float)(clone $prodQuery)->sum('weight'),
            'today_packages'  => (float)(clone $prodQuery)->sum('quantity'),
            'pending_review'  => BagProduction::where('status', 'pending_review')->count(),
            'approved_ready'  => BagProduction::where('status', 'approved')->whereNull('lifted_at')->count(),
            'active_shifts'   => (int)(clone $shiftCountQuery)->count(),
            'total_operators' => (\Illuminate\Support\Facades\Schema::hasColumn('users', 'role')
                ? User::where('role', 'like', '%operario%')->orWhere('role', 'like', '%operator%')->count()
                : (\Illuminate\Support\Facades\Schema::hasColumn('users', 'profile')
                    ? User::where('profile', 'like', '%operario%')->orWhere('profile', 'like', '%operator%')->count()
                    : User::count())) ?: User::count(),
        ];

        // 2. Turnos de la Jornada / Período
        $shiftQuery = BagShift::with(['user', 'machine', 'productions.user', 'productions.product.formula.currentVersion'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);

        if ($period === 'today') {
            $shiftQuery->orWhere('status', 'open');
        }

        if ($machineId) {
            $shiftQuery->where('machine_id', $machineId);
        }

        $activeShiftsList = $shiftQuery->orderBy('start_time', 'desc')->get();

        foreach ($activeShiftsList as $s) {
            $s->recalculateFinancials();
        }

        // 3. Balance Financiero & Meta Global de Producción de la Fábrica
        $todayIncome = (float)$activeShiftsList->sum('total_income');
        $todayCost = (float)$activeShiftsList->sum('total_production_cost');
        $todayFixedCost = (float)$activeShiftsList->sum('fixed_operational_cost');
        $todayRawCost = max(0, $todayCost - $todayFixedCost);
        $todayNetProfit = $todayIncome - $todayCost;
        $todayMarginPercent = $todayIncome > 0 ? round(($todayNetProfit / $todayIncome) * 100.0, 2) : 0.0;
        
        $dailyTarget = (float)$settings->daily_profit_target * $daysCount;
        $targetProfitPercent = $dailyTarget > 0 ? round(($todayNetProfit / $dailyTarget) * 100.0, 1) : 0.0;

        // Metas de Producción Global de la Fábrica (Suma de cuotas de todos los turnos abiertos/activos en el período)
        $factoryTargetPackages = (float)$activeShiftsList->sum('target_packages');
        $factoryRealPackages = (float)$activeShiftsList->sum('total_packages');
        $factoryRealWeight = (float)$activeShiftsList->sum('total_weight');
        
        $factoryTargetProgressPercent = $factoryTargetPackages > 0 
            ? round(($factoryRealPackages / $factoryTargetPackages) * 100.0, 1) 
            : 0.0;
            
        $activeOperatorsCount = $activeShiftsList->count();
        $metOperatorsCount = $activeShiftsList->filter(function($s) {
            $t = (float)($s->target_packages > 0 ? $s->target_packages : 5.0);
            return (float)$s->total_packages >= $t;
        })->count();
        $isFactoryTargetMet = $factoryTargetPackages > 0 && ($factoryRealPackages >= $factoryTargetPackages);

        // Métricas de Jornada Global y Tiempos de Planta
        $hasOpenShifts = $activeShiftsList->contains('status', 'open');
        $earliestStart = $activeShiftsList->min('start_time');
        $latestEnd = $activeShiftsList->max('end_time');

        $plantStatus = $activeShiftsList->isEmpty() 
            ? 'idle' 
            : ($hasOpenShifts ? 'open' : 'closed');

        $plantStatusLabel = match($plantStatus) {
            'open'   => '🟢 Planta en Operación',
            'closed' => '⚪ Jornada Concluida',
            default  => '⏸️ Sin Turnos Activos',
        };

        $plantOperationMinutes = 0;
        if ($earliestStart) {
            $effectiveEnd = $hasOpenShifts ? now() : ($latestEnd ?: now());
            $plantOperationMinutes = max(0, (int)$earliestStart->diffInMinutes($effectiveEnd));
        }
        $plantOpHours = intdiv($plantOperationMinutes, 60);
        $plantOpMins = $plantOperationMinutes % 60;
        $plantOperationHuman = sprintf('%dh %02dm', $plantOpHours, $plantOpMins) . ($hasOpenShifts ? ' (En curso)' : '');

        $totalManMinutes = 0;
        foreach ($activeShiftsList as $s) {
            $sStart = $s->start_time;
            if ($sStart) {
                $sEnd = $s->end_time ?: now();
                $totalManMinutes += max(0, (int)$sStart->diffInMinutes($sEnd));
            }
        }
        $manHours = intdiv($totalManMinutes, 60);
        $manMins = $totalManMinutes % 60;
        $plantManHoursHuman = sprintf('%dh %02dm', $manHours, $manMins);

        $plantScheduleWindow = $earliestStart 
            ? ($earliestStart->format('h:i A') . ' - ' . ($hasOpenShifts ? 'En Vivo' : ($latestEnd ? $latestEnd->format('h:i A') : 'Cerrado')))
            : 'Sin actividad';

        $financials = [
            'today_income'                    => $todayIncome,
            'today_cost'                      => $todayCost,
            'today_fixed_cost'                => $todayFixedCost,
            'today_raw_cost'                  => $todayRawCost,
            'today_net_profit'                => $todayNetProfit,
            'today_margin_percent'            => $todayMarginPercent,
            'daily_target'                    => $dailyTarget,
            'target_profit_percent'           => max(0, $targetProfitPercent),
            'target_title'                    => $targetTitle,
            'period'                          => $period,
            'period_label'                    => $periodLabel,
            'days_count'                      => $daysCount,
            'start_date'                      => $startDate->format('Y-m-d'),
            'end_date'                        => $endDate->format('Y-m-d'),
            'machine_id'                      => $machineId,
            // Métricas de Producción Global de Planta
            'factory_target_packages'         => $factoryTargetPackages,
            'factory_real_packages'           => $factoryRealPackages,
            'factory_real_weight'             => $factoryRealWeight,
            'factory_target_progress_percent' => $factoryTargetProgressPercent,
            'is_factory_target_met'           => $isFactoryTargetMet,
            'active_operators_count'          => $activeOperatorsCount,
            'met_operators_count'             => $metOperatorsCount,
            // Métricas de Horarios y Horas-Hombre
            'plant_status'                    => $plantStatus,
            'plant_status_label'              => $plantStatusLabel,
            'plant_schedule_window'           => $plantScheduleWindow,
            'plant_operation_human'           => $plantOperationHuman,
            'plant_operation_hours'           => round($plantOperationMinutes / 60.0, 2),
            'plant_man_hours_human'           => $plantManHoursHuman,
            'plant_man_hours'                 => round($totalManMinutes / 60.0, 2),
        ];

        // Métricas específicas de Máquinas
        $allMachines = BagMachine::where('is_active', true)->orderBy('name')->get();
        $selectedMachine = $machineId ? BagMachine::find($machineId) : null;
        $machineStats = null;

        if ($selectedMachine) {
            $machineShifts = $activeShiftsList;
            $machineHours = 0.0;
            foreach ($machineShifts as $ms) {
                $start = $ms->start_time;
                $end = $ms->end_time ?: now();
                if ($start) {
                    $machineHours += round($start->diffInMinutes($end) / 60.0, 1);
                }
            }
            $targetPacksSum = (float)$machineShifts->sum('target_packages');
            $realPacksSum = (float)$machineShifts->sum('total_packages');
            $efficiency = $targetPacksSum > 0 ? round(($realPacksSum / $targetPacksSum) * 100, 1) : 0.0;

            $machineStats = [
                'machine'         => $selectedMachine,
                'total_kg'        => (float)$stats['today_kg'],
                'total_packages'  => (float)$stats['today_packages'],
                'estimated_hours' => $machineHours,
                'efficiency'      => $efficiency,
                'shifts_count'    => $machineShifts->count(),
            ];
        }

        $allProducts = BagProduct::where('is_active', true)->orderBy('name')->get();
        $allUsers = User::orderBy('name')->get();

        return view('dashboard', compact('stats', 'activeShiftsList', 'financials', 'allProducts', 'allUsers', 'settings', 'allMachines', 'selectedMachine', 'machineStats'));
    }

    public function dashboardLiveData(Request $request)
    {
        $period = $request->get('period', 'today');
        $settings = BagCostSetting::getSettings();

        // Determinar Rango de Fechas según el Período
        if ($period === 'week') {
            $startDate = Carbon::now()->startOfWeek();
            $endDate = Carbon::now()->endOfWeek();
            $daysCount = 7;
            $periodLabel = 'Esta Semana';
            $targetTitle = 'Meta Utilidad Semanal';
        } elseif ($period === 'month') {
            $startDate = Carbon::now()->startOfMonth();
            $endDate = Carbon::now()->endOfMonth();
            $daysCount = (int)Carbon::now()->daysInMonth;
            $periodLabel = 'Este Mes (' . Carbon::now()->locale('es')->isoFormat('MMMM YYYY') . ')';
            $targetTitle = 'Meta Utilidad Mensual';
        } elseif ($period === 'custom' && $request->filled('start_date') && $request->filled('end_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $daysCount = max(1, (int)$startDate->diffInDays($endDate) + 1);
            $periodLabel = 'Rango: ' . $startDate->format('d/m/Y') . ' al ' . $endDate->format('d/m/Y');
            $targetTitle = "Meta del Período ($daysCount Días)";
        } else {
            $period = 'today';
            $startDate = Carbon::today()->startOfDay();
            $endDate = Carbon::today()->endOfDay();
            $daysCount = 1;
            $periodLabel = 'Hoy (' . Carbon::today()->format('d/m/Y') . ')';
            $targetTitle = 'Meta Utilidad Diaria';
        }

        $machineId = $request->get('machine_id');

        $prodQuery = BagProduction::whereDate('recorded_at', '>=', $startDate)->whereDate('recorded_at', '<=', $endDate);
        if ($machineId) {
            $prodQuery->whereHas('shift', function ($q) use ($machineId) {
                $q->where('machine_id', $machineId);
            });
        }

        $latestProductionId = (int)(BagProduction::max('id') ?? 0);
        $pendingReviewCount = BagProduction::where('status', 'pending_review')->count();

        // 2. Turnos de la Jornada / Período
        $shiftQuery = BagShift::with(['user', 'machine', 'productions.user', 'productions.product.formula.currentVersion'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);

        if ($period === 'today') {
            $shiftQuery->orWhere('status', 'open');
        }

        if ($machineId) {
            $shiftQuery->where('machine_id', $machineId);
        }

        $activeShiftsList = $shiftQuery->orderBy('start_time', 'desc')->get();

        foreach ($activeShiftsList as $s) {
            $s->recalculateFinancials();
        }

        // 3. Balance Financiero & Meta Global de Producción de la Fábrica
        $todayIncome = (float)$activeShiftsList->sum('total_income');
        $todayCost = (float)$activeShiftsList->sum('total_production_cost');
        $todayFixedCost = (float)$activeShiftsList->sum('fixed_operational_cost');
        $todayRawCost = max(0, $todayCost - $todayFixedCost);
        $todayNetProfit = $todayIncome - $todayCost;
        $todayMarginPercent = $todayIncome > 0 ? round(($todayNetProfit / $todayIncome) * 100.0, 2) : 0.0;
        
        $dailyTarget = (float)$settings->daily_profit_target * $daysCount;
        $targetProfitPercent = $dailyTarget > 0 ? round(($todayNetProfit / $dailyTarget) * 100.0, 1) : 0.0;

        $factoryTargetPackages = (float)$activeShiftsList->sum('target_packages');
        $factoryRealPackages = (float)$activeShiftsList->sum('total_packages');
        $factoryRealWeight = (float)$activeShiftsList->sum('total_weight');
        
        $factoryTargetProgressPercent = $factoryTargetPackages > 0 
            ? round(($factoryRealPackages / $factoryTargetPackages) * 100.0, 1) 
            : 0.0;
            
        $activeOperatorsCount = $activeShiftsList->count();
        $metOperatorsCount = $activeShiftsList->filter(function($s) {
            $t = (float)($s->target_packages > 0 ? $s->target_packages : 5.0);
            return (float)$s->total_packages >= $t;
        })->count();
        $isFactoryTargetMet = $factoryTargetPackages > 0 && ($factoryRealPackages >= $factoryTargetPackages);

        // Métricas de Jornada Global y Tiempos de Planta
        $hasOpenShifts = $activeShiftsList->contains('status', 'open');
        $earliestStart = $activeShiftsList->min('start_time');
        $latestEnd = $activeShiftsList->max('end_time');

        $plantStatus = $activeShiftsList->isEmpty() 
            ? 'idle' 
            : ($hasOpenShifts ? 'open' : 'closed');

        $plantStatusLabel = match($plantStatus) {
            'open'   => '🟢 Planta en Operación',
            'closed' => '⚪ Jornada Concluida',
            default  => '⏸️ Sin Turnos Activos',
        };

        $plantOperationMinutes = 0;
        if ($earliestStart) {
            $effectiveEnd = $hasOpenShifts ? now() : ($latestEnd ?: now());
            $plantOperationMinutes = max(0, (int)$earliestStart->diffInMinutes($effectiveEnd));
        }
        $plantOpHours = intdiv($plantOperationMinutes, 60);
        $plantOpMins = $plantOperationMinutes % 60;
        $plantOperationHuman = sprintf('%dh %02dm', $plantOpHours, $plantOpMins) . ($hasOpenShifts ? ' (En curso)' : '');

        $totalManMinutes = 0;
        foreach ($activeShiftsList as $s) {
            $sStart = $s->start_time;
            if ($sStart) {
                $sEnd = $s->end_time ?: now();
                $totalManMinutes += max(0, (int)$sStart->diffInMinutes($sEnd));
            }
        }
        $manHours = intdiv($totalManMinutes, 60);
        $manMins = $totalManMinutes % 60;
        $plantManHoursHuman = sprintf('%dh %02dm', $manHours, $manMins);

        $plantScheduleWindow = $earliestStart 
            ? ($earliestStart->format('h:i A') . ' - ' . ($hasOpenShifts ? 'En Vivo' : ($latestEnd ? $latestEnd->format('h:i A') : 'Cerrado')))
            : 'Sin actividad';

        $shiftsFormatted = $activeShiftsList->map(function ($shift) {
            $target = (float)($shift->target_packages > 0 ? $shift->target_packages : 5.0);
            $actual = (float)$shift->total_packages;
            $pct = $target > 0 ? round(($actual / $target) * 100.0, 1) : 100.0;
            $isMet = $actual >= $target;
            $net = (float)$shift->net_profit;

            return [
                'id'                    => $shift->id,
                'user_name'             => $shift->effective_user->name ?? $shift->user->name ?? 'Operario',
                'machine_name'          => $shift->machine?->name,
                'machine_code'          => $shift->machine?->code,
                'shift_type'            => $shift->shift_type,
                'status'                => $shift->status,
                'start_time_human'      => $shift->start_time_human,
                'end_time_human'        => $shift->end_time_human,
                'duration_human'        => $shift->duration_human,
                'target_packages'       => $target,
                'total_packages'        => $actual,
                'total_weight'          => (float)$shift->total_weight,
                'completion_percent'    => $pct,
                'is_met'                => $isMet,
                'remaining_units'       => max(0, (int)($target - $actual)),
                'net_profit'            => $net,
                'profit_margin_percent' => $shift->profit_margin_percent ?? 0,
            ];
        });

        return response()->json([
            'success'              => true,
            'timestamp'            => now()->toIso8601String(),
            'latest_production_id' => $latestProductionId,
            'pending_review'       => $pendingReviewCount,
            'financials'           => [
                'today_income'                    => $todayIncome,
                'today_income_formatted'          => number_format($todayIncome, 2),
                'today_cost'                      => $todayCost,
                'today_cost_formatted'            => number_format($todayCost, 2),
                'today_fixed_cost'                => $todayFixedCost,
                'today_fixed_cost_formatted'      => number_format($todayFixedCost, 2),
                'today_raw_cost'                  => $todayRawCost,
                'today_raw_cost_formatted'        => number_format($todayRawCost, 2),
                'today_net_profit'                => $todayNetProfit,
                'today_net_profit_formatted'      => number_format($todayNetProfit, 2),
                'today_margin_percent'            => $todayMarginPercent,
                'daily_target'                    => $dailyTarget,
                'daily_target_formatted'          => number_format($dailyTarget, 0),
                'target_profit_percent'           => $targetProfitPercent,
                'factory_target_packages'         => $factoryTargetPackages,
                'factory_real_packages'           => $factoryRealPackages,
                'factory_real_weight'             => $factoryRealWeight,
                'factory_real_weight_formatted'   => number_format($factoryRealWeight, 2),
                'factory_target_progress_percent' => $factoryTargetProgressPercent,
                'is_factory_target_met'           => $isFactoryTargetMet,
                'active_operators_count'          => $activeOperatorsCount,
                'met_operators_count'             => $metOperatorsCount,
                // Horas y Estado de Planta
                'plant_status'                    => $plantStatus,
                'plant_status_label'              => $plantStatusLabel,
                'plant_schedule_window'           => $plantScheduleWindow,
                'plant_operation_human'           => $plantOperationHuman,
                'plant_operation_hours'           => round($plantOperationMinutes / 60.0, 2),
                'plant_man_hours_human'           => $plantManHoursHuman,
                'plant_man_hours'                 => round($totalManMinutes / 60.0, 2),
            ],
            'shifts'               => $shiftsFormatted,
        ]);
    }

    // ==================== MATERIAS PRIMAS & HISTORIAL DE PRECIOS ====================
    public function rawMaterialsIndex()
    {
        $this->authorizeAdminOrSupervisor();
        $materials = RawMaterial::with(['priceHistories.creator'])->orderBy('name')->get();
        return view('raw_materials.index', compact('materials'));
    }

    public function rawMaterialsStore(Request $request)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede crear materias primas.');
        }

        $request->validate([
            'name'           => 'required|string|max:255',
            'code'           => 'required|string|max:50|unique:raw_materials,code',
            'base_price'     => 'required|numeric|min:0',
            'transport_cost' => 'required|numeric|min:0',
            'surcharge'      => 'required|numeric|min:0',
        ]);

        $finalPrice = RawMaterial::calculateFinalPrice(
            (float)$request->base_price,
            (float)$request->transport_cost,
            (float)$request->surcharge
        );

        $mat = RawMaterial::create([
            'name'           => $request->name,
            'code'           => strtoupper($request->code),
            'description'    => $request->description,
            'base_price'     => $request->base_price,
            'transport_cost' => $request->transport_cost,
            'surcharge'      => $request->surcharge,
            'final_price'    => $finalPrice,
            'is_active'      => true,
        ]);

        RawMaterialPriceHistory::create([
            'raw_material_id' => $mat->id,
            'base_price'      => $request->base_price,
            'transport_cost'  => $request->transport_cost,
            'surcharge'       => $request->surcharge,
            'final_price'     => $finalPrice,
            'valid_from'      => now(),
            'valid_to'        => null,
            'created_by'      => Auth::id(),
            'notes'           => 'Precio inicial de registro',
        ]);

        return back()->with('status', "Materia prima '{$mat->name}' registrada con precio final de \${$finalPrice}/Kg.");
    }

    public function rawMaterialsUpdatePrice(Request $request, $id)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede actualizar precios de materia prima.');
        }

        $mat = RawMaterial::findOrFail($id);

        $request->validate([
            'base_price'     => 'required|numeric|min:0',
            'transport_cost' => 'required|numeric|min:0',
            'surcharge'      => 'required|numeric|min:0',
            'notes'          => 'required|string|min:3',
        ]);

        $history = $mat->updatePrice(
            (float)$request->base_price,
            (float)$request->transport_cost,
            (float)$request->surcharge,
            Auth::id(),
            $request->notes
        );

        // Recalcular fórmulas activas que usen este material
        $formulas = ProductionFormula::with(['currentVersion.items'])->get();
        foreach ($formulas as $f) {
            $currVer = $f->currentVersion;
            if ($currVer) {
                $hasMat = $currVer->items->contains('raw_material_id', $mat->id);
                if ($hasMat) {
                    $newItems = [];
                    foreach ($currVer->items as $it) {
                        $newItems[] = [
                            'raw_material_id' => $it->raw_material_id,
                            'quantity_kg'     => (float)$it->quantity_kg,
                        ];
                    }
                    $f->createNewVersion($newItems, Auth::id(), "Actualización automática por cambio de precio en {$mat->name}");
                }
            }
        }

        // Recalcular catálogo de productos
        $products = BagProduct::all();
        foreach ($products as $p) {
            $p->recalculateAndSavePrices();
        }

        return back()->with('status', "Precio de '{$mat->name}' actualizado a \${$history->final_price}/Kg. Se generó nueva versión de las fórmulas asociadas e histórico inmutable.");
    }

    // ==================== INVENTARIO DE DOS DEPÓSITOS & BALANCE SEMANAL ====================
    public function rawMaterialsInventoryIndex()
    {
        $this->authorizeAdminOrSupervisor();
        $materials = RawMaterial::where('is_active', true)->orderBy('name')->get();

        // Cargar stocks de ambos almacenes
        $stocks = RawMaterialStock::with('rawMaterial')->get();
        $principalStocks = $stocks->where('warehouse_type', 'principal')->keyBy('raw_material_id');
        $plantaStocks = $stocks->where('warehouse_type', 'planta')->keyBy('raw_material_id');

        $transfers = RawMaterialTransfer::with(['rawMaterial', 'transferredByUser', 'receivedByUser'])
            ->latest('transferred_at')
            ->take(30)
            ->get();

        return view('raw_materials.inventory', compact('materials', 'principalStocks', 'plantaStocks', 'transfers'));
    }

    public function rawMaterialsStockInit(Request $request)
    {
        $this->authorizeAdminOrSupervisor();
        $request->validate([
            'raw_material_id' => 'required|exists:raw_materials,id',
            'warehouse_type'  => 'required|in:principal,planta',
            'sacos_count'     => 'required|numeric|min:0',
            'kg_per_saco'     => 'nullable|numeric|min:1',
        ]);

        $kgPerSaco = (float)($request->kg_per_saco ?: 25.0);
        $sacos = (float)$request->sacos_count;
        $totalKg = round($sacos * $kgPerSaco, 4);

        $stock = RawMaterialStock::updateOrCreate(
            ['raw_material_id' => $request->raw_material_id, 'warehouse_type' => $request->warehouse_type],
            ['sacos_count' => $sacos, 'total_kg' => $totalKg]
        );

        $whName = $request->warehouse_type === 'principal' ? 'Almacén Principal' : 'Planta (Pie de Tolva)';
        return back()->with('status', "Stock actualizado en {$whName}: {$sacos} sacos ({$totalKg} Kg).");
    }

    public function rawMaterialsTransferStore(Request $request)
    {
        $this->authorizeAdminOrSupervisor();
        $request->validate([
            'raw_material_id'   => 'required|exists:raw_materials,id',
            'sacos_transferred' => 'required|numeric|min:0.1',
            'kg_per_saco'       => 'nullable|numeric|min:1',
            'notes'             => 'nullable|string',
        ]);

        $kgPerSaco = (float)($request->kg_per_saco ?: 25.0);
        $sacos = (float)$request->sacos_transferred;
        $weightKg = round($sacos * $kgPerSaco, 4);

        // Descontar del Almacén Principal
        $stockPrincipal = RawMaterialStock::getOrCreate($request->raw_material_id, 'principal');
        if ($stockPrincipal->sacos_count < $sacos) {
            return back()->with('error', "Stock insuficiente en Almacén Principal (Disponible: {$stockPrincipal->sacos_count} sacos).");
        }

        $stockPrincipal->decrement('sacos_count', $sacos);
        $stockPrincipal->decrement('total_kg', $weightKg);

        // Aumentar en Depósito de Planta (Pie de tolva)
        $stockPlanta = RawMaterialStock::getOrCreate($request->raw_material_id, 'planta');
        $stockPlanta->increment('sacos_count', $sacos);
        $stockPlanta->increment('total_kg', $weightKg);

        // Registrar trazabilidad de la transferencia
        RawMaterialTransfer::create([
            'raw_material_id'   => $request->raw_material_id,
            'from_warehouse'    => 'principal',
            'to_warehouse'      => 'planta',
            'sacos_transferred' => $sacos,
            'weight_kg'         => $weightKg,
            'transferred_by'    => Auth::id(),
            'transferred_at'    => now(),
            'notes'             => $request->notes,
        ]);

        $mat = RawMaterial::find($request->raw_material_id);
        return back()->with('status', "Transferencia de {$sacos} sacos ({$weightKg} Kg de {$mat->name}) a Planta registrada correctamente.");
    }

    public function rawMaterialsAuditIndex(Request $request)
    {
        $this->authorizeAdminOrSupervisor();

        $startDate = $request->filled('start_date') ? Carbon::parse($request->start_date)->startOfDay() : now()->subDays(6)->startOfDay();
        $endDate = $request->filled('end_date') ? Carbon::parse($request->end_date)->endOfDay() : now()->endOfDay();

        // 1. Kilos transferidos a planta en la semana
        $transferredToPlantKg = (float)RawMaterialTransfer::whereBetween('transferred_at', [$startDate, $endDate])
            ->sum('weight_kg');

        // 2. Producción conforme de bobinas en el período
        $goodProductionKg = (float)BagProduction::whereBetween('recorded_at', [$startDate, $endDate])
            ->where('is_waste_record', false)
            ->sum('weight');

        // 3. Merma de calibración / purga en el período
        $wastePurgaKg = (float)BagProduction::whereBetween('recorded_at', [$startDate, $endDate])
            ->sum('waste_weight_kg');

        // 4. Stock actual estimado en planta
        $currentPlantKg = (float)RawMaterialStock::where('warehouse_type', 'planta')->sum('total_kg');

        // 5. Determinar el Stock Inicial en Planta
        // Si hay un arqueo previo cerrado, tomamos lo que quedó físicamente en ese arqueo
        $lastAudit = RawMaterialAudit::where('audit_date', '<=', $startDate->format('Y-m-d'))
            ->orWhere('created_at', '<=', $startDate)
            ->latest('audit_date')
            ->first();
        if (!$lastAudit) {
            $lastAudit = RawMaterialAudit::latest('audit_date')->first();
        }

        if ($lastAudit) {
            $initialPlantKg = (float)$lastAudit->final_counted_plant_kg;
        } else {
            // Primera vez: stock actual en tolva + lo consumido en bobinas/merma - lo transferido en la semana
            $initialPlantKg = max(0, $currentPlantKg + $goodProductionKg + $wastePurgaKg - $transferredToPlantKg);
            if ($initialPlantKg <= 0 && $currentPlantKg > 0) {
                $initialPlantKg = $currentPlantKg;
            }
        }

        // 6. Histórico de arqueos realizados
        $audits = RawMaterialAudit::with('auditor')->latest('audit_date')->take(10)->get();

        return view('raw_materials.weekly_audit', compact(
            'startDate',
            'endDate',
            'transferredToPlantKg',
            'goodProductionKg',
            'wastePurgaKg',
            'currentPlantKg',
            'initialPlantKg',
            'audits'
        ));
    }

    public function rawMaterialsAuditStore(Request $request)
    {
        $this->authorizeAdminOrSupervisor();
        $request->validate([
            'audit_date'             => 'required|date',
            'period_start'           => 'required|date',
            'period_end'             => 'required|date',
            'initial_plant_kg'       => 'required|numeric|min:0',
            'transferred_to_plant_kg'=> 'required|numeric|min:0',
            'final_counted_plant_kg' => 'required|numeric|min:0',
            'good_production_kg'     => 'required|numeric|min:0',
            'waste_purga_kg'         => 'required|numeric|min:0',
            'notes'                  => 'nullable|string',
        ]);

        $initial = (float)$request->initial_plant_kg;
        $transferred = (float)$request->transferred_to_plant_kg;
        $finalCounted = (float)$request->final_counted_plant_kg;
        $goodProd = (float)$request->good_production_kg;
        $wastePurga = (float)$request->waste_purga_kg;

        // Consumo aparente: Inicial + Transferido - Remanente físico
        $consumed = max(0, ($initial + $transferred) - $finalCounted);

        // Descuadre de balance de masa: Consumo - (Producción Buena + Merma Purga)
        $varianceKg = round($consumed - ($goodProd + $wastePurga), 4);
        $variancePercent = $consumed > 0 ? round(($varianceKg / $consumed) * 100, 2) : 0.00;

        $audit = RawMaterialAudit::create([
            'audit_date'              => $request->audit_date,
            'period_start'            => $request->period_start,
            'period_end'              => $request->period_end,
            'initial_plant_kg'        => $initial,
            'transferred_to_plant_kg' => $transferred,
            'final_counted_plant_kg'  => $finalCounted,
            'consumed_kg'             => $consumed,
            'good_production_kg'      => $goodProd,
            'waste_purga_kg'          => $wastePurga,
            'variance_kg'             => $varianceKg,
            'variance_percentage'     => $variancePercent,
            'status'                  => 'approved',
            'audited_by'              => Auth::id(),
            'notes'                   => $request->notes,
        ]);

        // Ajustar el stock de planta al conteo físico verificado del sábado
        RawMaterialStock::where('warehouse_type', 'planta')->update([
            'total_kg' => $finalCounted,
        ]);

        return redirect()->route('raw_materials.audit')->with('status', "Arqueo semanal registrado. Consumo: {$consumed} Kg, Conformes: {$goodProd} Kg, Purga: {$wastePurga} Kg. Desviación: {$varianceKg} Kg ({$variancePercent}%).");
    }

    // ==================== FÓRMULAS DE PREPARACIÓN ====================
    public function formulasIndex()
    {
        $this->authorizeAdminOrSupervisor();
        $formulas = ProductionFormula::with(['currentVersion.items.rawMaterial', 'versions.items.rawMaterial', 'versions.creator'])->orderBy('name')->get();
        $rawMaterials = RawMaterial::where('is_active', true)->orderBy('name')->get();
        return view('formulas.index', compact('formulas', 'rawMaterials'));
    }

    public function formulasStore(Request $request)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede crear fórmulas.');
        }

        $request->validate([
            'name'                     => 'required|string|max:255',
            'code'                     => 'required|string|max:50|unique:production_formulas,code',
            'description'              => 'nullable|string',
            'items'                    => 'required|array|min:1',
            'items.*.raw_material_id' => 'required|exists:raw_materials,id',
            'items.*.quantity_kg'     => 'required|numeric|min:0.01',
        ]);

        $formula = ProductionFormula::create([
            'name'        => $request->name,
            'code'        => strtoupper($request->code),
            'description' => $request->description,
            'is_active'   => true,
        ]);

        $version = $formula->createNewVersion($request->items, Auth::id(), 'Versión inicial v1 de la fórmula');

        return back()->with('status', "Fórmula '{$formula->name}' creada con éxito (Costo Ponderado: \${$version->cost_per_kg}/Kg).");
    }

    public function formulasNewVersion(Request $request, $id)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede ajustar recetas.');
        }

        $formula = ProductionFormula::findOrFail($id);

        $request->validate([
            'notes'                    => 'required|string|min:3',
            'items'                    => 'required|array|min:1',
            'items.*.raw_material_id' => 'required|exists:raw_materials,id',
            'items.*.quantity_kg'     => 'required|numeric|min:0.01',
        ]);

        $newVer = $formula->createNewVersion($request->items, Auth::id(), $request->notes);

        // Recalcular productos que usan esta fórmula
        $products = BagProduct::where('production_formula_id', $formula->id)->get();
        foreach ($products as $p) {
            $p->recalculateAndSavePrices();
        }

        return back()->with('status', "Fórmula '{$formula->name}' actualizada a versión v{$newVer->version_number} (Nuevo Costo: \${$newVer->cost_per_kg}/Kg).");
    }

    // ==================== MÓDULO DE COSTOS, MATERIA PRIMA & PRECIOS ====================
    public function costsIndex()
    {
        $this->authorizeAdminOrSupervisor();
        $settings = BagCostSetting::getSettings();
        $products = BagProduct::with(['formula.currentVersion'])->orderBy('name')->get();
        $formulas = ProductionFormula::with('currentVersion')->where('is_active', true)->orderBy('name')->get();
        return view('costs.index', compact('settings', 'products', 'formulas'));
    }

    public function costsUpdate(Request $request)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede modificar los parámetros de costos globales.');
        }

        $request->validate([
            'resin_price_per_kg'  => 'required|numeric|min:0.0001',
            'shift_fixed_cost'    => 'required|numeric|min:0',
            'daily_profit_target' => 'required|numeric|min:0',
        ]);

        $settings = BagCostSetting::getSettings();
        $settings->update([
            'resin_price_per_kg'  => $request->resin_price_per_kg,
            'shift_fixed_cost'    => $request->shift_fixed_cost,
            'daily_profit_target' => $request->daily_profit_target,
        ]);

        // Recalcular precios de todos los productos del catálogo
        $products = BagProduct::all();
        foreach ($products as $p) {
            $p->recalculateAndSavePrices($settings);
        }

        if ($request->expectsJson() || $request->ajax()) {
            $updatedProducts = BagProduct::with(['formula.currentVersion'])->get()->map(function($p) use ($settings) {
                $costo = $p->calculateRawMaterialCost((float)$settings->resin_price_per_kg);
                $fabrica = (float)($p->price > 0 ? $p->price : $p->simulateFactoryPriceFromDailyTarget());
                $tiers = $p->calculateTiersFromFactoryPrice($fabrica);
                $metaUnits = (int)($p->target_units_per_shift ?: 5);
                $utilDia = $p->calculateDailyProfitFromFactoryPrice($fabrica, $metaUnits, $costo);
                $priceKg = $p->getEffectivePricePerKg((float)$settings->resin_price_per_kg);

                return [
                    'id'               => $p->id,
                    'has_formula'      => (bool)($p->production_formula_id && $p->formula && $p->formula->currentVersion),
                    'formula_price_kg' => number_format($priceKg, 4),
                    'cost'             => number_format($costo, 2),
                    'factory_price'    => number_format($fabrica, 2),
                    'daily_profit'     => number_format($utilDia, 2),
                    'tier_1'           => number_format($tiers['tier_1'], 2),
                    'tier_2'           => number_format($tiers['tier_2'], 2),
                    'tier_3'           => number_format($tiers['tier_3'], 2),
                ];
            });

            return response()->json([
                'success'  => true,
                'message'  => 'Parámetros guardados y catálogo recalculado en tiempo real sin recargar la página.',
                'settings' => $settings,
                'products' => $updatedProducts,
            ]);
        }

        return back()->with('status', 'Parámetros de costos globales guardados y catálogo de precios recalculado exitosamente.');
    }

    public function productsTechnicalUpdate(Request $request, $id)
    {
        if (!Auth::user()->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede editar fichas técnicas.');
        }

        $product = BagProduct::findOrFail($id);
        $oldSku = strtoupper(trim((string) $product->sku));

        $request->validate([
            'name'                   => 'required|string|max:255',
            'category'               => 'nullable|string|max:255',
            'production_formula_id'  => 'nullable|exists:production_formulas,id',
            'sale_unit'              => 'required|string|max:30',
            'millar_per_bulto'       => 'required|numeric|min:0.0001',
            'target_units_per_shift' => 'required|integer|min:1',
            'target_daily_profit'    => 'nullable|numeric|min:0',
            'price'                  => 'nullable|numeric|min:0',
            'width_inch'             => 'nullable|numeric|min:0',
            'length_inch'            => 'nullable|numeric|min:0',
            'gauge_caliber'          => 'nullable|numeric|min:0',
            'unit_weight_kg'         => 'nullable|numeric|min:0',
            'sku'                    => 'nullable|string|max:50',
            'is_variable_quantity'   => 'nullable|boolean',
        ]);

        $isVariable = $request->boolean('is_variable_quantity', false);
        $isCompositeRolls = $request->boolean('is_composite_rolls', false);
        $suggestedRolls = max(1, (int)($request->input('suggested_rolls_per_package', 9)));

        $product->fill([
            'name'                        => $request->name,
            'category'                    => $request->category,
            'production_formula_id'       => $request->production_formula_id ?: null,
            'sale_unit'                   => $isVariable ? 'KG' : strtoupper($request->sale_unit ?: 'BULTO'),
            'millar_per_bulto'            => $isVariable ? 1.0000 : (float)($request->millar_per_bulto ?: 1),
            'target_units_per_shift'      => $request->target_units_per_shift,
            'target_daily_profit'         => $request->target_daily_profit ?? 105.00,
            'price'                       => $request->price ?? 0,
            'width_inch'                  => $isVariable ? null : $request->width_inch,
            'length_inch'                 => $isVariable ? null : $request->length_inch,
            'gauge_caliber'               => $isVariable ? null : $request->gauge_caliber,
            'real_total_weight_kg'        => $isVariable ? 1.0000 : (float) ($request->unit_weight_kg ?? 0), // Override manual de PESO_R
            'unit_weight_kg'              => $isVariable ? 1.0000 : (float) ($request->unit_weight_kg ?? 0),
            'sku'                         => strtoupper($request->sku ?? $product->sku),
            'is_variable_quantity'        => $isVariable,
            'is_composite_rolls'          => $isVariable && $isCompositeRolls,
            'suggested_rolls_per_package' => $suggestedRolls,
        ]);

        $product->recalculateAndSavePrices();

        // Recalcular ÚNICAMENTE producciones pendientes de revisión en borrador (protegiendo lotes aprobados y despachados)
        $product->productions()
            ->where('status', 'pending_review')
            ->whereNull('lifted_at')
            ->with(['user', 'product'])
            ->get()
            ->each(function ($prod) {
                $prod->recalculateLaborAndQuality();
            });

        $this->handleManualProductSkuRename($product, $oldSku);

        $this->triggerInstantProductSync($product->fresh());

        return back()->with('status', "Ficha técnica, costo de materia prima y precios simulados de '{$product->name}' guardados correctamente.");
    }

    // ==================== GESTIÓN DE USUARIOS Y ROLES ====================
    public function usersIndex()
    {
        $this->authorizeAdminOrSupervisor();
        $users = User::orderBy('name')->get();
        return view('users.index', compact('users'));
    }

    public function usersStore(Request $request)
    {
        $allowedRoles = ['admin', 'supervisor', 'operario', 'almacen'];
        if (Auth::user()?->isSuperAdmin()) {
            $allowedRoles[] = 'superadmin';
        }

        $request->validate([
            'name'                 => 'required|string|max:255',
            'email'                => 'required|email|unique:users,email',
            'password'             => 'required|string|min:6',
            'role'                 => 'required|in:' . implode(',', $allowedRoles),
            'weekly_salary'        => 'nullable|numeric|min:0',
            'work_days_per_week'   => 'nullable|integer|in:5,6,7',
            'pay_partial_packages' => 'nullable|boolean',
        ]);

        User::create([
            'name'                 => $request->name,
            'email'                => $request->email,
            'password'             => Hash::make($request->password),
            'role'                 => $request->role,
            'weekly_salary'        => $request->weekly_salary ?? 90.00,
            'work_days_per_week'   => $request->work_days_per_week ?? 6,
            'pay_partial_packages' => $request->boolean('pay_partial_packages', false),
        ]);

        return back()->with('status', 'Usuario creado exitosamente.');
    }

    public function usersUpdate(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $allowedRoles = ['admin', 'supervisor', 'operario', 'almacen'];
        if (Auth::user()?->isSuperAdmin()) {
            $allowedRoles[] = 'superadmin';
        }

        $request->validate([
            'name'                 => 'required|string|max:255',
            'email'                => 'required|email|unique:users,email,' . $id,
            'role'                 => 'required|in:' . implode(',', $allowedRoles),
            'password'             => 'nullable|string|min:6',
            'weekly_salary'        => 'nullable|numeric|min:0',
            'work_days_per_week'   => 'nullable|integer|in:5,6,7',
            'pay_partial_packages' => 'nullable|boolean',
        ]);

        if ($user->isSuperAdmin() && !Auth::user()?->isSuperAdmin()) {
            return back()->with('error', 'Solo el Super Administrador puede modificar esta cuenta.');
        }

        $user->name = $request->name;
        $user->email = $request->email;
        $user->role = $request->role;
        if ($request->filled('weekly_salary')) {
            $user->weekly_salary = $request->weekly_salary;
        }
        if ($request->filled('work_days_per_week')) {
            $user->work_days_per_week = $request->work_days_per_week;
        }
        if ($request->has('pay_partial_packages')) {
            $user->pay_partial_packages = $request->boolean('pay_partial_packages');
        }
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }
        $user->save();

        return back()->with('status', 'Usuario actualizado correctamente.');
    }

    public function usersDestroy($id)
    {
        if (Auth::id() == $id) {
            return back()->with('error', 'No puedes eliminar tu propio usuario actual.');
        }

        $user = User::findOrFail($id);
        if ($user->isSuperAdmin() && !Auth::user()?->isSuperAdmin()) {
            return back()->with('error', 'No tienes permisos para eliminar al Super Administrador.');
        }

        $user->delete();
        return back()->with('status', 'Usuario eliminado.');
    }

    // ==================== GESTIÓN DE PRODUCTOS / BOLSAS ====================
    public function productsIndex(Request $request)
    {
        $products = BagProduct::orderBy('name')->get();
        $search = trim((string) $request->query('q', ''));
        $statusFilter = in_array($request->query('status'), ['active', 'inactive'], true)
            ? (string) $request->query('status')
            : 'all';

        return view('products.index', compact('products', 'search', 'statusFilter'));
    }

    public function productsStore(Request $request)
    {
        $request->validate([
            'name'                  => 'required|string|max:255',
            'sku'                   => 'required|string|max:50|unique:bag_products,sku',
            'category'              => 'nullable|string|max:255',
            'production_formula_id' => 'nullable|exists:production_formulas,id',
            'sale_unit'             => 'nullable|string|max:30',
            'millar_per_bulto'      => 'nullable|numeric|min:0.0001',
            'width_inch'            => 'nullable|numeric|min:0',
            'length_inch'           => 'nullable|numeric|min:0',
            'gauge_caliber'         => 'nullable|numeric|min:0',
            'unit_weight_kg'        => 'nullable|numeric|min:0',
            'cost'                  => 'nullable|numeric|min:0',
            'price'                 => 'nullable|numeric|min:0',
            'target_units_per_shift'=> 'nullable|integer|min:1',
            'target_daily_profit'   => 'nullable|numeric|min:0',
            'is_variable_quantity'  => 'nullable|boolean',
        ]);

        $isVariable = $request->boolean('is_variable_quantity', false);

        $prod = BagProduct::create([
            'name'                   => $request->name,
            'category'               => $request->category,
            'production_formula_id'  => $request->production_formula_id ?: null,
            'sale_unit'              => $isVariable ? 'KG' : strtoupper($request->sale_unit ?? 'BULTO'),
            'sku'                    => strtoupper($request->sku),
            'millar_per_bulto'       => $isVariable ? 1.0000 : (float)($request->millar_per_bulto ?? 1),
            'width_inch'             => $isVariable ? null : $request->width_inch,
            'length_inch'            => $isVariable ? null : $request->length_inch,
            'gauge_caliber'          => $isVariable ? null : $request->gauge_caliber,
            'unit_weight_kg'         => $isVariable ? 1.0000 : (float) ($request->unit_weight_kg ?? 0),
            'real_total_weight_kg'   => $isVariable ? 1.0000 : (float) ($request->unit_weight_kg ?? 0),
            'cost'                   => $request->cost ?? 0,
            'price'                  => $request->price ?? 0,
            'target_units_per_shift' => $request->target_units_per_shift ?? 5,
            'target_daily_profit'    => $request->target_daily_profit ?? 105.00,
            'is_variable_quantity'   => $isVariable,
            'is_active'              => true,
        ]);

        $prod->recalculateAndSavePrices();

        $this->triggerInstantProductSync($prod->fresh());

        return back()->with('status', 'Ficha técnica registrada exitosamente.');
    }

    public function productsUpdate(Request $request, $id)
    {
        $product = BagProduct::findOrFail($id);
        $oldSku = strtoupper(trim((string) $product->sku));

        $request->validate([
            'name'                 => 'required|string|max:255',
            'sku'                  => 'required|string|max:50|unique:bag_products,sku,' . $id,
            'cost'                 => 'required|numeric|min:0',
            'price'                => 'required|numeric|min:0',
            'is_variable_quantity' => 'nullable|boolean',
        ]);

        $updatePayload = [
            'name'  => $request->name,
            'sku'   => strtoupper($request->sku),
            'cost'  => $request->cost,
            'price' => $request->price,
        ];

        if ($request->has('is_variable_quantity')) {
            $updatePayload['is_variable_quantity'] = $request->boolean('is_variable_quantity');
        }

        if ($request->has('is_active')) {
            $updatePayload['is_active'] = $request->boolean('is_active');
        }

        $product->update($updatePayload);

        $this->handleManualProductSkuRename($product, $oldSku);

        $this->triggerInstantProductSync($product->fresh());

        return back()->with('status', 'Producto actualizado.');
    }

    public function productsDestroy($id)
    {
        $product = BagProduct::findOrFail($id);
        $sku = strtoupper(trim((string) $product->sku));
        $product->delete();

        $this->triggerInstantProductDeletionSync($sku);

        return back()->with('status', 'Producto eliminado.');
    }

    // ==================== GESTIÓN DE MÁQUINAS ====================
    public function machinesIndex()
    {
        $machines = BagMachine::withCount(['shifts', 'incidents'])
            ->orderBy('name')
            ->get();
        return view('machines.index', compact('machines'));
    }

    public function machinesShow($id)
    {
        $machine = BagMachine::with(['shifts.user', 'incidents.user', 'incidents.product', 'incidents.resolver'])->findOrFail($id);

        $allApproved = $machine->allProductionsQuery()
            ->where('status', 'approved');

        $totalKg = (float)$allApproved->sum('weight');
        $totalUnits = (float)$allApproved->sum('quantity');
        $totalBatches = (int)$allApproved->count();
        $totalShifts = $machine->shifts()->count();

        $totalIncidents = $machine->incidents()->count();
        $openIncidents = $machine->incidents()->where('status', '!=', 'resuelta')->count();

        // Desglose por producto fabricado en esta máquina
        $productsBreakdown = $machine->allProductionsQuery()
            ->where('status', 'approved')
            ->selectRaw('product_id, SUM(quantity) as total_qty, SUM(weight) as total_weight, COUNT(*) as batches_count')
            ->groupBy('product_id')
            ->with('product')
            ->get();

        // Historial cronológico de producciones
        $productionsHistory = $machine->allProductionsQuery()
            ->with(['user', 'product', 'reviewer', 'shift'])
            ->orderBy('recorded_at', 'desc')
            ->paginate(20);

        // Novedades de calidad
        $incidents = $machine->incidents()
            ->with(['user', 'product', 'resolver', 'production'])
            ->latest()
            ->get();

        $allProducts = BagProduct::where('is_active', true)->orderBy('name')->get();

        return view('machines.show', compact(
            'machine',
            'totalKg',
            'totalUnits',
            'totalBatches',
            'totalShifts',
            'totalIncidents',
            'openIncidents',
            'productsBreakdown',
            'productionsHistory',
            'incidents',
            'allProducts'
        ));
    }

    public function machinesReportIncident(Request $request, $id)
    {
        $machine = BagMachine::findOrFail($id);

        $request->validate([
            'title'         => 'required|string|max:255',
            'description'   => 'required|string',
            'incident_type' => 'required|in:mecanica,formula,operacion,otra',
            'severity'      => 'required|in:baja,media,alta,critica',
            'product_id'    => 'nullable|exists:bag_products,id',
            'batch_code'    => 'nullable|string|max:100',
            'production_id' => 'nullable|exists:bag_productions,id',
        ]);

        $rootCause = match ($request->incident_type) {
            'mecanica'  => 'maquina',
            'formula'   => 'formula',
            'operacion' => 'operador',
            default     => 'desconocido',
        };

        BagMachineIncident::create([
            'machine_id'          => $machine->id,
            'production_id'       => $request->production_id,
            'product_id'          => $request->product_id,
            'user_id'             => Auth::id() ?? 1,
            'incident_type'       => $request->incident_type,
            'severity'            => $request->severity,
            'title'               => $request->title,
            'description'         => $request->description,
            'batch_code'          => $request->batch_code,
            'root_cause_analysis' => $rootCause,
            'status'              => 'abierta',
        ]);

        return back()->with('status', 'Novedad de calidad reportada exitosamente.');
    }

    public function machinesResolveIncident(Request $request, $id, $incidentId)
    {
        $incident = BagMachineIncident::where('machine_id', $id)->findOrFail($incidentId);

        $request->validate([
            'resolution_notes' => 'required|string',
        ]);

        $incident->update([
            'status'           => 'resuelta',
            'resolution_notes' => $request->resolution_notes,
            'resolved_by'      => Auth::id(),
            'resolved_at'      => now(),
        ]);

        return back()->with('status', 'Novedad marcada como resuelta.');
    }

    public function machinesStore(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|unique:bag_machines,code',
            'type' => 'required|in:extrusora,selladora,cortadora,recuperadora,otra',
        ]);

        BagMachine::create([
            'name'      => $request->name,
            'code'      => strtoupper($request->code),
            'type'      => $request->type,
            'is_active' => true,
        ]);

        return back()->with('status', 'Máquina registrada correctamente.');
    }

    public function machinesDestroy($id)
    {
        $machine = BagMachine::findOrFail($id);
        $machine->delete();
        return back()->with('status', 'Máquina eliminada.');
    }

    // ==================== AUDITORÍA Y BÁSCULA ====================
    public function scaleAudit(Request $request)
    {
        $qrQuery = trim($request->get('qr', ''));
        $clinicalReport = null;

        if (!empty($qrQuery)) {
            $clinicalReport = BagProduction::with(['user', 'product.formula.currentVersion', 'shift.machine', 'reviewer'])
                ->where(function ($q) use ($qrQuery) {
                    $q->where('qr_code', $qrQuery)
                      ->orWhere('id', $qrQuery)
                      ->orWhere('sync_id', $qrQuery);
                })
                ->first();
        }

        $pendingProductions = BagProduction::with(['user', 'product.formula.currentVersion', 'shift.machine'])
            ->where('status', 'pending_review')
            ->orderBy('recorded_at', 'desc')
            ->get();

        $recentApproved = BagProduction::with(['user', 'product.formula.currentVersion', 'shift.machine', 'reviewer'])
            ->where('status', 'approved')
            ->orderBy('reviewed_at', 'desc')
            ->take(40)
            ->get();

        $allProducts = BagProduct::where('is_active', true)->orderBy('name')->get();
        $allUsers = User::orderBy('name')->get();
        $allMachines = BagMachine::where('is_active', true)->orderBy('name')->get();

        return view('scale.index', compact('pendingProductions', 'recentApproved', 'allProducts', 'allUsers', 'allMachines', 'qrQuery', 'clinicalReport'));
    }

    public function approve($id)
    {
        $prod = BagProduction::with(['product', 'shift.user'])->findOrFail($id);

        // Si la producción contiene más de 1 unidad (bultos o múltiples bobinas homogéneas), se divide en unidades individuales
        if ($prod->quantity > 1 && !$prod->product?->is_composite_rolls) {
            $totalQty = (int)$prod->quantity;
            $totalWeight = (float)$prod->weight;
            $rolls = [];

            if (!empty($prod->metadata)) {
                if (is_array($prod->metadata) && isset($prod->metadata['rolls']) && is_array($prod->metadata['rolls'])) {
                    $rolls = $prod->metadata['rolls'];
                } elseif (is_array($prod->metadata) && isset($prod->metadata[0]['weight'])) {
                    $rolls = $prod->metadata;
                }
            }

            DB::beginTransaction();
            try {
                for ($i = 0; $i < $totalQty; $i++) {
                    $newProd = $prod->replicate();
                    $newProd->quantity = 1.0;
                    $rollWeight = isset($rolls[$i]['weight']) && (float)$rolls[$i]['weight'] > 0
                        ? (float)$rolls[$i]['weight']
                        : round($totalWeight / $totalQty, 2);
                    $newProd->weight = $rollWeight;
                    $newProd->qr_code = 'PKG-' . strtoupper(Str::random(10));
                    $newProd->status = 'approved';
                    $newProd->reviewed_at = now();
                    $newProd->reviewed_by = auth()->id();
                    $newProd->sync_id = 'PROD-SPLIT-' . Str::uuid();
                    $newProd->metadata = isset($rolls[$i]) ? ['roll' => $rolls[$i]] : null;
                    $newProd->save();
                }
                $prod->delete();
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                return back()->with('error', 'Error al dividir registros: ' . $e->getMessage());
            }

            return back()->with('status', "Lote dividido y aprobado en {$totalQty} unidades individuales con éxito.");
        }

        // Lógica estándar para cantidad = 1 o Bulto Compuesto de Bobinas
        if (empty($prod->qr_code)) {
            $prod->qr_code = 'PKG-' . strtoupper(Str::random(10));
        }

        $prod->update([
            'status'      => 'approved',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('status', 'Registro aprobado para Pre-Levantamiento.');
    }

    public function bulkApprove(Request $request)
    {
        $request->validate(['ids' => 'required|array|min:1']);
        $count = 0;

        DB::transaction(function () use ($request, &$count) {
            foreach ($request->ids as $id) {
                $prod = BagProduction::with(['product', 'shift.user'])->find($id);
                if ($prod && $prod->status !== 'approved') {
                    if ($prod->quantity > 1 && !$prod->product?->is_composite_rolls) {
                        $totalQty = (int)$prod->quantity;
                        $totalWeight = (float)$prod->weight;
                        $rolls = [];

                        if (!empty($prod->metadata)) {
                            if (is_array($prod->metadata) && isset($prod->metadata['rolls']) && is_array($prod->metadata['rolls'])) {
                                $rolls = $prod->metadata['rolls'];
                            } elseif (is_array($prod->metadata) && isset($prod->metadata[0]['weight'])) {
                                $rolls = $prod->metadata;
                            }
                        }

                        for ($i = 0; $i < $totalQty; $i++) {
                            $newProd = $prod->replicate();
                            $newProd->quantity = 1.0;
                            $rollWeight = isset($rolls[$i]['weight']) && (float)$rolls[$i]['weight'] > 0
                                ? (float)$rolls[$i]['weight']
                                : round($totalWeight / $totalQty, 2);
                            $newProd->weight = $rollWeight;
                            $newProd->qr_code = 'PKG-' . strtoupper(Str::random(10));
                            $newProd->status = 'approved';
                            $newProd->reviewed_at = now();
                            $newProd->reviewed_by = auth()->id();
                            $newProd->sync_id = 'PROD-SPLIT-' . Str::uuid();
                            $newProd->metadata = isset($rolls[$i]) ? ['roll' => $rolls[$i]] : null;
                            $newProd->save();
                            $count++;
                        }
                        $prod->delete();
                    } else {
                        if (empty($prod->qr_code)) {
                            $prod->qr_code = 'PKG-' . strtoupper(Str::random(10));
                        }
                        $prod->status = 'approved';
                        $prod->reviewed_by = auth()->id();
                        $prod->reviewed_at = now();
                        $prod->save();
                        $count++;
                    }
                }
            }
        });

        return back()->with('status', "Se aprobaron {$count} unidades para Pre-Levantamiento.");
    }

    public function adjust(Request $request, $id)
    {
        $prod = BagProduction::findOrFail($id);

        $request->validate([
            'product_id'     => 'nullable|exists:bag_products,id',
            'user_id'        => 'nullable|exists:users,id',
            'quantity'       => 'nullable|numeric|min:0.01',
            'weight'         => 'nullable|numeric|min:0.01',
            'rolls'          => 'nullable|array',
            'rolls.*.weight' => 'nullable|numeric|min:0.01',
            'rolls.*.color'  => 'nullable|string',
            'rolls.*.batch'  => 'nullable|string',
        ]);

        if ($request->filled('product_id')) {
            $prod->product_id = $request->product_id;
        }

        if ($request->filled('user_id')) {
            $prod->user_id = $request->user_id;
        }

        if ($request->has('rolls') && is_array($request->rolls)) {
            $cleanRolls = [];
            $sumWeight = 0;
            foreach ($request->rolls as $r) {
                $w = (float)($r['weight'] ?? 0);
                if ($w > 0) {
                    $cleanRolls[] = [
                        'weight' => $w,
                        'color'  => trim($r['color'] ?? ''),
                        'batch'  => trim($r['batch'] ?? ''),
                    ];
                    $sumWeight += $w;
                }
            }

            if (!empty($cleanRolls)) {
                $prod->metadata = $cleanRolls;
                $prod->quantity = count($cleanRolls);
                if (is_null($prod->original_weight) && (float)$prod->weight !== (float)$sumWeight) {
                    $prod->original_weight = $prod->weight;
                }
                $prod->weight = $sumWeight;
            } else {
                $prod->metadata = null;
                if ($request->filled('quantity')) $prod->quantity = $request->quantity;
                if ($request->filled('weight')) {
                    if (is_null($prod->original_weight) && (float)$prod->weight !== (float)$request->weight) {
                        $prod->original_weight = $prod->weight;
                    }
                    $prod->weight = $request->weight;
                }
            }
        } else {
            if ($request->filled('quantity')) $prod->quantity = $request->quantity;
            if ($request->filled('weight')) {
                if (is_null($prod->original_weight) && (float)$prod->weight !== (float)$request->weight) {
                    $prod->original_weight = $prod->weight;
                }
                $prod->weight = $request->weight;
            }
        }

        $prod->reviewed_by = auth()->id();
        $prod->save();
        $prod->shift?->recalculateTotals();

        return back()->with('status', 'Registro y desglose de bobinas actualizado correctamente.');
    }

    public function reject(Request $request, $id)
    {
        $request->validate(['rejection_reason' => 'required|string|min:3']);
        $prod = BagProduction::findOrFail($id);
        $prod->update([
            'status'           => 'rejected',
            'rejection_reason' => $request->rejection_reason,
            'reviewed_by'      => auth()->id(),
            'reviewed_at'      => now(),
        ]);
        $prod->shift?->recalculateTotals();
        return back()->with('status', 'Registro rechazado por calidad.');
    }

    public function ticket($id, Request $request)
    {
        if ($request->has('return_to')) {
            session()->reflash();
        }

        $prod = BagProduction::with(['user', 'product', 'shift.user', 'reviewer'])->findOrFail($id);
        $product = $prod->product;
        $isVariable = (bool)($product?->is_variable_quantity);
        $isComposite = $isVariable && (bool)($product?->is_composite_rolls);

        $hasBulto = $product ? $product->hasBultoPackaging() : false;
        $hasMillar = $product ? $product->hasMillarPackaging() : true;

        $siblingBulto = $product?->findSiblingBultoProduct();
        $bultoCapacity = (float)($siblingBulto ? $siblingBulto->getRealMillarPerBulto() : ($product ? $product->getRealMillarPerBulto() : 20));
        $isMillarProd = ($product?->isMillarPresentation() || $product?->sale_unit === 'MILLAR');
        $isPartialMillar = ($isMillarProd && $prod->quantity < $bultoCapacity);

        $canKit = ($isComposite || ($hasBulto && $hasMillar && !$isPartialMillar));
        $canBulto = ($isComposite || ($hasBulto && !$isPartialMillar));
        $canMillar = (!$isComposite || true);

        if (!$prod->is_printed) {
            $prod->update([
                'is_printed' => true,
                'printed_at' => now(),
            ]);
        }

        if ($request->filled('scope')) {
            $scope = $request->get('scope');
        } else {
            if ($isComposite) {
                $scope = 'kit';
            } elseif ($isVariable) {
                $scope = 'millar';
            } elseif ($hasBulto && !$hasMillar) {
                $scope = 'bulto';
            } elseif ($hasMillar && !$hasBulto) {
                $scope = 'millar';
            } elseif ($isPartialMillar) {
                $scope = 'millar';
            } else {
                $scope = 'kit';
            }
        }

        $labels = $this->formatLabelsList($prod, $scope);
        $size = $request->get('size');
        $pdfUrl = route('ticket.pdf', ['id' => $id, 'scope' => $scope]);
        return view('bag_factory.ticket', compact('labels', 'pdfUrl', 'scope', 'prod', 'isComposite', 'canKit', 'canBulto', 'canMillar', 'size'));
    }

    public function ticketPdf($id, Request $request)
    {
        $prod = BagProduction::with(['user', 'product', 'shift.user', 'reviewer'])->findOrFail($id);
        $product = $prod->product;
        $isVariable = (bool)($product?->is_variable_quantity);
        $isComposite = $isVariable && (bool)($product?->is_composite_rolls);

        $hasBulto = $product ? $product->hasBultoPackaging() : false;
        $hasMillar = $product ? $product->hasMillarPackaging() : true;

        $siblingBulto = $product?->findSiblingBultoProduct();
        $bultoCapacity = (float)($siblingBulto ? $siblingBulto->getRealMillarPerBulto() : ($product ? $product->getRealMillarPerBulto() : 20));
        $isMillarProd = ($product?->isMillarPresentation() || $product?->sale_unit === 'MILLAR');
        $isPartialMillar = ($isMillarProd && $prod->quantity < $bultoCapacity);

        if (!$prod->is_printed) {
            $prod->update([
                'is_printed' => true,
                'printed_at' => now(),
            ]);
        }

        if ($request->filled('scope')) {
            $scope = $request->get('scope');
        } else {
            if ($isComposite) {
                $scope = 'kit';
            } elseif ($isVariable) {
                $scope = 'millar';
            } elseif ($hasBulto && !$hasMillar) {
                $scope = 'bulto';
            } elseif ($hasMillar && !$hasBulto) {
                $scope = 'millar';
            } elseif ($isPartialMillar) {
                $scope = 'millar';
            } else {
                $scope = 'kit';
            }
        }

        $labels = $this->formatLabelsList($prod, $scope);
        $this->logLabelsPrint($labels);
        $size = $request->get('size', '80mm');

        return $this->renderPdfResponse($labels, $size, "etiquetas_{$id}.pdf");
    }

    public function printShiftLabels($shift_id, Request $request)
    {
        $productions = BagProduction::where('bag_shift_id', $shift_id)
            ->whereIn('status', ['approved', 'pending_review'])
            ->with(['user', 'product', 'shift.user', 'reviewer'])
            ->orderBy('recorded_at', 'asc')
            ->get();

        $scope = $request->get('scope', 'millar');
        $labels = [];
        foreach ($productions as $p) {
            foreach ($this->formatLabelsList($p, $scope) as $lbl) {
                $labels[] = $lbl;
            }
        }
        $pdfUrl = route('ticket.shift.pdf', ['shift_id' => $shift_id, 'scope' => $scope]);
        return view('bag_factory.ticket', compact('labels', 'pdfUrl', 'scope'));
    }

    public function printShiftLabelsPdf($shift_id, Request $request)
    {
        $productions = BagProduction::where('bag_shift_id', $shift_id)
            ->whereIn('status', ['approved', 'pending_review'])
            ->with(['user', 'product', 'shift.user', 'reviewer'])
            ->orderBy('recorded_at', 'asc')
            ->get();

        $scope = $request->get('scope', 'millar');
        $labels = [];
        foreach ($productions as $p) {
            foreach ($this->formatLabelsList($p, $scope) as $lbl) {
                $labels[] = $lbl;
            }
        }
        $this->logLabelsPrint($labels);
        $size = $request->get('size', '80mm');

        return $this->renderPdfResponse($labels, $size, "etiquetas_turno_{$shift_id}.pdf");
    }

    public function printBatchLabels(Request $request)
    {
        $ids = $request->get('ids', []);
        if (is_string($ids)) {
            $ids = array_filter(explode(',', $ids));
        }

        $productions = BagProduction::whereIn('id', $ids)
            ->where('status', 'approved')
            ->with(['user', 'product', 'shift.user', 'reviewer'])
            ->orderBy('recorded_at', 'asc')
            ->get();

        $scope = $request->get('scope', 'millar');
        $labels = [];
        foreach ($productions as $p) {
            foreach ($this->formatLabelsList($p, $scope) as $lbl) {
                $labels[] = $lbl;
            }
        }
        $pdfUrl = route('ticket.batch.pdf', ['ids' => implode(',', (array)$ids), 'scope' => $scope]);
        return view('bag_factory.ticket', compact('labels', 'pdfUrl', 'scope'));
    }

    public function printBatchLabelsPdf(Request $request)
    {
        $ids = $request->get('ids', []);
        if (is_string($ids)) {
            $ids = array_filter(explode(',', $ids));
        }

        $productions = BagProduction::whereIn('id', $ids)
            ->where('status', 'approved')
            ->with(['user', 'product', 'shift.user', 'reviewer'])
            ->orderBy('recorded_at', 'asc')
            ->get();

        $scope = $request->get('scope', 'millar');
        $labels = [];
        foreach ($productions as $p) {
            foreach ($this->formatLabelsList($p, $scope) as $lbl) {
                $labels[] = $lbl;
            }
        }
        $this->logLabelsPrint($labels);
        $size = $request->get('size', '80mm');

        return $this->renderPdfResponse($labels, $size, "etiquetas_lote.pdf");
    }

    public function formatLabelsList(BagProduction $prod, string $scope = 'millar'): array
    {
        $product = $prod->product;
        $isVariable = (bool)($product?->is_variable_quantity);
        $saleUnit = strtoupper($product?->sale_unit ?? 'BULTO');
        $qty = max(1, (int)$prod->quantity);
        $totalWeight = (float)$prod->weight;

        // Capacidad de millares sanitizada (ignora valores desfasados >= 100 de BD como 1000)
        $rawMpb = (float)($product?->millar_per_bulto ?? 1);
        $millarPerBulto = ($rawMpb > 0 && $rawMpb < 100) ? $rawMpb : 1.0;

        // Búsqueda de productos hermanos Bulto y Millar
        $siblingBulto = $product?->findSiblingBultoProduct();
        $siblingMillar = $product?->findSiblingMillarProduct();

        $isMillarProd = ($product?->isMillarPresentation() || $saleUnit === 'MILLAR');

        $bultoProduct = $siblingBulto ?: ($product?->isBultoPresentation() ? $product : $product);
        $millarProduct = $siblingMillar ?: ($isMillarProd ? $product : $product);

        $bultoCapacity = (float)($bultoProduct ? $bultoProduct->getRealMillarPerBulto() : $millarPerBulto);
        if ($bultoCapacity <= 1 && $siblingBulto) {
            $bultoCapacity = (float)$siblingBulto->getRealMillarPerBulto();
        }
        if ($bultoCapacity < 1) {
            $bultoCapacity = 1.0;
        }

        $bultoProdName = mb_strtoupper($bultoProduct?->name ?? $product?->name ?? 'PRODUCTO', 'UTF-8');
        $bultoSku = $bultoProduct?->sku ?? $product?->sku ?? 'S/SKU';

        $millarProdName = mb_strtoupper($millarProduct?->name ?? $product?->name ?? 'PRODUCTO', 'UTF-8');
        $millarSku = $millarProduct?->sku ?? $product?->sku ?? 'S/SKU';

        // Comprobación si el nombre ya describe el empaque ("1 MILLAR", "20 MILLARE", etc.)
        $nameDescribesPackaging = (bool)preg_match('/(millar|milar|und|bobina|paquete|fardo)/i', $millarProdName);

        $rolls = [];
        if (!empty($prod->metadata)) {
            if (is_array($prod->metadata) && isset($prod->metadata['rolls']) && is_array($prod->metadata['rolls'])) {
                $rolls = $prod->metadata['rolls'];
            } elseif (is_array($prod->metadata) && isset($prod->metadata['roll']) && is_array($prod->metadata['roll'])) {
                $rolls = [$prod->metadata['roll']];
            } elseif (is_array($prod->metadata) && isset($prod->metadata[0]['weight'])) {
                $rolls = $prod->metadata;
            }
        }

        $labels = [];

        $operatorName = $prod->shift?->user?->name ?? $prod->user?->name ?? 'Operador Planta';
        $prodDate = $prod->recorded_at ? $prod->recorded_at->format('d/m/Y') : ($prod->created_at ? $prod->created_at->format('d/m/Y') : date('d/m/Y'));
        $approverName = $prod->reviewer?->name ?? (Auth::user()?->name ?? 'Supervisor');
        $effectiveMachine = $prod->effective_machine;
        $machineCode = $effectiveMachine?->code ?? ('M' . ($effectiveMachine?->id ?? '1'));
        $dateCode = $prod->recorded_at ? $prod->recorded_at->format('ymd') : ($prod->created_at ? $prod->created_at->format('ymd') : date('ymd'));
        
        // Clasificación de Calidad por Tolerancia (Grado A, B, C)
        $grade = strtoupper($prod->weight_quality_grade ?: 'B');
        $gradeDesc = match($grade) {
            'A' => 'Sobrepeso',
            'C' => 'Subcalibre',
            default => 'Óptimo',
        };
        $gradeLabel = match($grade) {
            'A' => 'GRADO A (Sobrepeso)',
            'C' => 'GRADO C (Subcalibre)',
            default => 'GRADO B (Óptimo)',
        };
        $batchCode = $prod->effective_batch_code ?: ("L{$dateCode}-{$machineCode}-{$grade}");

        $sku = $prod->product?->sku ?? 'S/SKU';
        $prodName = mb_strtoupper($prod->product?->name ?? 'PRODUCTO', 'UTF-8');
        $baseQr = $prod->qr_code ?: ('PKG-' . strtoupper(Str::random(10)));

        $sourceBobina = $prod->effective_source_bobina;
        $sourceBobinaInfo = null;
        if ($sourceBobina) {
            $sourceBobinaInfo = [
                'id'       => $sourceBobina->id,
                'batch'    => $sourceBobina->effective_batch_code,
                'operator' => $sourceBobina->user?->name,
                'product'  => $sourceBobina->product?->name,
            ];
        } elseif (isset($prod->metadata['source_bobina_batch'])) {
            $sourceBobinaInfo = [
                'id'       => $prod->metadata['source_bobina_id'] ?? null,
                'batch'    => $prod->metadata['source_bobina_batch'],
                'operator' => $prod->metadata['source_bobina_operator'] ?? null,
                'product'  => $prod->metadata['source_bobina_product'] ?? null,
            ];
        }

        if ($isVariable) {
            $isComposite = ($qty > 1 || (bool)$prod->product?->is_composite_rolls || count($rolls) > 1);

            // Dimensiones técnicas en cm y Fórmula de Extrusión
            $dimsCm = $prod->product?->getDimensionsCmFormatted();
            $formulaName = $prod->formula?->name ?? $prod->product?->formula?->name;
            $bobinaHeader = $prod->product?->material_type ? "MANGA " . strtoupper($prod->product->material_type) : "BOBINA DE EXTRUSIÓN";

            if ($scope === 'bulto' && $isComposite) {
                // Etiqueta Master de Bulto de Bobinas
                $pres = "1 BULTO ({$qty} BOBINAS)";
                if ($dimsCm) {
                    $pres .= " | " . $dimsCm;
                }
                if ($formulaName) {
                    $pres .= " | RECETA: " . mb_strtoupper($formulaName, 'UTF-8');
                }

                $labels[] = [
                    'id'                => $prod->id,
                    'index'             => 1,
                    'total_in_batch'    => 1,
                    'product_name'      => $prodName,
                    'presentation_info' => $pres,
                    'operator_name'     => $operatorName,
                    'production_date'   => $prodDate,
                    'approver_name'     => $approverName,
                    'is_variable'       => true,
                    'weight_kg'         => $totalWeight,
                    'batch_code'        => $batchCode,
                    'quality_grade'     => $grade,
                    'grade_desc'        => $gradeDesc,
                    'grade_label'       => $gradeLabel,
                    'qr_code'           => $baseQr,
                    'sku'               => $sku,
                    'label_type'        => 'bulto',
                ];
            } elseif ($scope === 'kit' && $isComposite) {
                // Kit Completo: 1 Etiqueta Master Bulto + N Etiquetas Hijas
                $totalLabels = $qty + 1;
                $currentIndex = 1;

                // 1. Master Bulto
                $presMaster = "1 BULTO ({$qty} BOBINAS)";
                if ($dimsCm) {
                    $presMaster .= " | " . $dimsCm;
                }
                if ($formulaName) {
                    $presMaster .= " | RECETA: " . mb_strtoupper($formulaName, 'UTF-8');
                }

                $labels[] = [
                    'id'                => $prod->id,
                    'index'             => $currentIndex,
                    'total_in_batch'    => $totalLabels,
                    'product_name'      => $prodName,
                    'presentation_info' => $presMaster,
                    'operator_name'     => $operatorName,
                    'production_date'   => $prodDate,
                    'approver_name'     => $approverName,
                    'is_variable'       => true,
                    'weight_kg'         => $totalWeight,
                    'batch_code'        => $batchCode,
                    'quality_grade'     => $grade,
                    'grade_desc'        => $gradeDesc,
                    'grade_label'       => $gradeLabel,
                    'qr_code'           => $baseQr,
                    'sku'               => $sku,
                    'label_type'        => 'bulto',
                ];

                // 2. N Bobinas Hijas
                for ($i = 0; $i < $qty; $i++) {
                    $currentIndex++;
                    $rollWeight = isset($rolls[$i]['weight']) && (float)$rolls[$i]['weight'] > 0
                        ? (float)$rolls[$i]['weight']
                        : round($totalWeight / $qty, 2);

                    $presHija = $dimsCm ? $dimsCm : "BOBINA - PESO VARIABLE";
                    if ($formulaName) {
                        $presHija .= " | " . mb_strtoupper($formulaName, 'UTF-8');
                    }

                    $labels[] = [
                        'id'                => $prod->id,
                        'index'             => $currentIndex,
                        'total_in_batch'    => $totalLabels,
                        'product_name'      => "{$prodName} - BOBINA " . ($i + 1) . "/{$qty}",
                        'presentation_info' => $presHija,
                        'operator_name'     => $operatorName,
                        'production_date'   => $prodDate,
                        'approver_name'     => $approverName,
                        'is_variable'       => true,
                        'weight_kg'         => $rollWeight,
                        'batch_code'        => $batchCode,
                        'quality_grade'     => $grade,
                        'grade_desc'        => $gradeDesc,
                        'grade_label'       => $gradeLabel,
                        'qr_code'           => "{$baseQr}-R" . ($i + 1),
                        'sku'               => $sku,
                        'label_type'        => 'bobina',
                    ];
                }
            } else {
                // Modo Individual (o bobina única suelta)
                for ($i = 0; $i < $qty; $i++) {
                    $rollWeight = isset($rolls[$i]['weight']) && (float)$rolls[$i]['weight'] > 0
                        ? (float)$rolls[$i]['weight']
                        : ($qty > 1 ? round($totalWeight / $qty, 2) : $totalWeight);

                    $presentation = $dimsCm ? $dimsCm : ($qty > 1 ? "BOBINA #" . ($i + 1) . " - PESO VARIABLE" : "BOBINA - PESO VARIABLE");
                    if ($formulaName) {
                        $presentation .= " | RECETA: " . mb_strtoupper($formulaName, 'UTF-8');
                    }

                    $qrCode = ($i === 0 && !empty($prod->qr_code) && $qty === 1)
                        ? $prod->qr_code
                        : ($qty > 1 ? "{$baseQr}-R" . ($i + 1) : $baseQr);

                    $labels[] = [
                        'id'                => $prod->id,
                        'index'             => $i + 1,
                        'total_in_batch'    => $qty,
                        'product_name'      => $qty > 1 ? "{$prodName} - BOBINA " . ($i + 1) . "/{$qty}" : $prodName,
                        'presentation_info' => $presentation,
                        'operator_name'     => $operatorName,
                        'production_date'   => $prodDate,
                        'approver_name'     => $approverName,
                        'is_variable'       => true,
                        'weight_kg'         => $rollWeight,
                        'batch_code'        => $batchCode,
                        'quality_grade'     => $grade,
                        'grade_desc'        => $gradeDesc,
                        'grade_label'       => $gradeLabel,
                        'qr_code'           => $qrCode,
                        'sku'               => $sku,
                        'label_type'        => 'bobina',
                    ];
                }
            }
        } else {
            // Productos estándar (Bolsas homogéneas)
            $canDoBulto = ($bultoCapacity > 1 || $siblingBulto || $saleUnit === 'BULTO');

            // 1. Caso: Modo Bulto (Etiqueta Master Exterior)
            if ($scope === 'bulto' && $canDoBulto) {
                $bultoCount = $isMillarProd ? max(1, (int)floor($qty / $bultoCapacity)) : (($saleUnit === 'BULTO') ? $qty : max(1, (int)floor($qty / $bultoCapacity)));
                for ($b = 0; $b < $bultoCount; $b++) {
                    $bultoQr = $bultoCount > 1 ? "{$baseQr}-B" . ($b + 1) : $baseQr;
                    $pres = $nameDescribesPackaging ? '' : ($bultoCapacity > 1 ? "1 BULTO (" . (int)$bultoCapacity . " MILLARES)" : "1 {$saleUnit}");
                    $labels[] = [
                        'id'                => $prod->id,
                        'index'             => $b + 1,
                        'total_in_batch'    => $bultoCount,
                        'product_name'      => $bultoProdName,
                        'presentation_info' => $pres,
                        'operator_name'     => $operatorName,
                        'production_date'   => $prodDate,
                        'approver_name'     => $approverName,
                        'is_variable'       => false,
                        'weight_kg'         => 0.0,
                        'batch_code'        => $batchCode,
                        'quality_grade'     => $grade,
                        'grade_desc'        => $gradeDesc,
                        'grade_label'       => $gradeLabel,
                        'qr_code'           => $bultoQr,
                        'sku'               => $bultoSku,
                        'label_type'        => 'bulto',
                    ];
                }
            } elseif ($scope === 'kit' && $canDoBulto && $bultoCapacity > 1) {
                // 2. Caso: Kit Completo (Bulto Exterior + Millares Interiores)
                $numBultos = $isMillarProd ? max(1, (int)floor($qty / $bultoCapacity)) : (($saleUnit === 'BULTO') ? $qty : max(1, (int)floor($qty / $bultoCapacity)));
                $unitsPerBulto = (int)$bultoCapacity;
                $totalLabels = $numBultos * ($unitsPerBulto + 1);
                $currentIndex = 0;

                for ($b = 0; $b < $numBultos; $b++) {
                    $bultoQr = $numBultos > 1 ? "{$baseQr}-B" . ($b + 1) : $baseQr;

                    // Etiqueta exterior de bulto
                    $currentIndex++;
                    $presBulto = $nameDescribesPackaging ? '' : "1 BULTO ({$unitsPerBulto} MILLARES)";
                    $labels[] = [
                        'id'                => $prod->id,
                        'index'             => $currentIndex,
                        'total_in_batch'    => $totalLabels,
                        'product_name'      => $bultoProdName,
                        'presentation_info' => $presBulto,
                        'operator_name'     => $operatorName,
                        'production_date'   => $prodDate,
                        'approver_name'     => $approverName,
                        'is_variable'       => false,
                        'weight_kg'         => 0.0,
                        'batch_code'        => $batchCode,
                        'quality_grade'     => $grade,
                        'grade_desc'        => $gradeDesc,
                        'grade_label'       => $gradeLabel,
                        'qr_code'           => $bultoQr,
                        'sku'               => $bultoSku,
                        'label_type'        => 'bulto',
                    ];

                    // Etiquetas interiores de millar
                    for ($m = 1; $m <= $unitsPerBulto; $m++) {
                        $currentIndex++;
                        $presMillar = $nameDescribesPackaging ? '' : "1 MILLAR";
                        $labels[] = [
                            'id'                => $prod->id,
                            'index'             => $currentIndex,
                            'total_in_batch'    => $totalLabels,
                            'product_name'      => $millarProdName,
                            'presentation_info' => $presMillar,
                            'operator_name'     => $operatorName,
                            'production_date'   => $prodDate,
                            'approver_name'     => $approverName,
                            'is_variable'       => false,
                            'weight_kg'         => 0.0,
                            'batch_code'        => $batchCode,
                            'quality_grade'     => $grade,
                            'grade_desc'        => $gradeDesc,
                            'grade_label'       => $gradeLabel,
                            'qr_code'           => "{$bultoQr}-M{$m}",
                            'sku'               => $millarSku,
                            'label_type'        => 'millar',
                        ];
                    }
                }
            } else {
                // 3. Caso: Modo Millar (o si no aplica kit/bulto)
                // Si el producto registrado es presentación de MILLAR, $qty ya es el total de millares (ej. 10 millares -> 10 etiquetas)
                // Si la presentación registrada es BULTO, se desglosa en ($qty * $bultoCapacity)
                $totalMillares = $isMillarProd ? $qty : (($saleUnit === 'BULTO') ? ($qty * (int)$bultoCapacity) : $qty);
                $currentIndex = 0;

                for ($m = 1; $m <= $totalMillares; $m++) {
                    $currentIndex++;
                    $millarQr = $totalMillares > 1 ? "{$baseQr}-M{$m}" : $baseQr;
                    $presMillar = $nameDescribesPackaging ? '' : "1 MILLAR";
                    $labels[] = [
                        'id'                => $prod->id,
                        'index'             => $currentIndex,
                        'total_in_batch'    => $totalMillares,
                        'product_name'      => $millarProdName,
                        'presentation_info' => $presMillar,
                        'operator_name'     => $operatorName,
                        'production_date'   => $prodDate,
                        'approver_name'     => $approverName,
                        'is_variable'       => false,
                        'weight_kg'         => 0.0,
                        'batch_code'        => $batchCode,
                        'quality_grade'     => $grade,
                        'grade_desc'        => $gradeDesc,
                        'grade_label'       => $gradeLabel,
                        'qr_code'           => $millarQr,
                        'sku'               => $millarSku,
                        'label_type'        => 'millar',
                    ];
                }
            }
        }

        // Inyectar datos de trazabilidad cruzada (Bobina de Extrusión origen) si aplica
        if (!empty($sourceBobinaInfo)) {
            foreach ($labels as &$lbl) {
                $lbl['source_bobina'] = $sourceBobinaInfo;
            }
            unset($lbl);
        }

        return $labels;
    }

    protected function logLabelsPrint(array $labels): void
    {
        foreach ($labels as $lbl) {
            if (!empty($lbl['qr_code'])) {
                BagLabelPrint::logPrint(
                    $lbl['qr_code'],
                    $lbl['id'] ?? null,
                    Auth::id(),
                    $lbl['label_type'] ?? 'millar',
                    request()->ip(),
                    request()->userAgent()
                );
            }
        }
    }

    public function labelAudits(Request $request)
    {
        $status = $request->get('status', 'all');

        $query = BagProduction::with(['product', 'user', 'shift.user', 'shift.machine', 'reviewer', 'labelPrints.user'])
            ->where('is_waste_record', false)
            ->orderBy('recorded_at', 'desc');

        if ($status === 'approved') {
            $query->where('status', 'approved');
        } elseif ($status === 'pending') {
            $query->where('status', 'pending_review');
        } else {
            // 'all': Mostrar tanto aprobados como pre-cargados que ya tengan etiqueta o pesaje
            $query->whereIn('status', ['approved', 'pending_review', 'lifted']);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('recorded_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('recorded_at', '<=', $request->end_date);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('shift_id')) {
            $query->where('bag_shift_id', $request->shift_id);
        }

        $allApproved = (clone $query)->get();

        $totalApprovedPkgs = 0;
        $totalExpectedLabels = 0;
        $totalActualPrints = 0;
        $totalAnomalies = 0;

        foreach ($allApproved as $prod) {
            $qty = (int)$prod->quantity;
            $millarPerBulto = (float)($prod->product?->millar_per_bulto > 0 ? $prod->product->millar_per_bulto : 1.0);
            $isVar = (bool)$prod->product?->is_variable_quantity;

            $expectedMillar = $isVar ? $qty : ($qty * (int)$millarPerBulto);
            $expectedBulto = $isVar ? $qty : $qty;
            $maxExpectedKit = $isVar ? $qty : ($expectedMillar + ($millarPerBulto > 1 ? $expectedBulto : 0));

            $actualPrints = (int)$prod->labelPrints->sum('print_count');

            $prod->expected_millar = $expectedMillar;
            $prod->expected_bulto = $expectedBulto;
            $prod->max_expected_kit = $maxExpectedKit;
            $prod->actual_prints = $actualPrints;
            $prod->has_anomaly = ($actualPrints > $maxExpectedKit) || $prod->labelPrints->contains(fn($lp) => $lp->print_count > 1);
            $prod->excess_count = max(0, $actualPrints - $maxExpectedKit);

            $totalApprovedPkgs += $qty;
            $totalExpectedLabels += $maxExpectedKit;
            $totalActualPrints += $actualPrints;
            if ($prod->has_anomaly) {
                $totalAnomalies++;
            }
        }

        $productions = $query->paginate(25);
        foreach ($productions as $prod) {
            $qty = (int)$prod->quantity;
            $millarPerBulto = (float)($prod->product?->millar_per_bulto > 0 ? $prod->product->millar_per_bulto : 1.0);
            $isVar = (bool)$prod->product?->is_variable_quantity;

            $expectedMillar = $isVar ? $qty : ($qty * (int)$millarPerBulto);
            $expectedBulto = $isVar ? $qty : $qty;
            $maxExpectedKit = $isVar ? $qty : ($expectedMillar + ($millarPerBulto > 1 ? $expectedBulto : 0));

            $actualPrints = (int)$prod->labelPrints->sum('print_count');

            $prod->expected_millar = $expectedMillar;
            $prod->expected_bulto = $expectedBulto;
            $prod->max_expected_kit = $maxExpectedKit;
            $prod->actual_prints = $actualPrints;
            $prod->has_anomaly = ($actualPrints > $maxExpectedKit) || $prod->labelPrints->contains(fn($lp) => $lp->print_count > 1);
            $prod->excess_count = max(0, $actualPrints - $maxExpectedKit);
        }

        $users = User::orderBy('name')->get();
        $products = BagProduct::where('is_active', true)->orderBy('name')->get();

        $kpis = [
            'total_approved_pkgs'   => $totalApprovedPkgs,
            'total_expected_labels' => $totalExpectedLabels,
            'total_actual_prints'   => $totalActualPrints,
            'total_anomalies'       => $totalAnomalies,
        ];

        return view('bag_factory.label_audits', compact('productions', 'users', 'products', 'kpis'));
    }

    protected function renderPdfResponse(array $labels, string $size, string $filename)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(180);

        if ($size === 'sheet') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.labels_sheet_qr', compact('labels'));
            $pdf->setPaper('letter', 'portrait');
        } elseif ($size === '60x30mm') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('bag_factory.ticket_pdf', [
                'labels' => $labels,
                'size'   => '60x30mm',
            ]);
            // Ancho 60mm (aprox 170.1pt), alto 30mm por ticket (aprox 85.0pt)
            $pdf->setPaper([0, 0, 170.1, 85.0 * max(1, count($labels))], 'portrait');
        } elseif ($size === '58mm') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('bag_factory.ticket_pdf', [
                'labels' => $labels,
                'size'   => '58mm',
            ]);
            // Ancho 58mm (aprox 164pt), alto variable 50mm por ticket (aprox 141pt)
            $pdf->setPaper([0, 0, 164.4, 141.7 * max(1, count($labels))], 'portrait');
        } else {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('bag_factory.ticket_pdf', [
                'labels' => $labels,
                'size'   => '80mm',
            ]);
            // Ancho 80mm (aprox 226.7pt), alto 60mm por ticket (aprox 170pt)
            $pdf->setPaper([0, 0, 226.7, 170.0 * max(1, count($labels))], 'portrait');
        }

        return $pdf->stream($filename);
    }

    // ==================== REPORTES HISTÓRICOS ====================
    public function reportsIndex(Request $request)
    {
        $settings = BagCostSetting::getSettings();
        $query = BagProduction::with(['user', 'product.formula.currentVersion', 'shift.machine', 'reviewer', 'lifter'])
            ->orderBy('recorded_at', 'desc');

        if ($request->filled('start_date')) {
            $query->whereDate('recorded_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('recorded_at', '<=', $request->end_date);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('machine_id')) {
            $query->whereHas('shift', function ($q) use ($request) {
                $q->where('machine_id', $request->machine_id);
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $allProductions = $query->get();

        $groupedByDay = $allProductions->groupBy(function ($item) {
            return $item->recorded_at ? $item->recorded_at->format('Y-m-d') : 'Sin Fecha';
        });

        $users = User::all();
        $products = BagProduct::all();
        $allMachines = BagMachine::where('is_active', true)->orderBy('name')->get();

        $totalKg = (float)$allProductions->sum('weight');
        $totalPkgs = (float)$allProductions->sum('quantity');

        // Cálculo de KPIs Financieros del Reporte
        $totalIncome = 0.0;
        $totalRawCost = 0.0;
        $uniqueShiftIds = [];

        foreach ($allProductions as $prod) {
            if ($prod->bag_shift_id) {
                $uniqueShiftIds[$prod->bag_shift_id] = true;
            }
            $pModel = $prod->product;
            if (!$pModel) continue;

            $qty = (float)$prod->quantity;
            $weight = (float)$prod->weight;
            $unitPrice = (float)($pModel->price > 0 ? $pModel->price : $pModel->simulateFactoryPriceFromDailyTarget());

            if ($pModel->is_variable_quantity) {
                $totalIncome += ($weight * $unitPrice);
                $totalRawCost += ($pModel->calculateRawMaterialCost() * $weight);
            } else {
                $totalIncome += ($qty * $unitPrice);
                $totalRawCost += ($qty * $pModel->calculateRawMaterialCost());
            }
        }

        $shiftFixedRate = (float)$settings->shift_fixed_cost;
        $totalFixedCost = count($uniqueShiftIds) * $shiftFixedRate;
        $totalCost = $totalRawCost + $totalFixedCost;
        $netProfit = $totalIncome - $totalCost;
        $marginPercent = $totalIncome > 0 ? round(($netProfit / $totalIncome) * 100.0, 2) : 0.0;

        $financials = [
            'total_income'     => $totalIncome,
            'total_raw_cost'   => $totalRawCost,
            'total_fixed_cost' => $totalFixedCost,
            'total_cost'       => $totalCost,
            'net_profit'       => $netProfit,
            'margin_percent'   => $marginPercent,
            'total_shifts'     => count($uniqueShiftIds),
        ];

        return view('reports.index', compact('groupedByDay', 'users', 'products', 'allMachines', 'totalKg', 'totalPkgs', 'allProductions', 'financials', 'settings'));
    }

    public function reportsPdf(Request $request)
    {
        $settings = BagCostSetting::getSettings();
        $query = BagProduction::with(['user', 'product.formula.currentVersion', 'shift.machine', 'reviewer', 'lifter'])
            ->orderBy('recorded_at', 'desc');

        if ($request->filled('start_date')) {
            $query->whereDate('recorded_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('recorded_at', '<=', $request->end_date);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('machine_id')) {
            $query->whereHas('shift', function ($q) use ($request) {
                $q->where('machine_id', $request->machine_id);
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $allProductions = $query->get();

        $groupedByDay = $allProductions->groupBy(function ($item) {
            return $item->recorded_at ? $item->recorded_at->format('Y-m-d') : 'Sin Fecha';
        });

        $totalKg = (float)$allProductions->sum('weight');
        $totalPkgs = (float)$allProductions->sum('quantity');

        // Cálculo de KPIs Financieros para el PDF
        $totalIncome = 0.0;
        $totalRawCost = 0.0;
        $uniqueShiftIds = [];

        foreach ($allProductions as $prod) {
            if ($prod->bag_shift_id) {
                $uniqueShiftIds[$prod->bag_shift_id] = true;
            }
            $pModel = $prod->product;
            if (!$pModel) continue;

            $qty = (float)$prod->quantity;
            $weight = (float)$prod->weight;
            $unitPrice = (float)($pModel->price > 0 ? $pModel->price : $pModel->simulateFactoryPriceFromDailyTarget());

            if ($pModel->is_variable_quantity) {
                $totalIncome += ($weight * $unitPrice);
                $totalRawCost += ($pModel->calculateRawMaterialCost() * $weight);
            } else {
                $totalIncome += ($qty * $unitPrice);
                $totalRawCost += ($qty * $pModel->calculateRawMaterialCost());
            }
        }

        $shiftFixedRate = (float)$settings->shift_fixed_cost;
        $totalFixedCost = count($uniqueShiftIds) * $shiftFixedRate;
        $totalCost = $totalRawCost + $totalFixedCost;
        $netProfit = $totalIncome - $totalCost;
        $marginPercent = $totalIncome > 0 ? round(($netProfit / $totalIncome) * 100.0, 2) : 0.0;

        $financials = [
            'total_income'     => $totalIncome,
            'total_raw_cost'   => $totalRawCost,
            'total_fixed_cost' => $totalFixedCost,
            'total_cost'       => $totalCost,
            'net_profit'       => $netProfit,
            'margin_percent'   => $marginPercent,
            'total_shifts'     => count($uniqueShiftIds),
        ];

        return view('reports.pdf', compact('groupedByDay', 'totalKg', 'totalPkgs', 'allProductions', 'financials', 'settings'));
    }

    // ==================== NÓMINA Y RENDIMIENTO POR METAS ====================
    public function payrollIndex(Request $request)
    {
        $startDate = $request->filled('start_date')
            ? Carbon::parse($request->start_date)->startOfDay()
            : now()->startOfWeek(Carbon::MONDAY)->startOfDay();

        $endDate = $request->filled('end_date')
            ? Carbon::parse($request->end_date)->endOfDay()
            : now()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        $hasRoleCol = \Illuminate\Support\Facades\Schema::hasColumn('users', 'role');
        $roleField = $hasRoleCol ? 'role' : 'profile';

        $operators = User::where(function ($q) use ($roleField) {
            $q->where($roleField, 'like', '%operario%')
              ->orWhere($roleField, 'like', '%operator%');
        })->get();

        if ($operators->isEmpty()) {
            $operators = User::all();
        }

        $payrollData = $operators->map(function ($op) use ($startDate, $endDate) {
            $weekly = $op->getWeeklyEarnings($startDate, $endDate);
            return [
                'operator' => $op,
                'weekly'   => $weekly,
            ];
        });

        $incompleteFractions = BagProduction::where('is_package_completed', false)
            ->where('labor_retained_amount', '>', 0)
            ->whereBetween('recorded_at', [$startDate, $endDate])
            ->with(['user', 'product', 'machine', 'shift.machine'])
            ->orderBy('recorded_at', 'desc')
            ->get();

        return view('bag_factory.payroll', compact('startDate', 'endDate', 'payrollData', 'incompleteFractions'));
    }

    // ==================== ESTACIÓN WEB DE OPERARIOS (CARGA RÁPIDA & PESAJE POR LOTES) ====================
    public function operatorStation(Request $request)
    {
        $user = Auth::user();

        // Si es admin/supervisor y desea ver la estación de otro operario:
        if ($user->isOperator()) {
            $targetUser = $user;
        } else {
            if ($request->filled('operator_id')) {
                $targetUserId = (int)$request->operator_id;
                session(['last_supervised_operator_id' => $targetUserId]);
            } elseif (session()->has('last_supervised_operator_id')) {
                $targetUserId = (int)session('last_supervised_operator_id');
            } else {
                $targetUserId = $user->id;
            }
            $targetUser = User::find($targetUserId) ?: $user;
        }

        // Buscar turno activo del operario objetivo
        $activeShift = BagShift::where('user_id', $targetUser->id)
            ->where('status', 'open')
            ->with(['machine', 'productions.product'])
            ->latest()
            ->first();

        // Catálogo de máquinas activas
        $machines = BagMachine::where('is_active', true)->orderBy('name')->get();

        // Catálogo de productos activos
        $products = BagProduct::where('is_active', true)
            ->orderBy('name')
            ->get([
                'id', 'name', 'sku', 'sale_unit', 'unit_weight_kg', 'real_total_weight_kg',
                'millar_per_bulto', 'target_units_per_shift', 'is_variable_quantity',
                'width_inch', 'length_inch', 'gusset_cm', 'gauge_caliber', 'material_type'
            ]);

        // Producciones del turno actual
        $shiftProductions = collect();
        $totalEarnedUsd = 0.00;
        $combinedProgressPercent = 0.00;
        $totalUnits = 0.00;
        $totalWeightKg = 0.00;

        if ($activeShift) {
            $shiftProductions = BagProduction::where('bag_shift_id', $activeShift->id)
                ->with(['product', 'machine'])
                ->latest('recorded_at')
                ->get();

            // 1. Ganancia acumulada en USD
            $totalEarnedUsd = round((float)$shiftProductions->sum('labor_earned_amount'), 2);

            // 2. Kilos y unidades totales
            $totalUnits = round((float)$shiftProductions->sum('quantity'), 2);
            $totalWeightKg = round((float)$shiftProductions->sum('weight'), 2);

            // 3. Cumplimiento de meta combinada multimedida
            $prodGroups = $shiftProductions->groupBy('product_id');
            $accumulatedFraction = 0.0;

            foreach ($prodGroups as $prodId => $items) {
                $product = $items->first()->product;
                if (!$product) continue;

                $target = (float)($product->target_units_per_shift ?: 5);
                $qtyProduced = (float)$items->sum('quantity');

                if ($target > 0) {
                    $accumulatedFraction += ($qtyProduced / $target);
                }
            }

            $combinedProgressPercent = round($accumulatedFraction * 100.0, 1);
        }

        // Operarios para selector de supervisión (si es admin o supervisor)
        $operatorsList = collect();
        if (!$user->isOperator()) {
            $hasRoleCol = \Illuminate\Support\Facades\Schema::hasColumn('users', 'role');
            $roleField = $hasRoleCol ? 'role' : 'profile';
            $operatorsList = User::where(function ($q) use ($roleField) {
                $q->where($roleField, 'like', '%operario%')
                  ->orWhere($roleField, 'like', '%operator%');
            })->orderBy('name')->get();
        }

        $isExtrusionMachine = (bool)($activeShift && $activeShift->machine && $activeShift->machine->type === 'extrusora');
        $mountedBobina = $activeShift?->mounted_bobina;

        // Para la selladora, el catálogo de productos disponibles son BOLSAS TERMINADAS (no bobinas intermedias)
        $finishedBagProducts = $products->filter(function ($p) {
            $upperName = strtoupper($p->name ?? '');
            $upperCat = strtoupper($p->category ?? '');
            $upperUnit = strtoupper($p->sale_unit ?? '');
            $isBobina = (bool)($p->is_variable_quantity 
                || in_array($upperUnit, ['BOBINA', 'ROLLO', 'KG'])
                || str_contains($upperCat, 'BOBINA')
                || str_contains($upperCat, 'MANGA')
                || str_contains($upperName, 'BOBINA')
                || str_contains($upperName, 'MANGA')
                || (float)$p->effective_width_cm <= 0);
            return !$isBobina;
        })->values();

        $sealingCatalog = $isExtrusionMachine ? $products : $finishedBagProducts;

        // Catálogo serializado para el buscador inteligente reactivo
        $targetDailySalary = (float)($targetUser->daily_salary ?: 15.0);
        $productsCatalog = $sealingCatalog->map(function ($p) use ($targetDailySalary) {
            $target = (int)($p->target_units_per_shift ?: 5);
            $tariff = $target > 0 ? ($targetDailySalary / $target) : 0.0;
            return [
                'id'          => $p->id,
                'name'        => $p->name,
                'sku'         => $p->sku ?? '',
                'category'    => $p->category ?? '',
                'sale_unit'   => $p->sale_unit ?? '',
                'theoretical' => (float)($p->unit_weight_kg > 0 ? $p->unit_weight_kg : 1.0),
                'target'      => $target,
                'millar'      => (float)($p->millar_per_bulto ?: 1),
                'is_variable' => (bool)$p->is_variable_quantity,
                'width_cm'    => (float)$p->effective_width_cm,
                'gusset_cm'   => (float)($p->gusset_cm ?? 0),
                'has_gusset'  => (bool)$p->effective_has_gusset,
                'caliber'     => (float)($p->gauge_caliber ?? 0),
                'material'    => $p->effective_material_type,
                'tariff'      => round($tariff, 2),
            ];
        })->values();

        $productsCatalogJson = json_encode($productsCatalog);

        // Fórmulas de mezcla activas para extrusión
        $formulas = ProductionFormula::where('is_active', true)->orderBy('name')->get();

        // Bobinas disponibles para sellado (WIP de Extrusión)
        $availableBobinas = BagProduction::with(['product', 'user', 'shift.machine'])
            ->where(function ($q) {
                $q->where('status', 'pending_review')
                  ->orWhere('status', 'approved');
            })
            ->where('is_waste_record', false)
            ->where(function ($q) {
                $q->whereHas('product', function ($pq) {
                    $pq->where('category', 'like', '%Bobina%')
                      ->orWhere('category', 'like', '%Manga%')
                      ->orWhere('sale_unit', 'BOBINA')
                      ->orWhere('is_variable_quantity', true);
                })
                ->orWhere('metadata->roll_destination', 'sealing');
            })
            ->where(function ($q) {
                // Que no esté explícitamente marcada como venta directa
                $q->whereNull('metadata->roll_destination')
                  ->orWhere('metadata->roll_destination', '!=', 'direct_sale');
            })
            ->where(function ($q) {
                // Que no esté marcada explícitamente como consumida
                $q->whereNull('metadata->is_consumed')
                  ->orWhere('metadata->is_consumed', false);
            })
            ->orderBy('recorded_at', 'desc')
            ->take(30)
            ->get()
            ->filter(function ($bob) {
                return $bob->remaining_weight > 0.05;
            })
            ->values();

        // Productos de bolsas terminadas compatibles con la bobina montada
        $compatibleProducts = collect();
        if ($mountedBobina) {
            $compatibleProducts = $finishedBagProducts->filter(fn($p) => $p->isCompatibleWithBobina($mountedBobina))->values();
        }

        return view('bag_factory.operator_station', compact(
            'user',
            'targetUser',
            'activeShift',
            'machines',
            'products',
            'productsCatalogJson',
            'formulas',
            'shiftProductions',
            'totalEarnedUsd',
            'combinedProgressPercent',
            'totalUnits',
            'totalWeightKg',
            'operatorsList',
            'isExtrusionMachine',
            'availableBobinas',
            'mountedBobina',
            'compatibleProducts'
        ));
    }

    public function operatorStoreBatch(Request $request)
    {
        $request->validate([
            'product_id'            => 'nullable|exists:bag_products,id',
            'quantity'              => 'nullable|numeric|min:0',
            'weight'                => 'nullable|numeric|min:0',
            'machine_id'            => 'nullable|exists:bag_machines,id',
            'production_formula_id' => 'nullable|exists:production_formulas,id',
            'waste_weight_kg'       => 'nullable|numeric|min:0',
            'is_waste_record'       => 'nullable|boolean',
            'print_mode'            => 'nullable|string|in:save_only,direct_print',
            'operator_id'           => 'nullable|exists:users,id',
        ]);

        $user = Auth::user();
        $targetUserId = (!$user->isOperator() && $request->filled('operator_id'))
            ? (int)$request->operator_id
            : $user->id;
        $targetUser = User::find($targetUserId) ?: $user;
        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUser->id] : [];

        // Obtener o abrir turno activo del usuario objetivo
        $shift = BagShift::where('user_id', $targetUser->id)
            ->where('status', 'open')
            ->first();

        if (!$shift) {
            $machineId = $request->machine_id ?: BagMachine::where('is_active', true)->value('id');
            $shift = BagShift::create([
                'user_id'    => $targetUser->id,
                'machine_id' => $machineId,
                'shift_type' => 'diurno',
                'start_time' => now(),
                'status'     => 'open',
                'sync_id'    => 'SHIFT-WEB-' . Str::uuid(),
            ]);
        }

        $machineId = $request->machine_id ?: $shift->machine_id;
        $isWasteRecord = (bool)$request->boolean('is_waste_record');
        $wasteWeight = (float)($request->waste_weight_kg ?: 0);
        $formulaId = $request->filled('production_formula_id') ? (int)$request->production_formula_id : null;

        $isExtrusionDirect = $request->boolean('is_extrusion_direct') || ($request->filled('extrusion_width_cm') && (float)$request->extrusion_width_cm > 0);

        // --- FLUJO ESPECIAL: REGISTRO DE MERMA / PURGA / DEFECTO ---
        if ($isWasteRecord || ($wasteWeight > 0 && !$request->filled('product_id') && !$isExtrusionDirect)) {
            $wasteKg = $wasteWeight > 0 ? $wasteWeight : (float)$request->weight;
            $wasteType = $request->get('waste_type', 'purga_calibracion_extrusion');
            $wasteNotes = trim((string)$request->get('waste_notes', ''));

            // Si hay bobina montada o especificada en el request (selladoras)
            $sourceBobinaId = $request->filled('source_bobina_id')
                ? (int)$request->source_bobina_id
                : $shift->mounted_bobina_id;

            $meta = [
                'waste_type'            => $wasteType,
                'waste_notes'           => $wasteNotes,
                'production_formula_id' => $formulaId,
                'recorded_by'           => $user->name,
            ];

            if ($sourceBobinaId) {
                $sourceBob = BagProduction::find($sourceBobinaId);
                if ($sourceBob) {
                    $meta['source_bobina_id'] = $sourceBob->id;
                    $meta['source_bobina_batch'] = $sourceBob->effective_batch_code;
                    $meta['source_bobina_operator'] = $sourceBob->user?->name;
                    $meta['source_bobina_machine'] = $sourceBob->shift?->machine?->name;
                    $meta['source_bobina_product'] = $sourceBob->product?->name;
                }
            }

            if ($formulaId && $wasteKg > 0 && ($wasteType === 'purga_calibracion_extrusion' || !$sourceBobinaId)) {
                $deductions = $this->deductRawMaterialsFromPlanta($formulaId, $wasteKg);
                if (!empty($deductions)) {
                    $meta['raw_material_deductions'] = $deductions;
                }
            }

            $production = BagProduction::create([
                'bag_shift_id'             => $shift->id,
                'user_id'                  => $targetUser->id,
                'product_id'               => $request->product_id ?: null,
                'production_formula_id'    => $formulaId,
                'machine_id'               => $machineId,
                'quantity'                 => 0,
                'weight'                   => 0,
                'original_weight'          => 0,
                'waste_weight_kg'          => $wasteKg,
                'is_waste_record'          => true,
                'recorded_at'              => now(),
                'status'                   => 'pending_review',
                'is_printed'               => false,
                'weight_quality_grade'     => 'MERMA',
                'weight_deviation_percent' => 0,
                'completed_packages_count' => 0,
                'fractional_units'         => 0,
                'is_package_completed'     => false,
                'labor_earned_amount'      => 0.00,
                'labor_retained_amount'    => 0.00,
                'qr_code'                  => 'WASTE-' . strtoupper(Str::random(10)),
                'sync_id'                  => 'PROD-WASTE-' . Str::uuid(),
                'metadata'                 => $meta,
            ]);

            $labelMsg = ($wasteType === 'defecto_extrusion')
                ? "⚠️ Merma por DEFECTO DE EXTRUSIÓN de {$wasteKg} Kg registrada (descontada del saldo de la bobina montada)."
                : (($wasteType === 'merma_operativa_sellado')
                    ? "✂️ Merma de calibración de selladora de {$wasteKg} Kg registrada."
                    : "⚠️ Merma/Purga de extrusión de {$wasteKg} Kg registrada correctamente.");

            return redirect()->route('operator.station', $redirectParams)->with('warning', $labelMsg);
        }

        // --- FLUJO ESPECIAL EXTRUSIÓN DIRECTA: BOBINA DE MANGA CONTINUA ---
        $isExtrusionDirect = $request->boolean('is_extrusion_direct') || ($request->filled('extrusion_width_cm') && (float)$request->extrusion_width_cm > 0);

        if ($isExtrusionDirect) {
            $widthCm = round((float)$request->extrusion_width_cm, 1);
            $hasGusset = $request->get('extrusion_has_gusset') === '1' || $request->boolean('extrusion_has_gusset');
            $gussetCm = $hasGusset ? round((float)($request->extrusion_gusset_cm ?: 0), 1) : 0.0;
            $inputCaliber = (float)($request->extrusion_caliber ?: 3.0);
            if ($inputCaliber > 0 && $inputCaliber < 0.1) {
                $c1000 = $inputCaliber * 1000;
                $c10000 = $inputCaliber * 10000;
                $caliber = ($c1000 >= 1 && fmod($c1000, 1.0) == 0) ? $c1000 : $c10000;
            } else {
                $caliber = $inputCaliber;
            }
            $rawMatType = trim($request->extrusion_material_type ?: 'Baja Densidad');
            $isAlta = (stripos($rawMatType, 'ALTA') !== false || stripos($rawMatType, 'HDPE') !== false);
            $matLabel = $isAlta ? 'Alta Densidad' : 'Baja Densidad';
            $matCode = $isAlta ? 'ALTA' : 'BAJA';
            $fullMatType = $matLabel . ($hasGusset ? ' Con Fuelle' : ' Plana');

            $formattedCal = (fmod($caliber, 1.0) == 0) ? (int)$caliber : round($caliber, 1);
            $calStr = str_replace('.', '_', (string)$formattedCal);
            $fmtCode = $hasGusset ? ('-F' . str_replace('.', '_', (string)$gussetCm)) : '-PL';
            $widthStr = str_replace('.', '_', (string)$widthCm);

            // Generar o reutilizar el producto técnico de bobina para esta especificación incluyendo Material
            $mangaSku = "BOB-{$matCode}-{$widthStr}-C{$calStr}{$fmtCode}";
            $mangaName = "BOBINA MANGA {$matCode} {$widthCm} CM C-{$formattedCal}" . ($hasGusset ? " (FUELLE {$gussetCm} CM)" : " PLANA");

            $product = BagProduct::firstOrCreate(
                ['sku' => $mangaSku],
                [
                    'name'                  => $mangaName,
                    'category'              => 'Bobina Extrusión',
                    'material_type'         => $fullMatType,
                    'width_inch'            => $widthCm,
                    'gusset_cm'             => $gussetCm,
                    'gauge_caliber'         => $caliber,
                    'unit_weight_kg'        => 25.0,
                    'millar_per_bulto'      => 1.0,
                    'sale_unit'             => 'BOBINA',
                    'is_variable_quantity'  => true,
                    'is_active'             => true,
                    'production_formula_id' => $formulaId,
                    'target_units_per_shift'=> 5,
                ]
            );

            // Asegurar que si ya existía mantenga sus dimensiones y material actualizados
            if ((float)$product->width_inch !== $widthCm 
                || (float)$product->gusset_cm !== $gussetCm 
                || (float)$product->gauge_caliber !== (float)$caliber
                || $product->material_type !== $fullMatType
                || $product->name !== $mangaName) {
                $product->update([
                    'name'          => $mangaName,
                    'material_type' => $fullMatType,
                    'width_inch'    => $widthCm,
                    'gusset_cm'     => $gussetCm,
                    'gauge_caliber' => $caliber,
                ]);
            }
        } else {
            // --- FLUJO ESTÁNDAR: PRODUCTO SELECCIONADO ---
            if (!$request->filled('product_id')) {
                return redirect()->route('operator.station', $redirectParams)->with('error', 'Debe seleccionar una medida o producto para registrar la producción.');
            }

            $product = BagProduct::findOrFail($request->product_id);
        }

        $qty = max(0.01, (float)($request->quantity ?: 1));
        $weight = max(0.01, (float)$request->weight);

        // Si no se envió fórmula explícita en el request, heredar la fórmula asociada al producto si tiene
        if (!$formulaId && $product->production_formula_id) {
            $formulaId = $product->production_formula_id;
        }

        // Auto-sanitización si ingresó en gramos (> 500g y producto estándar)
        if ($weight >= 500 && !$product->is_variable_quantity) {
            $weight = round($weight / 1000, 4);
        }

        $breakdown = $product->calculateBreakdown($qty);
        $completedCount = (float)$breakdown['completed_packages'];
        $fractionalUnits = (float)$breakdown['fractional_units'];
        $isCompleted = (bool)$breakdown['is_package_completed'];

        $grading = $product->calculateWeightQualityGrade($weight, $completedCount, $fractionalUnits);
        $grade = $grading['grade'];
        $devPercent = $grading['deviation_percent'];

        // Tarifa laboral y ganancia en USD usando targetUser
        $tariffs = $targetUser->calculateLaborTariff($product);
        $packageTariff = (float)$tariffs['package_tariff'];
        $fractionTariff = (float)$tariffs['fraction_tariff'];

        if ($targetUser->pay_partial_packages) {
            $laborEarned = round(($completedCount * $packageTariff) + ($fractionalUnits * $fractionTariff), 2);
            $laborRetained = 0.00;
        } else {
            $earnedForCompleted = round($completedCount * $packageTariff, 2);
            $retainedForFraction = round($fractionalUnits * $fractionTariff, 2);
            $laborEarned = round($earnedForCompleted + $retainedForFraction, 2);
            $laborRetained = $retainedForFraction;
        }

        $snapshot = [
            'product_name'            => $product->name,
            'sku'                     => $product->sku,
            'unit_weight_kg'          => (float)($product->unit_weight_kg ?? 0),
            'millar_per_bulto'        => (float)($product->millar_per_bulto ?? 1),
            'target_units_per_shift'  => (int)($product->target_units_per_shift ?? 5),
            'cost_per_kg_snapshot'    => (float)$product->getEffectivePricePerKg(),
            'factory_price_snapshot'  => (float)($product->price ?? 0),
            'applied_daily_salary'    => (float)$targetUser->daily_salary,
            'applied_package_tariff'  => $packageTariff,
            'applied_fraction_tariff' => $fractionTariff,
            'batch_entry_mode'        => 'multi_pack_scale',
            'average_weight_per_unit' => $qty > 0 ? round($weight / $qty, 4) : $weight,
            'production_formula_id'   => $formulaId,
            'waste_weight_kg'         => $wasteWeight,
        ];

        $isBobinaProduction = ($product->is_variable_quantity || in_array(strtoupper($product->sale_unit ?? ''), ['BOBINA', 'KG', 'ROLLO']) || $isExtrusionDirect);
        $rollDestination = $request->get('roll_destination', 'sealing'); // 'sealing' o 'direct_sale'

        $metadataPayload = [
            'snapshot' => $snapshot,
        ];

        if ($isBobinaProduction) {
            $metadataPayload['roll_destination'] = $rollDestination;
            $metadataPayload['rolls'] = [
                [
                    'weight' => (float)$weight,
                    'color'  => $product->material_type ?? '',
                    'batch'  => 'L' . now()->format('ymd') . '-' . ($shift->machine?->code ?? 'EXT01'),
                ]
            ];
        }

        // Detectar bobina fuente para selladoras
        $sourceBobinaId = null;
        if (!$isBobinaProduction) {
            $sourceBobinaId = $request->filled('source_bobina_id')
                ? (int)$request->source_bobina_id
                : $shift->mounted_bobina_id;
        }

        if ($sourceBobinaId) {
            $sourceBob = BagProduction::find($sourceBobinaId);
            if ($sourceBob) {
                // Validación estricta de compatibilidad industrial
                $compError = $product->getBobinaCompatibilityError($sourceBob);
                if ($compError) {
                    return redirect()->route('operator.station', $redirectParams)->with('error', "⛔ Incompatibilidad Industrial: {$compError}");
                }

                $metadataPayload['source_bobina_id'] = $sourceBob->id;
                $metadataPayload['source_bobina_batch'] = $sourceBob->effective_batch_code;
                $metadataPayload['source_bobina_operator'] = $sourceBob->user?->name;
                $metadataPayload['source_bobina_product'] = $sourceBob->product?->name;
            }
        }

        // Descuento automático en tiempo real de Planta Tolva por receta activa
        if ($isBobinaProduction && $formulaId) {
            $totalExtrusionKg = $weight + $wasteWeight;
            if ($totalExtrusionKg > 0) {
                $deductions = $this->deductRawMaterialsFromPlanta($formulaId, $totalExtrusionKg);
                if (!empty($deductions)) {
                    $metadataPayload['raw_material_deductions'] = $deductions;
                }
            }
        }

        $isDirectPrint = ($request->get('print_mode') === 'direct_print');

        $production = BagProduction::create([
            'bag_shift_id'             => $shift->id,
            'user_id'                  => $targetUser->id,
            'product_id'               => $product->id,
            'production_formula_id'    => $formulaId,
            'machine_id'               => $machineId,
            'quantity'                 => $qty,
            'weight'                   => $weight,
            'original_weight'          => $weight,
            'waste_weight_kg'          => $wasteWeight,
            'is_waste_record'          => false,
            'recorded_at'              => now(),
            'status'                   => 'pending_review',
            'is_printed'               => $isDirectPrint,
            'printed_at'               => $isDirectPrint ? now() : null,
            'weight_quality_grade'     => $grade,
            'weight_deviation_percent' => $devPercent,
            'completed_packages_count' => $completedCount,
            'fractional_units'         => $fractionalUnits,
            'is_package_completed'     => $isCompleted,
            'labor_earned_amount'      => $laborEarned,
            'labor_retained_amount'    => $laborRetained,
            'qr_code'                  => 'PKG-' . strtoupper(Str::random(10)),
            'sync_id'                  => 'PROD-WEB-' . Str::uuid(),
            'metadata'                 => $metadataPayload,
        ]);

        $unitLabel = $product->is_variable_quantity ? "bobina(s)" : "millares";
        $wasteFeedback = $wasteWeight > 0 ? " (+ {$wasteWeight} Kg de purga/merma)" : "";
        $successMsg = "Pesaje de {$qty} {$unitLabel} registrado correctamente ({$production->weight_grade_label}){$wasteFeedback}";

        $this->triggerAsyncCloudSync();

        if ($isDirectPrint) {
            session()->flash('success', $successMsg);
            $ticketParams = [
                'id'          => $production->id,
                'scope'       => 'bulto',
                'auto_print'  => 1,
                'return_to'   => 'operator',
            ];
            if (!$user->isOperator() && $request->filled('operator_id')) {
                $ticketParams['operator_id'] = $targetUser->id;
            }
            return redirect()->route('ticket', $ticketParams);
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUser->id] : [];
        return redirect()->route('operator.station', $redirectParams)->with('success', $successMsg);
    }

    public function operatorUpdateBatch(Request $request, $id)
    {
        $prod = BagProduction::with(['shift', 'product'])->findOrFail($id);
        $user = Auth::user();

        // Candado de Seguridad Industrial:
        // Si no es admin y ya fue impreso, no puede modificarlo
        if ($user->role !== 'admin' && $prod->is_printed) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este pesaje ya fue impreso y sellado con etiqueta física. Comuníquese con el Jefe de Operaciones para solicitar una corrección.',
                ], 403);
            }
            return redirect()->back()->with('error', 'Este pesaje ya fue impreso y sellado con etiqueta física. Comuníquese con el Jefe de Operaciones para solicitar una corrección.');
        }

        // Si no es admin y no es el dueño del registro
        if ($user->role !== 'admin' && $prod->user_id !== $user->id) {
            abort(403, 'No tiene permiso para modificar este pesaje.');
        }

        $request->validate([
            'product_id' => 'nullable|exists:bag_products,id',
            'quantity'   => 'required|numeric|min:0.01',
            'weight'     => 'required|numeric|min:0.01',
        ]);

        if ($request->filled('product_id')) {
            $prod->product_id = (int)$request->product_id;
        }

        $qty = (float)$request->quantity;
        $weight = (float)$request->weight;
        $product = $prod->product;

        if ($weight >= 500 && $product && !$product->is_variable_quantity) {
            $weight = round($weight / 1000, 4);
        }

        $prod->quantity = $qty;
        $prod->weight = $weight;
        $prod->save();

        // Recalcular métricas laborales y de calidad
        $prod->recalculateLaborAndQuality();

        // Recalcular finanzas del turno
        $prod->shift?->recalculateFinancials();

        $this->triggerAsyncCloudSync();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Pesaje actualizado correctamente ({$prod->weight_grade_label})",
                'production' => $prod->fresh(),
            ]);
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $prod->user_id] : [];
        return redirect()->route('operator.station', $redirectParams)->with('success', "Pesaje actualizado correctamente ({$prod->weight_grade_label})");
    }

    public function operatorDestroyBatch(Request $request, $id)
    {
        $prod = BagProduction::with('shift')->findOrFail($id);
        $user = Auth::user();

        // Candado de Seguridad Industrial:
        $canBypassLock = ($user->isAdmin() || $user->isSuperAdmin() || $user->isSupervisor());

        if (!$canBypassLock && $prod->is_printed) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este pesaje ya fue impreso y sellado con etiqueta física. Comuníquese con el Administrador o Supervisor para anularlo.',
                ], 403);
            }
            return redirect()->back()->with('error', 'Este pesaje ya fue impreso y sellado con etiqueta física. Comuníquese con el Administrador o Supervisor para anularlo.');
        }

        // Si no es admin/supervisor y no es el dueño del registro
        if (!$canBypassLock && (int)$prod->user_id !== (int)$user->id) {
            abort(403, 'No tiene permiso para eliminar este pesaje.');
        }

        $shift = $prod->shift;
        $prodOwnerId = $prod->user_id;
        $qty = $prod->quantity;

        // Restaurar materias primas deducidas automáticamente si existían
        $deductions = $prod->metadata['raw_material_deductions'] ?? [];
        if (is_array($deductions) && !empty($deductions)) {
            foreach ($deductions as $d) {
                $matId = (int)($d['raw_material_id'] ?? 0);
                $kg = (float)($d['quantity_kg'] ?? 0);
                if ($matId > 0 && $kg > 0) {
                    $stock = RawMaterialStock::getOrCreate($matId, 'planta');
                    $newKg = (float)$stock->total_kg + $kg;
                    $stock->update([
                        'total_kg'    => $newKg,
                        'sacos_count' => round($newKg / 25.0, 2),
                    ]);
                }
            }
        }

        $prod->delete();

        $shift?->recalculateFinancials();

        $this->triggerAsyncCloudSync();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Pesaje pre-cargado de {$qty} millares eliminado correctamente.",
            ]);
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $prodOwnerId] : [];
        return redirect()->route('operator.station', $redirectParams)->with('success', "Pesaje pre-cargado de {$qty} millares eliminado correctamente.");
    }

    public function operatorOpenShift(Request $request)
    {
        $request->validate([
            'machine_id'  => 'required|exists:bag_machines,id',
            'shift_type'  => 'nullable|in:diurno,nocturno',
            'operator_id' => 'nullable|exists:users,id',
        ]);

        $user = Auth::user();
        $targetUserId = (!$user->isOperator() && $request->filled('operator_id'))
            ? (int)$request->operator_id
            : $user->id;

        $existing = BagShift::where('user_id', $targetUserId)->where('status', 'open')->first();
        if ($existing) {
            $existing->update(['machine_id' => $request->machine_id]);
            $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUserId] : [];
            return redirect()->route('operator.station', $redirectParams)->with('info', 'Turno activo continuado en máquina seleccionada.');
        }

        BagShift::create([
            'user_id'    => $targetUserId,
            'machine_id' => $request->machine_id,
            'shift_type' => $request->shift_type ?: 'diurno',
            'start_time' => now(),
            'status'     => 'open',
            'sync_id'    => 'SHIFT-WEB-' . Str::uuid(),
        ]);

        $this->triggerAsyncCloudSync();

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUserId] : [];
        return redirect()->route('operator.station', $redirectParams)->with('success', 'Turno iniciado correctamente.');
    }

    public function operatorCloseShift(Request $request)
    {
        $request->validate([
            'shift_id'    => 'required|exists:bag_shifts,id',
            'operator_id' => 'nullable|exists:users,id',
        ]);

        $user = Auth::user();
        $query = BagShift::where('id', $request->shift_id);

        // Si es operario, solo puede cerrar su propio turno. Si es admin, puede cerrar el turno que supervisa.
        if ($user->isOperator()) {
            $query->where('user_id', $user->id);
        }

        $shift = $query->firstOrFail();

        $shift->update([
            'status'   => 'closed',
            'end_time' => now(),
        ]);

        $syncMsg = '';
        try {
            $syncService = app(CloudSyncService::class);
            $syncResult = $syncService->syncAll();
            if (!empty($syncResult['success'])) {
                $syncMsg = ' ☁️ Sincronizado con el VPS con éxito. Puede apagar el equipo con seguridad.';
            } else {
                $syncMsg = ' ⚠️ Turno guardado localmente (Sin conexión con VPS). Se sincronizará automáticamente.';
            }
        } catch (\Exception $e) {
            $syncMsg = ' ⚠️ Turno guardado localmente (Sin conexión con VPS).';
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id'))
            ? ['operator_id' => $shift->user_id]
            : [];

        return redirect()->route('operator.station', $redirectParams)->with('success', 'Turno cerrado con éxito.' . $syncMsg);
    }

    /**
     * Devuelve el estado de sincronización con la nube para el semáforo de la UI
     */
    public function cloudSyncStatus(CloudSyncService $syncService)
    {
        $lastSync = $syncService->getLastSyncTime();
        $pending = $syncService->getPendingCount();
        $isCloud = $syncService->getNodeRole() === 'cloud';

        return response()->json([
            'pending_count' => $pending,
            'last_sync'     => $lastSync ? $lastSync->diffForHumans() : ($isCloud ? 'Esperando conexión de planta' : 'Nunca'),
            'last_sync_at'  => $lastSync ? $lastSync->format('d/m/Y H:i') : null,
            'node_role'     => $syncService->getNodeRole(),
            'is_cloud'      => $isCloud,
        ]);
    }

    /**
     * Dispara una sincronización manual a demanda desde la interfaz de usuario
     */
    public function cloudSyncManual(Request $request, CloudSyncService $syncService)
    {
        $force = $request->has('force') ? $request->boolean('force') : true;
        $result = $syncService->syncAll($force);
        return response()->json($result);
    }

    /**
     * Ciclo automático incremental en segundo plano (liviano, sin force:true) con lock y cooldown
     */
    public function cloudSyncTick(CloudSyncService $syncService)
    {
        if ($syncService->getNodeRole() === 'cloud' || !CloudSyncService::isEnabled()) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'message' => 'Auto-sync incremental omitido en este nodo.',
            ]);
        }

        $lastTick = Cache::get('cloud_sync_last_tick_at');
        if (is_numeric($lastTick) && (time() - (int) $lastTick) < 25) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'message' => 'Auto-sync en cooldown.',
            ]);
        }

        $lock = Cache::lock('cloud_sync_tick_lock', 90);
        if (!$lock->get()) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'message' => 'Sincronización ya en curso.',
            ]);
        }

        try {
            Cache::put('cloud_sync_last_tick_at', time(), 60);
            $result = $syncService->syncAll(false);
            return response()->json($result);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ejecuta la actualización segura del sistema desde GitHub vía web (Solo SuperAdmin)
     */
    public function systemUpdate(Request $request, CloudSyncService $syncService, DatabaseBackupService $backupService)
    {
        $user = Auth::user();
        if (!$user || (!$user->isSuperAdmin() && !$user->isAdmin())) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso denegado: Solo el Administrador o Super Administrador puede actualizar el sistema.',
            ], 403);
        }

        $nodeRole = $syncService->getNodeRole();
        $basePath = base_path();
        $outputLogs = [];

        try {
            // 0. Respaldo obligatorio previo de la base de datos
            $outputLogs[] = "0. Generando respaldo preventivo de la base de datos local...";
            $backupResult = $backupService->dumpDatabase();
            if (!$backupResult['success']) {
                throw new \Exception('No se pudo asegurar la base de datos previa: ' . $backupResult['message']);
            }
            $outputLogs[] = "   ✓ Respaldo seguro guardado en: " . $backupResult['filename'] . " (" . $backupResult['size_human'] . ")";

            // Si es nodo local en planta, asegurar los registros pendientes primero
            if ($nodeRole === 'local' && CloudSyncService::isEnabled()) {
                $outputLogs[] = "1. Subiendo pesajes y registros pendientes al VPS...";
                try {
                    $pushResult = $syncService->pushDeltas();
                    $outputLogs[] = "   ✓ " . ($pushResult['message'] ?? 'Deltas procesados.');
                } catch (\Exception $e) {
                    $outputLogs[] = "   ⚠️ Advertencia en subida previa: " . $e->getMessage();
                }
            }

            $gitBin = $this->getGitBinary();
            $phpBin = $this->getPhpBinary();

            // Descargar código oficial desde GitHub
            $outputLogs[] = "2. Descargando última versión de GitHub (main)...";
            $gitFetch = Process::path($basePath)->run("{$gitBin} -c safe.directory=* fetch origin main");
            if (!$gitFetch->successful()) {
                throw new \Exception('Error al contactar GitHub: ' . $gitFetch->errorOutput());
            }

            $gitReset = Process::path($basePath)->run("{$gitBin} -c safe.directory=* reset --hard origin/main");
            if (!$gitReset->successful()) {
                throw new \Exception('Error al aplicar cambios de Git: ' . $gitReset->errorOutput());
            }
            $outputLogs[] = "   ✓ Código actualizado a: " . trim($gitReset->output());

            // Migraciones de Base de Datos
            $outputLogs[] = "3. Aplicando migraciones de base de datos...";
            $updateService = app(UpdateService::class);
            $migrate = Process::path($basePath)->run("{$phpBin} artisan migrate --force");
            if ($migrate->successful()) {
                $outputLogs[] = "   ✓ " . trim($migrate->output());
            } else {
                $outputLogs[] = "   ⚠️ Migración estándar detenida; aplicando migraciones pendientes de fábrica...";
                $applied = $updateService->runPendingFactoryMigrations();
                $outputLogs[] = empty($applied)
                    ? "   ✓ Todas las migraciones de fábrica ya estaban aplicadas."
                    : "   ✓ Migraciones aplicadas: " . implode(', ', $applied);
            }
            if (!app()->runningUnitTests()) {
                $updateService->markVersionMigrated();
            }

            // Limpiar y regenerar cachés
            $outputLogs[] = "4. Optimizando cachés del sistema...";
            Process::path($basePath)->run("{$phpBin} artisan optimize:clear");
            Process::path($basePath)->run("{$phpBin} artisan view:cache");
            $outputLogs[] = "   ✓ Caché de vistas y rutas regenerada.";

            // Registrar tarea programada invisible de sincronización en Windows si aplica (best-effort)
            if (PHP_OS_FAMILY === 'Windows' && $nodeRole === 'local' && !app()->runningUnitTests()) {
                try {
                    $phpExePath = $this->resolvePhpBinaryPath();
                    $vbsPath = $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'run_scheduler_hidden.vbs';
                    $this->writeHiddenSchedulerVbs($vbsPath, $phpExePath, $basePath);
                    $taskCmd = 'wscript.exe //B \"' . str_replace('"', '\"', $vbsPath) . '\"';
                    @shell_exec("schtasks /create /tn \"JSBolsas_CloudSync\" /tr \"{$taskCmd}\" /sc minute /mo 1 /f 2>nul");
                    $outputLogs[] = "   ✓ Tarea programada invisible JSBolsas_CloudSync verificada (VBS/wscript).";
                } catch (\Throwable $e) {
                    Log::warning('No se pudo registrar tarea programada JSBolsas_CloudSync: ' . $e->getMessage());
                }
            }

            // Si es local, descargar datos y catálogos nuevos desde el VPS
            if ($nodeRole === 'local' && CloudSyncService::isEnabled()) {
                $outputLogs[] = "5. Descargando fórmulas y precios nuevos desde el VPS...";
                try {
                    $pullResult = $syncService->pullDeltas();
                    $outputLogs[] = "   ✓ " . ($pullResult['message'] ?? 'Catálogos actualizados.');
                } catch (\Exception $e) {
                    $outputLogs[] = "   ⚠️ Sincronización de bajada pendiente: " . $e->getMessage();
                }
            }

            return response()->json([
                'success' => true,
                'message' => '¡Sistema actualizado con éxito a la última versión de GitHub!',
                'logs'    => $outputLogs,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error durante la actualización: ' . $e->getMessage(),
                'logs'    => $outputLogs,
            ], 500);
        }
    }

    protected function getGitBinary(): string
    {
        $possiblePaths = [
            'git',
            'C:\\laragon\\bin\\git\\bin\\git.exe',
            'C:\\laragon\\bin\\git\\cmd\\git.exe',
            'C:\\Program Files\\Git\\cmd\\git.exe',
            'C:\\Program Files\\Git\\bin\\git.exe',
            'C:\\Program Files (x86)\\Git\\cmd\\git.exe',
        ];

        foreach ($possiblePaths as $path) {
            try {
                if ($path === 'git' || file_exists($path)) {
                    $process = Process::run("\"{$path}\" --version");
                    if ($process->successful()) {
                        return "\"{$path}\"";
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return 'git';
    }

    protected function getPhpBinary(): string
    {
        $resolved = $this->resolvePhpBinaryPath();
        if ($resolved === 'php') {
            return 'php';
        }

        return '"' . $resolved . '"';
    }

    /**
     * Verifica que una ruta corresponda al binario CLI de PHP y no a Apache/httpd o FPM/CGI.
     */
    public function isValidPhpCliBinary(?string $path): bool
    {
        if ($path === null) {
            return false;
        }

        $clean = trim($path, " \t\n\r\0\x0B\"'");
        if ($clean === '') {
            return false;
        }

        $basename = strtolower(basename(str_replace('\\', '/', $clean)));
        foreach (['httpd', 'apache', 'nginx', 'php-fpm', 'php-cgi'] as $forbidden) {
            if (str_contains($basename, $forbidden)) {
                return false;
            }
        }

        return preg_match('/^php(\d+(\.\d+)*)?(\.exe)?$/i', $basename) === 1;
    }

    /**
     * Resuelve la ruta absoluta al ejecutable real de PHP CLI, evitando Apache httpd.exe bajo mod_php.
     */
    public function resolvePhpBinaryPath(?string $candidateBinary = null, ?string $candidateBindir = null): string
    {
        $binary = $candidateBinary ?? (defined('PHP_BINARY') ? PHP_BINARY : null);
        $cleanBinary = $binary !== null ? trim($binary, " \t\n\r\0\x0B\"'") : '';
        if ($cleanBinary !== '' && $this->isValidPhpCliBinary($cleanBinary) && is_file($cleanBinary)) {
            return $cleanBinary;
        }

        $bindir = $candidateBindir ?? (defined('PHP_BINDIR') ? PHP_BINDIR : null);
        $cleanBindir = $bindir !== null ? rtrim(trim($bindir, " \t\n\r\0\x0B\"'"), "\\/") : '';
        if ($cleanBindir !== '') {
            $candidates = PHP_OS_FAMILY === 'Windows'
                ? [$cleanBindir . DIRECTORY_SEPARATOR . 'php.exe', $cleanBindir . DIRECTORY_SEPARATOR . 'php']
                : [$cleanBindir . DIRECTORY_SEPARATOR . 'php'];
            foreach ($candidates as $candidate) {
                if ($this->isValidPhpCliBinary($candidate) && is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $laragonCandidates = [];
            $inferredRoot = dirname(base_path(), 2);
            if ($inferredRoot !== '' && is_dir($inferredRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php')) {
                $laragonCandidates = array_merge(
                    $laragonCandidates,
                    glob($inferredRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'php.exe') ?: []
                );
            }
            $laragonCandidates = array_merge($laragonCandidates, glob('C:\\laragon\\bin\\php\\*\\php.exe') ?: []);
            $laragonCandidates = array_values(array_unique($laragonCandidates));
            if (!empty($laragonCandidates)) {
                rsort($laragonCandidates, SORT_NATURAL | SORT_FLAG_CASE);
                foreach ($laragonCandidates as $candidate) {
                    if ($this->isValidPhpCliBinary($candidate) && is_file($candidate)) {
                        return $candidate;
                    }
                }
            }

            $whereOut = @shell_exec('where php 2>nul');
            if (is_string($whereOut) && trim($whereOut) !== '') {
                foreach (preg_split('/\r\n|\r|\n/', trim($whereOut)) as $line) {
                    $line = trim($line, " \t\n\r\0\x0B\"'");
                    if ($line !== '' && $this->isValidPhpCliBinary($line) && is_file($line)) {
                        return $line;
                    }
                }
            }
        } else {
            foreach (['/usr/bin/php', '/usr/local/bin/php', '/bin/php'] as $candidate) {
                if ($this->isValidPhpCliBinary($candidate) && is_file($candidate)) {
                    return $candidate;
                }
            }

            $whichOut = @shell_exec('which php 2>/dev/null');
            if (is_string($whichOut) && trim($whichOut) !== '') {
                $firstLine = trim(explode("\n", trim($whichOut))[0], " \t\n\r\0\x0B\"'");
                if ($firstLine !== '' && $this->isValidPhpCliBinary($firstLine) && is_file($firstLine)) {
                    return $firstLine;
                }
            }
        }

        return 'php';
    }

    /**
     * Genera el contenido VBScript para ejecutar `artisan schedule:run` completamente oculto (window style 0).
     */
    public function buildHiddenSchedulerVbsContent(string $phpBinaryPath, string $basePath): string
    {
        $cleanPhp = str_replace('"', '""', trim($phpBinaryPath, " \t\n\r\0\x0B\"'"));
        if ($cleanPhp === '') {
            $cleanPhp = 'php';
        }
        $cleanBase = str_replace('"', '""', rtrim(trim($basePath, " \t\n\r\0\x0B\"'"), "\\/"));

        return implode("\r\n", [
            'Set WshShell = CreateObject("WScript.Shell")',
            'WshShell.CurrentDirectory = "' . $cleanBase . '"',
            'WshShell.Run """' . $cleanPhp . '"" artisan schedule:run", 0, False',
        ]) . "\r\n";
    }

    /**
     * Escribe el script VBScript invisible para el Programador de Tareas de Windows (sin BOM UTF-8).
     */
    public function writeHiddenSchedulerVbs(string $vbsPath, string $phpBinaryPath, string $basePath): string
    {
        $dir = dirname($vbsPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $content = $this->buildHiddenSchedulerVbsContent($phpBinaryPath, $basePath);
        file_put_contents($vbsPath, $content);

        return $vbsPath;
    }

    /**
     * Genera y descarga un respaldo completo de la base de datos para SuperAdmin
     */
    public function downloadDatabaseBackup(DatabaseBackupService $backupService)
    {
        $user = Auth::user();
        if (!$user || !$user->isSuperAdmin()) {
            abort(403, 'Acceso denegado: Solo el Super Administrador puede descargar respaldos de base de datos.');
        }

        $result = $backupService->dumpDatabase();
        if (!$result['success'] || !file_exists($result['path'])) {
            return back()->with('error', 'Error al generar el respaldo: ' . ($result['message'] ?? 'Error desconocido'));
        }

        // Subir automáticamente a Google Drive
        try {
            $backupService->uploadToGoogleDrive($result['path']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Aviso subida Google Drive en descarga web: " . $e->getMessage());
        }

        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => 'application/gzip',
        ]);
    }

    /**
     * Montar una bobina en la máquina selladora del turno activo
     */
    public function operatorMountBobina(Request $request)
    {
        $request->validate([
            'bobina_id'   => 'nullable|exists:bag_productions,id',
            'qr_code'     => 'nullable|string',
            'shift_id'    => 'nullable|exists:bag_shifts,id',
            'operator_id' => 'nullable|exists:users,id',
        ]);

        $user = Auth::user();
        $targetUserId = (!$user->isOperator() && $request->filled('operator_id'))
            ? (int)$request->operator_id
            : $user->id;

        $shift = $request->filled('shift_id')
            ? BagShift::findOrFail($request->shift_id)
            : BagShift::where('user_id', $targetUserId)->where('status', 'open')->first();

        if (!$shift) {
            return redirect()->back()->with('error', 'No hay un turno activo abierto para montar la bobina.');
        }

        $bobina = null;
        if ($request->filled('bobina_id')) {
            $bobina = BagProduction::with('product')->find($request->bobina_id);
        } elseif ($request->filled('qr_code')) {
            $code = trim($request->qr_code);
            $bobina = BagProduction::with('product')
                ->where('qr_code', $code)
                ->orWhereHas('product', fn($pq) => $pq->where('sku', $code))
                ->latest()
                ->first();
        }

        if (!$bobina) {
            return redirect()->back()->with('error', 'No se encontró la bobina especificada.');
        }

        $shift->mountBobina($bobina->id);

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUserId] : [];
        $mangaName = $bobina->product?->name ?? 'Bobina';
        return redirect()->route('operator.station', $redirectParams)->with('success', "⚙️ Bobina #{$bobina->id} ({$mangaName}) montada con éxito en la selladora.");
    }

    /**
     * Desmontar la bobina activa de la selladora
     */
    public function operatorUnmountBobina(Request $request)
    {
        $user = Auth::user();
        $targetUserId = (!$user->isOperator() && $request->filled('operator_id'))
            ? (int)$request->operator_id
            : $user->id;

        $shift = $request->filled('shift_id')
            ? BagShift::findOrFail($request->shift_id)
            : BagShift::where('user_id', $targetUserId)->where('status', 'open')->first();

        if ($shift) {
            $shift->unmountBobina();
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUserId] : [];
        return redirect()->route('operator.station', $redirectParams)->with('info', 'Bobina desmontada del portarrollos.');
    }

    /**
     * Marcar una bobina como agotada / finalizada y desmontarla si está montada
     */
    public function operatorMarkBobinaConsumed(Request $request)
    {
        $request->validate([
            'bobina_id'   => 'nullable|exists:bag_productions,id',
            'shift_id'    => 'nullable|exists:bag_shifts,id',
            'operator_id' => 'nullable|exists:users,id',
        ]);

        $user = Auth::user();
        $targetUserId = (!$user->isOperator() && $request->filled('operator_id'))
            ? (int)$request->operator_id
            : $user->id;

        $shift = $request->filled('shift_id')
            ? BagShift::findOrFail($request->shift_id)
            : BagShift::where('user_id', $targetUserId)->where('status', 'open')->first();

        $bobinaId = $request->bobina_id ?? $shift?->mounted_bobina_id;
        if ($bobinaId) {
            $bobina = BagProduction::find($bobinaId);
            $bobina?->markAsConsumed();
        }

        if ($shift && (int)$shift->mounted_bobina_id === (int)$bobinaId) {
            $shift->unmountBobina();
        }

        $redirectParams = (!$user->isOperator() && $request->filled('operator_id')) ? ['operator_id' => $targetUserId] : [];
        return redirect()->route('operator.station', $redirectParams)->with('success', '✅ Bobina marcada como agotada/terminada y retirada de la selladora.');
    }

    /**
     * Descuenta automáticamente materias primas de Planta Tolva según la fórmula activa y el peso producido.
     */
    protected function deductRawMaterialsFromPlanta(?int $formulaId, float $weightKg): array
    {
        if (!$formulaId || $weightKg <= 0) {
            return [];
        }

        $formula = ProductionFormula::find($formulaId);
        if (!$formula) {
            return [];
        }

        $breakdown = $formula->calculateIngredientBreakdown($weightKg);
        $deductions = [];

        foreach ($breakdown as $item) {
            $matId = (int)$item['raw_material_id'];
            $kgConsumed = (float)$item['quantity_kg'];
            if ($matId > 0 && $kgConsumed > 0) {
                $stock = RawMaterialStock::getOrCreate($matId, 'planta');
                $newKg = max(0, (float)$stock->total_kg - $kgConsumed);
                $stock->update([
                    'total_kg'    => $newKg,
                    'sacos_count' => round($newKg / 25.0, 2),
                ]);

                $deductions[] = [
                    'raw_material_id'   => $matId,
                    'raw_material_name' => $item['raw_material_name'],
                    'percentage'        => $item['percentage'],
                    'quantity_kg'       => $kgConsumed,
                ];
            }
        }

        return $deductions;
    }

    /**
     * Dispara push instantáneo no bloqueante para un producto recién creado o modificado
     */
    protected function triggerInstantProductSync(BagProduct $product): void
    {
        if (!CloudSyncService::isEnabled()) {
            return;
        }

        try {
            app(CloudSyncService::class)->pushSingleProduct($product);
        } catch (\Throwable $e) {
            Log::warning('Sincronización instantánea de producto falló (quedará para auto-sync): ' . $e->getMessage());
        }
    }

    /**
     * Si se renombra manualmente el SKU de un producto no enlazado al POS,
     * registra tombstone del SKU antiguo y lo propaga para evitar huérfanos en el otro nodo.
     */
    protected function handleManualProductSkuRename(BagProduct $product, string $oldSku): void
    {
        $normalizedOldSku = strtoupper(trim($oldSku));
        $normalizedNewSku = strtoupper(trim((string) $product->sku));

        if (
            $normalizedOldSku !== ''
            && $normalizedOldSku !== $normalizedNewSku
            && empty($product->pos_product_id)
            && Schema::hasTable('cloud_sync_deletions')
        ) {
            $tombstone = CloudSyncDeletion::firstOrNew([
                'entity_type' => 'product',
                'sync_id'     => $normalizedOldSku,
            ]);
            $tombstone->updated_at = now();
            $tombstone->save();

            $this->triggerInstantProductDeletionSync($normalizedOldSku);
        }
    }

    /**
     * Dispara push instantáneo no bloqueante para tombstone de eliminación de producto
     */
    protected function triggerInstantProductDeletionSync(string $sku): void
    {
        if (!CloudSyncService::isEnabled()) {
            return;
        }

        try {
            app(CloudSyncService::class)->pushProductDeletion($sku);
        } catch (\Throwable $e) {
            Log::warning('Sincronización instantánea de eliminación falló (quedará para auto-sync): ' . $e->getMessage());
        }
    }

    /**
     * Dispara una sincronización push en tiempo real hacia el VPS de forma no bloqueante
     */
    protected function triggerAsyncCloudSync(): void
    {
        if (CloudSyncService::isEnabled()) {
            try {
                app(CloudSyncService::class)->pushDeltas();
            } catch (\Throwable $e) {
                Log::warning('Sincronización en tiempo real no pudo contactar VPS (quedará para auto-sync): ' . $e->getMessage());
            }
        }
    }
}
