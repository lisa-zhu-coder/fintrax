<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDailyLaborResult;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Subpestaña Empleados: vista semanal por persona (confirmación individual/semanal).
 */
class TimeControlEmployeesController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly WorkdayValidationAssembler $assembler,
        private readonly SchedulePlanService $plans,
    ) {
        $this->middleware('permission:hr.workforce_validations.view');
    }

    public function index(Request $request): View
    {
        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $storeId = $this->resolveStoreId($request, $stores);
        $store = Store::query()->findOrFail($storeId);

        $weekParam = $request->input('week');
        $weekStart = $weekParam
            ? CarbonImmutable::parse($weekParam, 'Europe/Madrid')
            : CarbonImmutable::now('Europe/Madrid');
        [$start, $end] = $this->plans->weekBounds($weekStart);

        $employees = Employee::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        $employeeId = $request->filled('employee_id')
            ? (int) $request->input('employee_id')
            : (int) ($employees->first()?->id ?? 0);
        if ($employeeId > 0 && ! $employees->contains(fn ($e) => (int) $e->id === $employeeId)) {
            abort(404);
        }

        $payload = $employeeId > 0
            ? $this->assembler->assembleWeek(
                (int) $store->company_id,
                (int) $store->id,
                $start,
                $employeeId,
                null,
            )
            : ['rows' => [], 'days' => [], 'pending_total' => 0, 'plan_version' => null];

        $payload = $this->attachDailyLaborSummaries($payload, (int) $store->company_id, (int) $store->id, $start, $end);

        $rows = collect($payload['rows'] ?? []);
        $confirmed = $rows->where('status', ValidationStatus::RECONCILED)->count();
        $reviewable = $rows->filter(fn ($r) => ($r['planned']['intervals'] ?? []) !== []
            || ($r['punched']['intervals'] ?? []) !== []
            || ($r['planned']['absences'] ?? []) !== [])->count();
        $lateCount = $rows->filter(function ($r) {
            return collect($r['incidents'] ?? [])->contains(function ($inc) {
                $l = mb_strtolower((string) $inc);

                return str_contains($l, 'tard') || str_contains($l, 'retraso');
            });
        })->count();

        $weekConfirmed = $reviewable > 0 && $confirmed === $reviewable
            && $rows->where('status', ValidationStatus::RECONCILED)->count() === $reviewable;

        $employeeSummaries = $this->buildEmployeeSidebar(
            $employees,
            (int) $store->company_id,
            (int) $store->id,
            $start,
            $end,
        );

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $employeeSummaries = array_values(array_filter(
                $employeeSummaries,
                fn ($e) => str_contains(mb_strtolower($e['name']), mb_strtolower($search))
            ));
        }

        return view('workforce.admin.time-control.employees', [
            'store' => $store,
            'stores' => $stores,
            'weekStart' => $start,
            'weekEnd' => $end,
            'prevWeek' => $start->subWeek()->toDateString(),
            'nextWeek' => $start->addWeek()->toDateString(),
            'weekNumber' => (int) $start->isoWeek(),
            'employees' => $employees,
            'employeeSummaries' => $employeeSummaries,
            'employeeId' => $employeeId ?: null,
            'selectedEmployee' => $employees->firstWhere('id', $employeeId),
            'payload' => $payload,
            'confirmedCount' => $confirmed,
            'reviewableCount' => $reviewable,
            'lateCount' => $lateCount,
            'weekConfirmed' => $weekConfirmed,
            'search' => $search,
            'canPropose' => $request->user()->hasPermission('hr.workforce_validations.propose'),
            'canReconcile' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'canCorrect' => $request->user()->hasPermission('hr.workforce_punches.correct'),
            'canExport' => $request->user()->hasPermission('hr.workforce_reports.export'),
            'csrf' => csrf_token(),
            'focusWorkdayId' => null,
            'activeTab' => TimeControlNav::TAB_EMPLEADOS,
        ]);
    }

    /**
     * Indicadores ligeros de confirmación semanal (sin reensamblar toda la semana por empleado).
     *
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     * @return list<array{id:int,name:string,confirmed:int,reviewable:int,week_ok:bool}>
     */
    private function buildEmployeeSidebar(
        $employees,
        int $companyId,
        int $storeId,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
    ): array {
        $confirmedByEmp = [];
        if (Schema::hasTable('workforce_workday_validations')) {
            $confirmedByEmp = \App\Models\WorkforceWorkdayValidation::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->whereBetween('work_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->where('status', ValidationStatus::RECONCILED)
                ->selectRaw('employee_id, COUNT(*) as c')
                ->groupBy('employee_id')
                ->pluck('c', 'employee_id')
                ->all();
        }

        $out = [];
        foreach ($employees as $employee) {
            $confirmed = (int) ($confirmedByEmp[$employee->id] ?? 0);
            $out[] = [
                'id' => (int) $employee->id,
                'name' => (string) $employee->full_name,
                'confirmed' => $confirmed,
                'reviewable' => $confirmed, // el detalle exacto se calcula al seleccionar
                'week_ok' => false, // solo el seleccionado usa weekConfirmed real
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function attachDailyLaborSummaries(
        array $payload,
        int $companyId,
        int $storeId,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        if (! Schema::hasTable('workforce_daily_labor_results')) {
            return $payload;
        }

        $byKey = WorkforceDailyLaborResult::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('is_current', true)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (WorkforceDailyLaborResult $r) => $r->employee_id.'|'.$r->work_date->toDateString());

        $payload['rows'] = collect($payload['rows'] ?? [])->map(function (array $row) use ($byKey) {
            $result = $byKey->get($row['key'] ?? '');
            if (! $result) {
                $row['daily_labor'] = null;

                return $row;
            }

            $row['daily_labor'] = [
                'id' => (int) $result->id,
                'status' => (string) $result->status,
                'status_label' => DailyLaborResultStatus::label((string) $result->status),
                'computable_seconds' => (int) $result->computable_seconds,
                'computable_label' => WorkforceDailyLaborResult::formatSeconds((int) $result->computable_seconds),
                'diff_vs_planned_seconds' => $result->diff_computable_vs_planned_seconds,
                'diff_vs_planned_label' => WorkforceDailyLaborResult::formatSeconds(
                    $result->diff_computable_vs_planned_seconds !== null
                        ? (int) $result->diff_computable_vs_planned_seconds
                        : null
                ),
                'is_definitive' => (string) $result->status === DailyLaborResultStatus::READY,
                'review_reasons' => $result->review_reasons ?? [],
                'show_url' => route('workforce.daily-labor.show', $result),
            ];

            return $row;
        })->all();

        return $payload;
    }

    private function resolveStoreId(Request $request, $stores): int
    {
        $requested = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($requested) {
            $user = auth()->user();
            if ($user && ! $user->canAccessStore($requested)) {
                abort(403);
            }
        }
        $enforced = $this->enforcedStoreIdForCreate($requested);
        if ($enforced) {
            return $enforced;
        }
        if ($requested) {
            return $requested;
        }
        $first = $stores->first();
        abort_unless($first, 404, 'No hay establecimientos disponibles.');

        return (int) $first->id;
    }
}
