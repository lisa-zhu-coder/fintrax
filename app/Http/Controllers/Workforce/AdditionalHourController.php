<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Services\Workforce\AdditionalHourAuthorizationService;
use App\Services\Workforce\AdditionalHourDetectionService;
use App\Services\Workforce\MonthlyLaborBalanceService;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourDecisionType;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AdditionalHourController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly MonthlyLaborBalanceService $balances,
        private readonly AdditionalHourDetectionService $detection,
        private readonly AdditionalHourAuthorizationService $authorization,
    ) {
        $this->middleware('permission:hr.workforce_additional_hours.view')->only(['index', 'show']);
        $this->middleware('permission:hr.workforce_additional_hours.review')->only(['startReview', 'detect']);
        $this->middleware('permission:hr.workforce_additional_hours.authorize')->only(['decide']);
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
        $user = $request->user();
        $allowedStoreIds = collect($user->getAllowedStoreIds())->map(fn ($id) => (int) $id);
        $isFullAccess = $user->isAdmin() || $user->isSuperAdmin() || $allowedStoreIds->isEmpty();

        $cases = WorkforceAdditionalHourCase::query()
            ->with(['employee:id,full_name', 'currentProposal', 'period'])
            ->where('company_id', $companyId)
            ->where('period_type', MonthlyLaborBalanceService::PERIOD_TYPE_CALENDAR_MONTH)
            ->where('period_key', $month->format('Y-m'))
            ->orderBy('employee_id')
            ->get()
            ->filter(function (WorkforceAdditionalHourCase $case) use ($storeId, $allowedStoreIds, $isFullAccess) {
                $ids = collect($case->store_ids ?? [])->map(fn ($id) => (int) $id);
                if ($storeId && ! $ids->contains($storeId) && $ids->isNotEmpty()) {
                    return false;
                }
                if ($isFullAccess) {
                    return true;
                }
                if ($ids->isEmpty()) {
                    return true;
                }

                return $ids->every(fn ($id) => $allowedStoreIds->contains($id));
            })
            ->values();

        $stores = Store::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('workforce.admin.additional-hours.index', [
            'month' => $month,
            'monthInput' => $monthInput,
            'period' => $period,
            'cases' => $cases,
            'stores' => $stores,
            'storeId' => $storeId,
            'storeNames' => $stores->pluck('name', 'id'),
            'canReview' => $user->hasPermission('hr.workforce_additional_hours.review'),
            'canAuthorize' => $user->hasPermission('hr.workforce_additional_hours.authorize'),
        ]);
    }

    public function show(Request $request, WorkforceAdditionalHourCase $case): View
    {
        abort_unless((int) $case->company_id === (int) ($this->currentCompanyId() ?? 0), 403);
        $this->assertCaseStoreAccess($request, $case);

        $case->load([
            'employee:id,full_name,hours',
            'period',
            'currentProposal.sources',
            'currentDecision.decidedByUser:id,name',
            'decisions' => fn ($q) => $q->with('decidedByUser:id,name')->orderByDesc('decided_at')->limit(20),
        ]);

        $stores = Store::query()
            ->where('company_id', $case->company_id)
            ->whereIn('id', $case->store_ids ?? [])
            ->get(['id', 'name'])
            ->keyBy('id');

        $balance = null;
        if ($case->currentProposal?->monthly_labor_balance_id) {
            $balance = WorkforceMonthlyLaborBalance::query()
                ->find($case->currentProposal->monthly_labor_balance_id);
        }

        $periodClosed = (bool) ($case->period?->isClosed());
        $canAct = ! $periodClosed
            && AdditionalHourCaseStatus::isDecisionable((string) $case->status)
            && $case->status !== AdditionalHourCaseStatus::OUTDATED;

        return view('workforce.admin.additional-hours.show', [
            'case' => $case,
            'stores' => $stores,
            'balance' => $balance,
            'periodClosed' => $periodClosed,
            'canReview' => $request->user()->hasPermission('hr.workforce_additional_hours.review') && $canAct,
            'canAuthorize' => $request->user()->hasPermission('hr.workforce_additional_hours.authorize') && $canAct,
        ]);
    }

    public function detect(Request $request): RedirectResponse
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
        $balances = $this->balances->calculateCompanyMonth(
            $companyId,
            $month,
            $request->user(),
            true,
            (bool) ($data['ensure_daily'] ?? false),
            isset($data['store_id']) ? (int) $data['store_id'] : null,
        );

        foreach ($balances as $balance) {
            $this->detection->syncFromBalance($balance, $request->user(), true);
        }

        return redirect()
            ->route('workforce.additional-hours.index', [
                'month' => $data['month'],
                'store_id' => $data['store_id'] ?? null,
            ])
            ->with('status', 'Se actualizaron '.count($balances).' detecciones de horas adicionales.');
    }

    public function startReview(Request $request, WorkforceAdditionalHourCase $case): RedirectResponse
    {
        abort_unless((int) $case->company_id === (int) ($this->currentCompanyId() ?? 0), 403);
        $this->assertCaseStoreAccess($request, $case);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $this->authorization->startReview(
                $case,
                $request->user(),
                $data['reason'],
                (int) $data['lock_version'],
                $data['idempotency_key'] ?? null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('workforce.additional-hours.show', $case)
            ->with('status', 'Caso marcado en revisión.');
    }

    public function decide(Request $request, WorkforceAdditionalHourCase $case): RedirectResponse
    {
        abort_unless((int) $case->company_id === (int) ($this->currentCompanyId() ?? 0), 403);
        $this->assertCaseStoreAccess($request, $case);

        $data = $request->validate([
            'decision_type' => ['required', 'in:authorize,authorize_partial,reject'],
            'authorized_minutes' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'lock_version' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        $seconds = (int) round(((float) ($data['authorized_minutes'] ?? 0)) * 60);

        try {
            match ($data['decision_type']) {
                AdditionalHourDecisionType::AUTHORIZE => $this->authorization->authorize(
                    $case,
                    $request->user(),
                    $seconds > 0 ? $seconds : (int) $case->candidate_seconds,
                    $data['reason'],
                    false,
                    (int) $data['lock_version'],
                    $data['idempotency_key'] ?? null,
                ),
                AdditionalHourDecisionType::AUTHORIZE_PARTIAL => $this->authorization->authorize(
                    $case,
                    $request->user(),
                    $seconds,
                    $data['reason'],
                    true,
                    (int) $data['lock_version'],
                    $data['idempotency_key'] ?? null,
                ),
                AdditionalHourDecisionType::REJECT => $this->authorization->reject(
                    $case,
                    $request->user(),
                    $data['reason'],
                    (int) $data['lock_version'],
                    $data['idempotency_key'] ?? null,
                ),
            };
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (HttpException $e) {
            return back()->withErrors(['status' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('workforce.additional-hours.show', $case)
            ->with('status', 'Decisión registrada con auditoría.');
    }

    private function assertCaseStoreAccess(Request $request, WorkforceAdditionalHourCase $case): void
    {
        $user = $request->user();
        if ($user->isAdmin() || $user->isSuperAdmin()) {
            return;
        }

        $required = collect($case->store_ids ?? [])->map(fn ($id) => (int) $id)->filter()->unique();
        if ($required->isEmpty()) {
            return;
        }

        $allowed = collect($user->getAllowedStoreIds())->map(fn ($id) => (int) $id);
        abort_unless($required->every(fn ($id) => $allowed->contains($id)), 403);
    }
}
