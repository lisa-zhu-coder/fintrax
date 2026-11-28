<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Store;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceWorkdayValidation;
use App\Models\WorkforcePunchCorrection;
use App\Services\Workforce\BulkWorkdayConfirmService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\TimeControlReviewInboxService;
use App\Services\Workforce\WorkdayValidationAssembler;
use App\Services\Workforce\WorkdayValidationService;
use App\Support\Workforce\TimeControlNav;
use App\Workforce\CorrectionStatus;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WorkdayValidationController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly WorkdayValidationAssembler $assembler,
        private readonly WorkdayValidationService $validations,
        private readonly BulkWorkdayConfirmService $bulkConfirm,
        private readonly SchedulePlanService $plans,
        private readonly TimeControlReviewInboxService $inbox,
    ) {
        $this->middleware('permission:hr.workforce_validations.view')->only(['index']);
        $this->middleware('permission:hr.workforce_validations.propose')->only(['propose', 'confirm']);
        $this->middleware('permission:hr.workforce_validations.reconcile')->only([
            'reconcile', 'reconcileBulk', 'bulkPreview', 'bulkReview', 'bulkConfirm', 'confirmManual',
        ]);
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
        $payload = $this->attachDailyLaborSummaries($payload, (int) $store->company_id, (int) $store->id, $start, $end);

        $employees = Employee::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        $pendingCorrectionsCount = $this->inbox->pendingCount((int) $store->company_id, (int) $store->id);

        $viewMode = $request->input('view', 'programados');
        if (! in_array($viewMode, ['programados', 'ausencias'], true)) {
            $viewMode = 'programados';
        }

        $absencesRows = $this->buildAbsencesRows($payload);
        $programadosCount = collect($payload['rows'] ?? [])->filter(function (array $row) {
            return ($row['planned']['intervals'] ?? []) !== []
                || ($row['punched']['intervals'] ?? []) !== [];
        })->count();

        return view('workforce.admin.validations.index', [
            'store' => $store,
            'stores' => $stores,
            'weekStart' => $start,
            'weekEnd' => $end,
            'prevWeek' => $start->subWeek()->toDateString(),
            'nextWeek' => $start->addWeek()->toDateString(),
            'weekNumber' => (int) $start->isoWeek(),
            'payload' => $payload,
            'employees' => $employees,
            'employeeId' => $employeeId,
            'statusFilter' => $status,
            'statuses' => ValidationStatus::all(),
            'viewMode' => $viewMode,
            'absencesRows' => $absencesRows,
            'programadosCount' => $programadosCount,
            'ausenciasCount' => count($absencesRows),
            'canPropose' => $request->user()->hasPermission('hr.workforce_validations.propose'),
            'canReconcile' => $request->user()->hasPermission('hr.workforce_validations.reconcile'),
            'canReopen' => $request->user()->hasPermission('hr.workforce_validations.reopen'),
            'canCorrect' => $request->user()->hasPermission('hr.workforce_punches.correct'),
            'canViewRecords' => $request->user()->hasPermission('hr.workforce_punches.view'),
            'canExport' => $request->user()->hasPermission('hr.workforce_reports.export'),
            'pendingCorrectionsCount' => $pendingCorrectionsCount,
            'focusWorkdayId' => $request->filled('focus_workday') ? (int) $request->input('focus_workday') : null,
            'csrf' => csrf_token(),
            'activeTab' => TimeControlNav::TAB_JORNADA,
        ]);
    }

    /**
     * Filas de ausencias programadas a partir del snapshot del assembler.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function buildAbsencesRows(array $payload): array
    {
        $out = [];
        foreach ($payload['rows'] ?? [] as $row) {
            foreach ($row['planned']['absences'] ?? [] as $abs) {
                $coverage = $abs['coverage_mode'] ?? $abs['coverage'] ?? null;
                $included = match ($coverage) {
                    'included', 'day', 'half', 'hours' => 'included',
                    'excluded', 'none' => 'excluded',
                    default => 'neutral',
                };
                $duration = $abs['covered_minutes']
                    ?? $abs['duration_minutes']
                    ?? $abs['minutes']
                    ?? null;
                $period = $abs['period_label']
                    ?? $abs['label']
                    ?? (($abs['starts_on'] ?? $row['work_date']).(($abs['ends_on'] ?? null) && ($abs['ends_on'] !== ($abs['starts_on'] ?? null))
                        ? ' → '.$abs['ends_on']
                        : ''));

                $out[] = [
                    'employee_id' => $row['employee_id'],
                    'employee_name' => $row['employee_name'],
                    'work_date' => $row['work_date'],
                    'type_name' => $abs['type_name'] ?? $abs['name'] ?? 'Ausencia',
                    'period' => $period,
                    'duration_label' => $duration !== null ? ((int) $duration).' min' : 'Según horario / regla',
                    'coverage' => $included,
                    'coverage_label' => match ($included) {
                        'included' => 'Incluida en cobertura',
                        'excluded' => 'No incluida',
                        default => 'Neutra',
                    },
                    'status_label' => $abs['approval_status'] ?? $abs['status'] ?? 'Programada',
                ];
            }
        }

        return $out;
    }

    /**
     * Enriquece filas con resumen del motor diario (solo lectura; no recalcula).
     *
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
            /** @var WorkforceDailyLaborResult|null $result */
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

    /**
     * Confirma jornada con horas validadas sin crear fichajes ficticios.
     */
    public function confirmManual(Request $request): JsonResponse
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
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'notes' => ['nullable', 'string'],
            'lock_version' => ['nullable', 'integer'],
            'acknowledge_non_working' => ['nullable', 'boolean'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $this->assertStoreAccess((int) $store->id);

        $employee = Employee::query()->findOrFail((int) $data['employee_id']);
        abort_unless((int) $employee->company_id === (int) $store->company_id, 403);

        $row = $this->validations->confirmManualWithoutPunches($request->user(), array_merge($data, [
            'company_id' => (int) $store->company_id,
        ]));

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

    /**
     * Revisión categorizada para el modal de confirmación masiva.
     */
    public function bulkReview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.employee_id' => ['required', 'integer'],
            'items.*.work_date' => ['required', 'date'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $this->assertStoreAccess((int) $store->id);

        $items = collect($data['items'])->map(fn ($i) => [
            'store_id' => (int) $store->id,
            'employee_id' => (int) $i['employee_id'],
            'work_date' => (string) $i['work_date'],
        ])->all();

        $review = $this->bulkConfirm->review((int) $store->company_id, $items);

        return response()->json(['ok' => true] + $review);
    }

    /**
     * Confirmación masiva: reconcile + confirmManual en una transacción.
     */
    public function bulkConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'items_ready' => ['nullable', 'array'],
            'items_ready.*.employee_id' => ['required_with:items_ready', 'integer'],
            'items_ready.*.work_date' => ['required_with:items_ready', 'date'],
            'items_ready.*.lock_version' => ['nullable', 'integer'],
            'items_ready.*.validation_id' => ['nullable', 'integer'],
            'items_manual' => ['nullable', 'array'],
            'items_manual.*.employee_id' => ['required_with:items_manual', 'integer'],
            'items_manual.*.work_date' => ['required_with:items_manual', 'date'],
            'items_manual.*.include' => ['nullable', 'boolean'],
            'items_manual.*.proposal_intervals' => ['nullable', 'array'],
            'items_manual.*.proposal_breaks' => ['nullable', 'array'],
            'items_manual.*.confirmed_schedule_shift_ids' => ['nullable', 'array'],
            'items_manual.*.lock_version' => ['nullable', 'integer'],
            'manual_reason' => ['nullable', 'string', 'max:1000'],
            'confirm_only_valid' => ['nullable', 'boolean'],
        ]);

        $store = Store::query()->findOrFail((int) $data['store_id']);
        $this->assertStoreAccess((int) $store->id);

        try {
            $result = $this->bulkConfirm->confirm($request->user(), (int) $store->company_id, $data);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'errors' => $e->errors(),
                'message' => collect($e->errors())->flatten()->first(),
            ], 422);
        }

        return response()->json($result);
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
