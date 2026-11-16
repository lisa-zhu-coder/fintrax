<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDailyLaborResult;
use App\Services\Workforce\DailyLaborCalculationService;
use App\Services\Workforce\SchedulePlanService;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\DailyLaborResultStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DailyLaborResultController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly DailyLaborCalculationService $calculator,
        private readonly SchedulePlanService $plans,
    ) {
        $this->middleware('permission:hr.workforce_validations.view')->only(['index', 'show']);
        $this->middleware('permission:hr.workforce_validations.reconcile')->only(['recalculate', 'recalculateWeek']);
    }

    /**
     * Compatibilidad: listado Cálculo diario → Jornada (resumen en filas).
     */
    public function index(Request $request): RedirectResponse
    {
        $context = TimeControlNav::sharedContext($request);

        return redirect()->to(TimeControlNav::urlForTab(TimeControlNav::TAB_JORNADA, $context));
    }

    public function show(Request $request, WorkforceDailyLaborResult $result): View
    {
        $this->authorizeStoreAccess((int) $result->store_id);
        abort_unless((int) $result->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        $result->load(['employee:id,full_name', 'store:id,name', 'validation', 'workday']);

        $history = WorkforceDailyLaborResult::query()
            ->where('company_id', $result->company_id)
            ->where('store_id', $result->store_id)
            ->where('employee_id', $result->employee_id)
            ->whereDate('work_date', $result->work_date->toDateString())
            ->orderByDesc('calculation_version')
            ->limit(10)
            ->get(['id', 'uuid', 'status', 'is_current', 'calculation_version', 'computable_seconds', 'calculated_at']);

        return view('workforce.admin.daily-labor.show', [
            'result' => $result,
            'history' => $history,
            'canRecalculate' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'activeTab' => TimeControlNav::TAB_JORNADAS,
        ]);
    }

    public function recalculate(Request $request, WorkforceDailyLaborResult $result): RedirectResponse
    {
        $this->authorizeStoreAccess((int) $result->store_id);
        abort_unless((int) $result->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        $employee = Employee::query()->findOrFail($result->employee_id);
        $fresh = $this->calculator->calculate(
            $employee,
            (int) $result->store_id,
            $result->work_date->toDateString(),
            $request->user(),
            true,
        );

        return redirect()
            ->route('workforce.daily-labor.show', $fresh)
            ->with('status', 'Cálculo diario actualizado.');
    }

    public function recalculateWeek(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'week' => ['required', 'date'],
            'employee_id' => ['nullable', 'integer'],
        ]);

        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::query()->findOrFail((int) $data['store_id']);
        abort_unless((int) $store->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        [$start, $end] = $this->plans->weekBounds(CarbonImmutable::parse($data['week'], 'Europe/Madrid'));

        $employeesQuery = Employee::query()
            ->where('company_id', $store->company_id)
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id));
        if (! empty($data['employee_id'])) {
            $employeesQuery->where('id', (int) $data['employee_id']);
        }
        $employees = $employeesQuery->get();

        $count = 0;
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            foreach ($employees as $employee) {
                $this->calculator->calculate($employee, (int) $store->id, $day, $request->user(), true);
                $count++;
            }
        }

        return redirect()
            ->route('workforce.daily-labor.index', [
                'store_id' => $store->id,
                'week' => $start->toDateString(),
                'employee_id' => $data['employee_id'] ?? null,
            ])
            ->with('status', "Se recalcularon {$count} jornadas de la semana.");
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Store>  $stores
     */
    private function resolveStoreId(Request $request, $stores): int
    {
        $requested = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($requested && $stores->contains('id', $requested)) {
            $this->authorizeStoreAccess($requested);

            return $requested;
        }

        $first = $stores->first();
        abort_unless($first, 403, 'No hay establecimientos disponibles.');

        return (int) $first->id;
    }
}
