<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\WorkforcePunchCorrection;
use App\Models\WorkforceWorkday;
use App\Services\Workforce\EffectiveWorkdayService;
use App\Services\Workforce\PunchCorrectionService;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use App\Workforce\PunchType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PunchCorrectionAdminController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly PunchCorrectionService $corrections,
        private readonly EffectiveWorkdayService $effective,
    ) {
        $this->middleware('permission:hr.workforce_punches.view')->only(['index', 'show']);
        $this->middleware('permission:hr.workforce_punches.correct')->only([
            'create', 'store', 'approve', 'reject',
        ]);
    }

    public function index(Request $request): View
    {
        $storeId = $request->filled('store_id') ? (int) $request->input('store_id') : null;
        $employeeId = $request->filled('employee_id') ? (int) $request->input('employee_id') : null;
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $status = $request->has('status')
            ? $request->input('status')
            : CorrectionStatus::PENDING;

        $query = WorkforcePunchCorrection::query()
            ->with(['employee:id,full_name', 'store:id,name', 'requester:id,name', 'reviewer:id,name', 'workday'])
            ->orderByDesc('created_at');

        $this->scopeStoreForCurrentUser($query, 'store_id', $storeId);

        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }
        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }
        if ($status && in_array($status, CorrectionStatus::all(), true)) {
            $query->where('status', $status);
        }

        $corrections = $query->paginate(30)->withQueryString();
        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $employees = Employee::query()
            ->orderBy('full_name')
            ->when($storeId, function ($q) use ($storeId) {
                $q->whereHas('stores', fn ($sq) => $sq->where('stores.id', $storeId));
            })
            ->limit(500)
            ->get(['id', 'full_name']);

        $pendingQ = WorkforcePunchCorrection::query()->where('status', CorrectionStatus::PENDING);
        $this->scopeStoreForCurrentUser($pendingQ, 'store_id', $storeId);
        $pendingCount = $pendingQ->count();

        return view('workforce.admin.corrections.index', [
            'corrections' => $corrections,
            'stores' => $stores,
            'employees' => $employees,
            'pendingCount' => $pendingCount,
            'filters' => [
                'store_id' => $storeId,
                'employee_id' => $employeeId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $status,
            ],
            'canCorrect' => auth()->user()?->hasPermission('hr.workforce_punches.correct') ?? false,
            'activeTab' => TimeControlNav::TAB_PENDIENTES,
        ]);
    }

    public function create(Request $request, int $workday): View
    {
        $model = $this->loadAuthorizedWorkday($workday);
        $resolved = $this->effective->resolve($model);
        $returnContext = TimeControlNav::parseReturnContext($request);
        if ($returnContext) {
            TimeControlNav::rememberReturnContext($returnContext);
        }

        return view('workforce.admin.corrections.create', [
            'workday' => $model,
            'resolved' => $resolved,
            'actions' => CorrectionAction::all(),
            'punchTypes' => PunchType::all(),
            'returnContext' => $returnContext,
        ]);
    }

    public function store(Request $request, int $workday): RedirectResponse
    {
        $model = $this->loadAuthorizedWorkday($workday);

        $data = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', CorrectionAction::all())],
            'punch_event_id' => ['nullable', 'integer'],
            'corrected_type' => ['nullable', 'string', 'in:'.implode(',', PunchType::all())],
            'corrected_at' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'return_to' => ['nullable', 'string'],
            'return_store_id' => ['nullable', 'integer'],
            'return_week' => ['nullable', 'date'],
            'return_employee_id' => ['nullable', 'integer'],
            'return_workday_id' => ['nullable', 'integer'],
        ]);

        $returnContext = TimeControlNav::parseReturnContext($request);
        if ($returnContext) {
            TimeControlNav::rememberReturnContext($returnContext);
        }

        try {
            $correction = $this->corrections->request($model, $request->user(), [
                'action' => $data['action'],
                'punch_event_id' => $data['punch_event_id'] ?? null,
                'corrected_type' => $data['corrected_type'] ?? null,
                'corrected_at' => $data['corrected_at'] ?? null,
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        }

        return redirect()
            ->route('workforce.corrections.show', $correction)
            ->with('status', 'Solicitud de corrección registrada. Pendiente de aprobación.');
    }

    public function show(Request $request, int $correction): View
    {
        $model = WorkforcePunchCorrection::query()
            ->with([
                'employee', 'store', 'requester', 'reviewer', 'punchEvent',
                'workday.punchEvents', 'workday.corrections',
            ])
            ->findOrFail($correction);

        $this->authorizeStoreAccess((int) $model->store_id);

        $workday = $model->workday;
        $before = $this->effective->resolve($workday);

        $after = $before;
        if ($model->isPending()) {
            // Simulación: como si estuviera aprobada
            $after = $this->effective->resolve($workday, collect([$model]));
        }

        $user = auth()->user();
        $isSelf = $user && (int) $model->requested_by === (int) $user->id;
        $isSole = $user && $this->corrections->isSoleCorrectorInCompany($user, (int) $model->company_id);
        $canReview = $user
            && $user->hasPermission('hr.workforce_punches.correct')
            && $model->isPending()
            && ! $isSelf;
        $canSoleSelfReview = $user
            && $user->hasPermission('hr.workforce_punches.correct')
            && $model->isPending()
            && $isSelf
            && $isSole;

        $returnContext = TimeControlNav::parseReturnContext($request)
            ?? session('time_control_return');

        return view('workforce.admin.corrections.show', [
            'correction' => $model,
            'workday' => $workday,
            'before' => $before,
            'after' => $after,
            'canReview' => $canReview,
            'canSoleSelfReview' => $canSoleSelfReview,
            'returnContext' => is_array($returnContext) ? $returnContext : null,
        ]);
    }

    public function approve(Request $request, int $correction): RedirectResponse
    {
        $model = $this->findAuthorizedCorrection($correction);
        $data = $request->validate([
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
            'confirm_sole_reviewer' => ['nullable', 'boolean'],
        ]);

        $this->corrections->approve(
            $model,
            $request->user(),
            $data['resolution_notes'] ?? null,
            $request->boolean('confirm_sole_reviewer'),
        );

        return $this->redirectAfterCorrectionResolution(
            $model,
            'Corrección aprobada. Los eventos originales no se han modificado. Esto no implica cálculo laboral definitivo (Fase 4.4).'
        );
    }

    public function reject(Request $request, int $correction): RedirectResponse
    {
        $model = $this->findAuthorizedCorrection($correction);
        $data = $request->validate([
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->corrections->reject($model, $request->user(), $data['resolution_notes'] ?? null);

        return $this->redirectAfterCorrectionResolution($model, 'Corrección rechazada.');
    }

    private function redirectAfterCorrectionResolution(WorkforcePunchCorrection $model, string $status): RedirectResponse
    {
        $return = session('time_control_return');
        if (is_array($return) && ($return['return_to'] ?? null) === 'validation') {
            TimeControlNav::forgetReturnContext();

            return redirect()
                ->to(TimeControlNav::validationReturnUrl([
                    'store_id' => $return['store_id'] ?? $model->store_id,
                    'week' => $return['week'] ?? null,
                    'employee_id' => $return['employee_id'] ?? $model->employee_id,
                    'workday_id' => $return['workday_id'] ?? $model->workday_id,
                ]))
                ->with('status', $status);
        }

        return redirect()
            ->route('workforce.corrections.show', $model)
            ->with('status', $status);
    }

    private function loadAuthorizedWorkday(int $workdayId): WorkforceWorkday
    {
        $model = WorkforceWorkday::query()
            ->with([
                'employee',
                'store',
                'punchEvents' => fn ($q) => $q->orderBy('origin_recorded_at')->orderBy('id'),
                'corrections' => fn ($q) => $q->orderByDesc('id'),
            ])
            ->findOrFail($workdayId);

        $this->authorizeStoreAccess((int) $model->store_id);

        return $model;
    }

    private function findAuthorizedCorrection(int $id): WorkforcePunchCorrection
    {
        $model = WorkforcePunchCorrection::query()->findOrFail($id);
        $this->authorizeStoreAccess((int) $model->store_id);

        return $model;
    }
}
