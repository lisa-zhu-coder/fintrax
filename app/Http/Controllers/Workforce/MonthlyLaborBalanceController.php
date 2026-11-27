<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Services\Workforce\LaborPeriodCloseService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MonthlyLaborBalanceController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly MonthlyLaborBalanceService $balances,
        private readonly LaborPeriodCloseService $periods,
    ) {
        $this->middleware('permission:hr.workforce_validations.view')->only(['index', 'show']);
        $this->middleware('permission:hr.workforce_validations.reconcile')->only(['recalculate', 'recalculateAll', 'close']);
        $this->middleware('permission:hr.workforce_validations.reopen')->only(['reopen']);
    }

    public function index(Request $request): View
    {
        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless($companyId > 0, 403);

        $monthInput = (string) $request->input('month', CarbonImmutable::now('Europe/Madrid')->format('Y-m'));
        try {
            $month = CarbonImmutable::createFromFormat('Y-m', $monthInput, 'Europe/Madrid')->startOfMonth();
        } catch (\Throwable) {
            $month = CarbonImmutable::now('Europe/Madrid')->startOfMonth();
            $monthInput = $month->format('Y-m');
        }

        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        $period = $this->balances->ensurePeriod($companyId, $month);
        $period = $this->balances->refreshPeriodStatus($period);

        $stores = Store::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $rows = WorkforceMonthlyLaborBalance::query()
            ->with(['employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('period_type', MonthlyLaborBalanceService::PERIOD_TYPE_CALENDAR_MONTH)
            ->where('period_key', $month->format('Y-m'))
            ->where('is_current', true)
            ->orderBy('employee_id')
            ->get();

        if ($storeId) {
            $rows = $rows->filter(function (WorkforceMonthlyLaborBalance $row) use ($storeId) {
                $ids = collect($row->store_ids ?? [])->map(fn ($id) => (int) $id);

                return $ids->contains($storeId);
            })->values();
        }

        // Empleados sin balance aún (para listar huecos).
        $coveredIds = $rows->pluck('employee_id')->all();
        $missingEmployees = Employee::query()
            ->where('company_id', $companyId)
            ->when($storeId, fn ($q) => $q->whereHas('stores', fn ($s) => $s->where('stores.id', $storeId)))
            ->when($coveredIds !== [], fn ($q) => $q->whereNotIn('id', $coveredIds))
            ->orderBy('full_name')
            ->limit(200)
            ->get(['id', 'full_name']);

        $storeNames = $stores->pluck('name', 'id');

        return view('workforce.admin.monthly-balances.index', [
            'month' => $month,
            'monthInput' => $monthInput,
            'period' => $period,
            'rows' => $rows,
            'missingEmployees' => $missingEmployees,
            'stores' => $stores,
            'storeId' => $storeId,
            'storeNames' => $storeNames,
            'blockingIncidents' => $this->periods->blockingIncidents($period),
            'canRecalculate' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'canClose' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'canReopen' => $request->user()->hasPermission('hr.workforce_validations.reopen'),
        ]);
    }

    public function show(Request $request, WorkforceMonthlyLaborBalance $balance): View
    {
        abort_unless((int) $balance->company_id === (int) ($this->currentCompanyId() ?? 0), 403);
        $balance->load(['employee:id,full_name,hours', 'period', 'calculatedByUser:id,name']);

        $stores = Store::query()
            ->where('company_id', $balance->company_id)
            ->whereIn('id', $balance->store_ids ?? [])
            ->get(['id', 'name'])
            ->keyBy('id');

        $history = WorkforceMonthlyLaborBalance::query()
            ->where('company_id', $balance->company_id)
            ->where('employee_id', $balance->employee_id)
            ->where('period_type', $balance->period_type)
            ->where('period_key', $balance->period_key)
            ->orderByDesc('calculation_version')
            ->limit(12)
            ->get([
                'id', 'uuid', 'status', 'is_current', 'calculation_version',
                'contractual_seconds', 'computable_seconds', 'calculated_at',
            ]);

        return view('workforce.admin.monthly-balances.show', [
            'balance' => $balance,
            'stores' => $stores,
            'history' => $history,
            'canRecalculate' => $request->user()->hasPermission('hr.workforce_validations.reconcile')
                && $balance->status !== MonthlyLaborBalanceStatus::CLOSED
                && ! ($balance->period?->isClosed() ?? false),
        ]);
    }

    public function recalculate(Request $request, WorkforceMonthlyLaborBalance $balance): RedirectResponse
    {
        abort_unless((int) $balance->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        $employee = Employee::query()->findOrFail($balance->employee_id);
        $fresh = $this->balances->calculate(
            $employee,
            $balance->starts_on->toDateString(),
            $request->user(),
            true,
            (bool) $request->boolean('ensure_daily'),
        );

        return redirect()
            ->route('workforce.monthly-balances.show', $fresh)
            ->with('status', 'Balance mensual recalculado.');
    }

    public function recalculateAll(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'store_id' => ['nullable', 'integer'],
            'ensure_daily' => ['nullable', 'boolean'],
        ]);

        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless($companyId > 0, 403);

        if (! empty($data['store_id'])) {
            $this->authorizeStoreAccess((int) $data['store_id']);
        }

        $month = CarbonImmutable::createFromFormat('Y-m', $data['month'], 'Europe/Madrid')->startOfMonth();

        try {
            $rows = $this->balances->calculateCompanyMonth(
                $companyId,
                $month,
                $request->user(),
                true,
                (bool) ($data['ensure_daily'] ?? false),
                isset($data['store_id']) ? (int) $data['store_id'] : null,
            );
        } catch (ValidationException $e) {
            return redirect()
                ->route('workforce.monthly-balances.index', [
                    'month' => $data['month'],
                    'store_id' => $data['store_id'] ?? null,
                ])
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('workforce.monthly-balances.index', [
                'month' => $data['month'],
                'store_id' => $data['store_id'] ?? null,
            ])
            ->with('status', 'Se recalcularon '.count($rows).' balances del mes.');
    }

    public function close(Request $request, WorkforceLaborPeriod $period): RedirectResponse
    {
        abort_unless((int) $period->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        try {
            $this->periods->close($period, $request->user());
        } catch (ValidationException $e) {
            return redirect()
                ->route('workforce.monthly-balances.index', ['month' => $period->period_key])
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('workforce.monthly-balances.index', ['month' => $period->period_key])
            ->with('status', 'Período cerrado. Los resultados quedan versionados y verificables.');
    }

    public function reopen(Request $request, WorkforceLaborPeriod $period): RedirectResponse
    {
        abort_unless((int) $period->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        $data = $request->validate([
            'reopen_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $this->periods->reopen($period, $request->user(), $data['reopen_reason']);
        } catch (ValidationException $e) {
            return redirect()
                ->route('workforce.monthly-balances.index', ['month' => $period->period_key])
                ->withErrors($e->errors());
        }

        return redirect()
            ->route('workforce.monthly-balances.index', ['month' => $period->period_key])
            ->with('status', 'Período reabierto con auditoría. Recalcule los balances afectados.');
    }
}
