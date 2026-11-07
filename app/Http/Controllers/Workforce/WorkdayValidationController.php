<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceWorkdayValidation;
use App\Models\WorkforcePunchCorrection;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Services\Workforce\WorkdayValidationService;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\CorrectionStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkdayValidationController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly WorkdayValidationAssembler $assembler,
        private readonly WorkdayValidationService $validations,
        private readonly SchedulePlanService $plans,
    ) {
        $this->middleware('permission:hr.workforce_validations.view')->only(['index']);
        $this->middleware('permission:hr.workforce_validations.propose')->only(['propose', 'confirm']);
        $this->middleware('permission:hr.workforce_validations.reconcile')->only(['reconcile', 'reconcileBulk', 'bulkPreview']);
        $this->middleware('permission:hr.workforce_validations.reopen')->only(['reopen']);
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

        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $status = $request->input('status');

        $payload = $this->assembler->assembleWeek(
            (int) $store->company_id,
            (int) $store->id,
            $start,
            $employeeId,
            $status ?: null,
        );

        $employees = Employee::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        $pendingCorrectionsCount = null;
        if ($request->user()->hasPermission('hr.workforce_punches.view')) {
            $pendingQ = WorkforcePunchCorrection::query()
                ->where('status', CorrectionStatus::PENDING)
                ->where('store_id', $store->id);
            $pendingCorrectionsCount = $pendingQ->count();
        }

        return view('workforce.admin.validations.index', [
            'store' => $store,
            'stores' => $stores,
            'weekStart' => $start,
            'weekEnd' => $end,
            'prevWeek' => $start->subWeek()->toDateString(),
            'nextWeek' => $start->addWeek()->toDateString(),
            'payload' => $payload,
            'employees' => $employees,
            'employeeId' => $employeeId,
            'statusFilter' => $status,
            'statuses' => ValidationStatus::all(),
            'canPropose' => $request->user()->hasPermission('hr.workforce_validations.propose'),
            'canReconcile' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'canReopen' => $request->user()->hasPermission('hr.workforce_validations.reopen'),
            'canCorrect' => $request->user()->hasPermission('hr.workforce_punches.correct'),
            'pendingCorrectionsCount' => $pendingCorrectionsCount,
            'focusWorkdayId' => $request->filled('focus_workday') ? (int) $request->input('focus_workday') : null,
            'csrf' => csrf_token(),
            'activeTab' => TimeControlNav::TAB_VALIDATION,
        ]);
    }

    public function propose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'work_date' => ['required', 'date'],
            'workday_id' => ['nullable', 'integer'],
            'proposal_intervals' => ['nullable', 'array'],
            'proposal_breaks' => ['nullable', 'array'],
            'confirmed_schedule_shift_ids' => ['nullable', 'array'],
            'confirmed_schedule_shift_ids.*' => ['integer'],
            'notes' => ['nullable', 'string'],
            'lock_version' => ['nullable', 'integer'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $this->assertStoreAccess((int) $store->id);

        $row = $this->validations->propose($request->user(), array_merge($data, [
            'company_id' => (int) $store->company_id,
        ]));

        return response()->json(['ok' => true, 'validation' => $row]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'work_date' => ['required', 'date'],
            'workday_id' => ['required', 'integer'],
            'proposal_intervals' => ['required', 'array', 'min:1'],
            'proposal_breaks' => ['nullable', 'array'],
            'confirmed_schedule_shift_ids' => ['nullable', 'array'],
            'reason' => ['required', 'string', 'min:5'],
            'notes' => ['nullable', 'string'],
            'lock_version' => ['nullable', 'integer'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $this->assertStoreAccess((int) $store->id);

        $result = $this->validations->confirmWithCorrections($request->user(), array_merge($data, [
            'company_id' => (int) $store->company_id,
        ]));

        return response()->json([
            'ok' => true,
            'validation' => $result['validation'],
            'corrections' => collect($result['corrections'])->map->only(['id', 'action', 'status', 'reason']),
        ]);
    }

    public function reconcile(Request $request, WorkforceWorkdayValidation $validation): JsonResponse
    {
        $this->assertStoreAccess((int) $validation->store_id);
        $data = $request->validate(['lock_version' => ['nullable', 'integer']]);
        $row = $this->validations->reconcile($request->user(), $validation, $data['lock_version'] ?? null);

        return response()->json(['ok' => true, 'validation' => $row]);
    }

    public function bulkPreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'validation_ids' => ['required', 'array', 'min:1'],
            'validation_ids.*' => ['integer'],
        ]);

        $eligible = [];
        $excluded = [];
        foreach ($data['validation_ids'] as $id) {
            $row = WorkforceWorkdayValidation::query()->find($id);
            if (! $row) {
                $excluded[] = ['id' => (int) $id, 'reason' => 'No encontrada'];
                continue;
            }
            $this->assertStoreAccess((int) $row->store_id);
            $check = $this->validations->eligibilityForReconcile($row);
            if ($check['ok']) {
                $eligible[] = (int) $id;
            } else {
                $excluded[] = ['id' => (int) $id, 'reason' => $check['reason']];
            }
        }

        return response()->json(compact('eligible', 'excluded'));
    }

    public function reconcileBulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'validation_ids' => ['required', 'array', 'min:1'],
            'validation_ids.*' => ['integer'],
        ]);

        foreach ($data['validation_ids'] as $id) {
            $row = WorkforceWorkdayValidation::query()->find($id);
            if ($row) {
                $this->assertStoreAccess((int) $row->store_id);
            }
        }

        $result = $this->validations->reconcileBulk($request->user(), $data['validation_ids']);

        return response()->json(['ok' => true] + $result);
    }

    public function reopen(Request $request, WorkforceWorkdayValidation $validation): JsonResponse
    {
        $this->assertStoreAccess((int) $validation->store_id);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5'],
        ]);
        $row = $this->validations->reopen($request->user(), $validation, $data['reason']);

        return response()->json(['ok' => true, 'validation' => $row]);
    }

    private function resolveStoreId(Request $request, $stores): int
    {
        $requested = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        if ($requested) {
            $this->assertStoreAccess($requested);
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

    private function assertStoreAccess(int $storeId): void
    {
        $user = auth()->user();
        if ($user && ! $user->canAccessStore($storeId)) {
            abort(403, 'No tienes acceso a este establecimiento.');
        }
    }
}
