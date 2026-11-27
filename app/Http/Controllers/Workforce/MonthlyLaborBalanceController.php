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

    public function index(Request $request): RedirectResponse
    {
        $companyId = (int) ($this->currentCompanyId() ?? 0);
        abort_unless($companyId > 0, 403);

        $monthInput = (string) $request->input('month', CarbonImmutable::now('Europe/Madrid')->format('Y-m'));
        try {
            $month = CarbonImmutable::createFromFormat('Y-m', $monthInput, 'Europe/Madrid')->startOfMonth();
        } catch (\Throwable) {
            $month = CarbonImmutable::now('Europe/Madrid')->startOfMonth();
        }

        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($storeId) {
            $this->authorizeStoreAccess($storeId);
        }

        return $this->redirectToTimeControl($month->format('Y-m'), $storeId);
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
            return $this->redirectToTimeControl($data['month'], isset($data['store_id']) ? (int) $data['store_id'] : null)
                ->withErrors($e->errors());
        }

        return $this->redirectToTimeControl($data['month'], isset($data['store_id']) ? (int) $data['store_id'] : null)
            ->with('status', 'Se recalcularon '.count($rows).' balances del mes.');
    }

    public function close(Request $request, WorkforceLaborPeriod $period): RedirectResponse
    {
        abort_unless((int) $period->company_id === (int) ($this->currentCompanyId() ?? 0), 403);

        try {
            $this->periods->close($period, $request->user());
        } catch (ValidationException $e) {
            return $this->redirectToTimeControl((string) $period->period_key)
                ->withErrors($e->errors());
        }

        return $this->redirectToTimeControl((string) $period->period_key)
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
            return $this->redirectToTimeControl((string) $period->period_key)
                ->withErrors($e->errors());
        }

        return $this->redirectToTimeControl((string) $period->period_key)
            ->with('status', 'Período reabierto con auditoría. El resultado del mes se actualizará al validar las jornadas.');
    }

    private function redirectToTimeControl(string $month, ?int $storeId = null): RedirectResponse
    {
        return redirect()->route('workforce.time-control.employees', array_filter([
            'period' => 'month',
            'month' => $month,
            'store_id' => $storeId,
        ], fn ($value) => $value !== null && $value !== ''));
    }
}
