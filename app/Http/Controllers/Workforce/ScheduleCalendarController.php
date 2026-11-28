<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Concerns\EnforcesStoreScope;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WorkforceAbsenceType;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleRole;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleTemplate;
use App\Services\Workforce\ContractProfileService;
use App\Services\Workforce\ScheduleCompensationService;
use App\Services\Workforce\ScheduleCopyService;
use App\Services\Workforce\ScheduleCoverageService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\ScheduleTemplateService;
use App\Services\Workforce\ScheduleVersionDiffService;
use App\Services\Workforce\StoreOperatingHoursService;
use App\Workforce\SchedulePlanUiStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ScheduleCalendarController extends Controller
{
    use EnforcesStoreScope;

    public function __construct(
        private readonly SchedulePlanService $plans,
        private readonly ScheduleCoverageService $coverage,
        private readonly SchedulePublishService $publisher,
        private readonly ScheduleCopyService $copier,
        private readonly ScheduleTemplateService $templates,
        private readonly ContractProfileService $contracts,
        private readonly ScheduleVersionDiffService $diff,
        private readonly StoreOperatingHoursService $operatingHours,
        private readonly ScheduleCompensationService $compensations,
    ) {
        $this->middleware('permission:hr.workforce_schedules.view')->only([
            'index', 'day', 'month', 'changes',
        ]);
        $this->middleware('permission:hr.workforce_schedules.edit')->only([
            'storeShift', 'updateShift', 'storeAbsence', 'updateAbsence',
            'copyWeek', 'paste', 'transferEmployeeWeek', 'undoEmployeeWeekTransfer',
            'applyTemplate', 'bulkRole', 'previewSlot',
        ]);
        $this->middleware('permission:hr.workforce_schedules.delete')->only([
            'destroyShift', 'destroyAbsence', 'deleteBatch', 'restoreDeletedBatch', 'redeleteRestoredBatch',
        ]);
        $this->middleware('permission:hr.workforce_schedules.publish')->only([
            'publish', 'publishPreview', 'publishReview', 'publishBatch',
        ]);
    }

    public function index(Request $request): View
    {
        return $this->renderCalendar($request, 'week');
    }

    public function day(Request $request): View
    {
        return $this->renderCalendar($request, 'day');
    }

    public function month(Request $request): View
    {
        return $this->renderCalendar($request, 'month');
    }

    public function storeShift(Request $request): RedirectResponse|JsonResponse
    {
        $this->mergeNormalizedShiftSlots($request);

        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'employee_id' => ['nullable', 'integer'],
            'schedule_role_id' => ['nullable', 'integer'],
            'planned_break_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'slots' => ['required', 'array', 'min:1'],
            'slots.*.starts_at' => ['required', 'date'],
            'slots.*.ends_at' => ['required', 'date'],
            'slots.*.starts_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'slots.*.ends_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'repeat_weekdays' => ['nullable', 'array'],
            'repeat_weekdays.*' => ['integer', 'between:1,7'],
        ], $this->scheduleValidationMessages(), $this->scheduleValidationAttributes());

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $created = [];
        [$extras, $skipped] = $this->extraWeekdayShiftPayloads(
            $data,
            (int) $draft->plan->company_id,
            (int) $draft->plan->store_id,
        );
        $payloads = array_merge([$data], $extras);
        foreach ($payloads as $payload) {
            try {
                $created[] = $this->plans->createShift($draft, $payload, $request->user());
            } catch (\Illuminate\Validation\ValidationException $e) {
                $day = isset($payload['slots'][0]['starts_at'])
                    ? CarbonImmutable::parse($payload['slots'][0]['starts_at'], 'Europe/Madrid')->format('d/m/Y')
                    : '—';
                $skipped[] = $day.': '.$e->validator->errors()->first();
            }
        }

        if ($created === []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'slots' => $skipped[0] ?? 'No se pudo crear el turno por conflictos.',
            ]);
        }

        $msg = 'Turnos guardados: '.count($created).'.';
        if ($skipped !== []) {
            $msg .= ' Omitidos por conflicto: '.count($skipped).' ('.implode(' · ', $skipped).').';
        }

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'created' => count($created),
                'skipped' => $skipped,
                'message' => $msg,
                'shifts' => collect($created)->map(fn ($s) => $this->shiftCalendarPayload($s))->values(),
                'reload' => true,
            ]);
        }

        return back()->with('status', $msg);
    }

    public function updateShift(Request $request, int $shift): RedirectResponse|JsonResponse
    {
        $model = WorkforceScheduleShift::query()->with(['planVersion.plan', 'slots'])->findOrFail($shift);
        $this->authorizeStoreAccess((int) $model->planVersion->plan->store_id);

        $this->mergeNormalizedShiftSlots($request);

        $data = $request->validate([
            'employee_id' => ['nullable', 'integer'],
            'schedule_role_id' => ['nullable', 'integer'],
            'planned_break_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'slots' => ['nullable', 'array', 'min:1'],
            'slots.*.starts_at' => ['required', 'date'],
            'slots.*.ends_at' => ['required', 'date'],
            'slots.*.starts_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'slots.*.ends_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
        ], $this->scheduleValidationMessages(), $this->scheduleValidationAttributes());

        $updated = $this->plans->updateShift($model, $data, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'shifts' => [$this->shiftCalendarPayload($updated)],
            ]);
        }

        return back()->with('status', 'Turno actualizado.');
    }

    public function destroyShift(Request $request, int $shift): RedirectResponse|JsonResponse
    {
        $model = WorkforceScheduleShift::query()->with(['planVersion.plan', 'slots'])->findOrFail($shift);
        $this->authorizeStoreAccess((int) $model->planVersion->plan->store_id);
        $deleted = $this->plans->deleteShift($model, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'deleted_shift_id' => $deleted['id'],
                'fingerprint' => $deleted['fingerprint'],
                'shifts' => [$deleted],
            ]);
        }

        return back()->with('status', 'Turno eliminado del borrador.');
    }

    public function storeAbsence(Request $request): RedirectResponse|JsonResponse
    {
        $this->mergeNormalizedAbsenceDates($request);

        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'absence_type_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'coverage_mode' => ['nullable', 'in:day,half,custom'],
            'starts_at' => ['nullable'],
            'ends_at' => ['nullable'],
            'covered_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'repeat_weekdays' => ['nullable', 'array'],
            'repeat_weekdays.*' => ['integer', 'between:1,7'],
        ], $this->scheduleValidationMessages(), $this->scheduleValidationAttributes());

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $created = [$this->plans->createAbsence($draft, $data, $request->user())];
        foreach ($this->extraWeekdayAbsencePayloads($data) as $extra) {
            $created[] = $this->plans->createAbsence($draft, $extra, $request->user());
        }

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'created' => count($created),
                'absences' => collect($created)->map(fn ($a) => $this->absenceCalendarPayload($a))->values(),
            ]);
        }

        return back()->with('status', count($created) > 1
            ? 'Ausencias registradas ('.count($created).').'
            : 'Ausencia registrada en borrador.');
    }

    public function updateAbsence(Request $request, int $absence): RedirectResponse|JsonResponse
    {
        $model = WorkforceScheduleAbsence::query()->with('planVersion.plan')->findOrFail($absence);
        $this->authorizeStoreAccess((int) $model->planVersion->plan->store_id);
        $this->mergeNormalizedAbsenceDates($request);

        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'absence_type_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'coverage_mode' => ['nullable', 'in:day,half,custom'],
            'starts_at' => ['nullable'],
            'ends_at' => ['nullable'],
            'covered_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], $this->scheduleValidationMessages(), $this->scheduleValidationAttributes());

        $updated = $this->plans->updateAbsence($model, $data, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'absences' => [$this->absenceCalendarPayload($updated)],
            ]);
        }

        return back()->with('status', 'Ausencia actualizada.');
    }

    public function destroyAbsence(Request $request, int $absence): RedirectResponse|JsonResponse
    {
        $model = WorkforceScheduleAbsence::query()->with('planVersion.plan')->findOrFail($absence);
        $this->authorizeStoreAccess((int) $model->planVersion->plan->store_id);
        $deleted = $this->plans->deleteAbsence($model, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'deleted_absence_id' => $deleted['id'],
                'fingerprint' => $deleted['fingerprint'],
                'absences' => [$deleted],
            ]);
        }

        return back()->with('status', 'Ausencia eliminada del borrador.');
    }

    public function deleteBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'shift_ids' => ['nullable', 'array'],
            'shift_ids.*' => ['integer'],
            'absence_ids' => ['nullable', 'array'],
            'absence_ids.*' => ['integer'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $result = $this->plans->deleteDraftItems(
            $draft,
            $data['shift_ids'] ?? [],
            $data['absence_ids'] ?? [],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'shifts' => $result['shifts'],
            'absences' => $result['absences'],
        ]);
    }

    public function restoreDeletedBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'shifts' => ['nullable', 'array'],
            'shifts.*.id' => ['required', 'integer'],
            'shifts.*.fingerprint' => ['required', 'string'],
            'absences' => ['nullable', 'array'],
            'absences.*.id' => ['required', 'integer'],
            'absences.*.fingerprint' => ['required', 'string'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $result = $this->plans->restoreDeletedDraftItems(
            $draft,
            $data['shifts'] ?? [],
            $data['absences'] ?? [],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'restored_shifts' => $result['shifts'],
            'restored_absences' => $result['absences'],
        ]);
    }

    public function redeleteRestoredBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'shifts' => ['nullable', 'array'],
            'shifts.*.id' => ['required', 'integer'],
            'shifts.*.fingerprint' => ['required', 'string'],
            'absences' => ['nullable', 'array'],
            'absences.*.id' => ['required', 'integer'],
            'absences.*.fingerprint' => ['required', 'string'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $result = $this->plans->redeleteRestoredDraftItems(
            $draft,
            $data['shifts'] ?? [],
            $data['absences'] ?? [],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'shifts' => $result['shifts'],
            'absences' => $result['absences'],
        ]);
    }

    public function publish(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);
        $this->publisher->publish($draft, $request->user(), $data['notes'] ?? null);

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json(['ok' => true]);
        }

        return back()->with('status', 'Planificación publicada. Los turnos sin asignar no se materializan hasta asignarse.');
    }

    public function publishPreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'month' => ['required', 'date'],
        ]);
        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::findOrFail($data['store_id']);
        $month = CarbonImmutable::parse($data['month'], 'Europe/Madrid');
        $weeks = $this->publisher->weeksForMonth($store, $month, $request->user());

        return response()->json([
            'ok' => true,
            'store_id' => (int) $store->id,
            'store_name' => $store->name,
            'month' => $month->format('Y-m'),
            'month_label' => $month->locale('es')->translatedFormat('F Y'),
            'prev_month' => $month->subMonth()->format('Y-m-d'),
            'next_month' => $month->addMonth()->format('Y-m-d'),
            'weeks' => $weeks,
        ]);
    }

    public function publishReview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'weeks' => ['required', 'array', 'min:1'],
            'weeks.*' => ['date'],
        ]);
        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::findOrFail($data['store_id']);
        $review = $this->publisher->review($store, $data['weeks'], $request->user());

        return response()->json(['ok' => true, 'review' => $review]);
    }

    public function publishBatch(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'weeks' => ['required', 'array', 'min:1'],
            'weeks.*' => ['date'],
            'fingerprints' => ['nullable', 'array'],
            'fingerprints.*' => ['nullable', 'string'],
            'batch_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'compensation_decisions' => ['nullable', 'array'],
            'compensation_decisions.*' => ['in:accept,discard'],
        ]);
        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::findOrFail($data['store_id']);

        $result = $this->publisher->publishMany(
            $store,
            $data['weeks'],
            $request->user(),
            $data['batch_id'] ?? (string) Str::uuid(),
            $data['fingerprints'] ?? [],
            $data['notes'] ?? null,
            $data['compensation_decisions'] ?? [],
        );

        $msg = count($result['weeks']) === 1
            ? 'Horario publicado.'
            : sprintf('%d semanas publicadas.', count($result['weeks']));

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json([
                'ok' => true,
                'batch_id' => $result['batch_id'],
                'weeks' => $result['weeks'],
                'compensations' => $result['compensations'] ?? [],
                'message' => $msg,
            ]);
        }

        return back()->with('status', $msg);
    }

    public function changes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'week' => ['required', 'date'],
        ]);
        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::findOrFail($data['store_id']);
        $week = CarbonImmutable::parse($data['week'], 'Europe/Madrid');
        $bundle = $this->plans->getOrCreateDraft($store, $week, $request->user());
        $draft = $bundle['draft']->load(['shifts.slots', 'shifts.employee', 'shifts.role', 'absences.type', 'absences.employee']);
        $published = $bundle['plan']->publishedVersion();
        if ($published) {
            $published->load(['shifts.slots', 'shifts.employee', 'shifts.role', 'absences.type', 'absences.employee', 'publisher']);
        }
        $status = $this->diff->statusForVersions($draft, $published);
        $diff = $this->diff->diff($draft, $published);

        return response()->json([
            'ok' => true,
            'status' => $status,
            'diff' => $diff,
            'published' => $published ? [
                'version' => $published->version,
                'published_at' => $published->published_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'),
                'published_by' => $published->publisher?->name,
            ] : null,
            'draft_version' => $draft->version,
        ]);
    }

    public function copyWeek(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'source_week' => ['required', 'date'],
            'target_week' => ['required', 'date'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'replace_draft' => ['nullable', 'boolean'],
        ]);

        $this->authorizeStoreAccess((int) $data['store_id']);
        $store = Store::findOrFail($data['store_id']);

        $result = $this->copier->copyWeek(
            $store,
            CarbonImmutable::parse($data['source_week']),
            CarbonImmutable::parse($data['target_week']),
            $request->user(),
            $data['employee_ids'] ?? null,
            $request->boolean('replace_draft'),
        );

        $msg = 'Copiados '.$result['copied_shifts'].' turnos.';
        if ($result['skipped_absences'] > 0) {
            $msg .= ' Ausencias restringidas omitidas: '.$result['skipped_absences'].'.';
        }
        if ($result['conflicts'] !== []) {
            $msg .= ' Conflictos omitidos: '.count($result['conflicts']).'. '
                .implode(' ', array_slice($result['conflicts'], 0, 2));
        }

        return back()->with('status', $msg);
    }

    public function paste(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.employee_id' => ['nullable', 'integer'],
            'items.*.schedule_role_id' => ['nullable', 'integer'],
            'items.*.planned_break_minutes' => ['nullable', 'integer'],
            'items.*.notes' => ['nullable', 'string'],
            'items.*.slots' => ['nullable', 'array', 'min:1'],
            'items.*.slots.*.starts_at' => ['required_with:items.*.slots', 'date'],
            'items.*.slots.*.ends_at' => ['required_with:items.*.slots', 'date'],
            'items.*.slots.*.starts_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'items.*.slots.*.ends_utc_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'items.*.slots.*.dst_choice_confirmed' => ['nullable', 'boolean'],
            'items.*.absence_type_id' => ['nullable', 'integer'],
            'items.*.starts_on' => ['required_with:items.*.absence_type_id', 'date'],
            'items.*.ends_on' => ['nullable', 'date'],
            'items.*.coverage_mode' => ['nullable', 'in:day,half,custom'],
            'items.*.covered_minutes' => ['nullable', 'integer', 'min:0'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $result = $this->copier->pasteBlock($draft, $data['items'], $request->user());

        return response()->json($result);
    }

    public function transferEmployeeWeek(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'from_employee_id' => ['required', 'integer'],
            'to_employee_id' => ['required', 'integer', 'different:from_employee_id'],
            'mode' => ['required', 'in:copy,swap'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $result = $this->copier->transferEmployeeWeek(
            $draft,
            (int) $data['from_employee_id'],
            (int) $data['to_employee_id'],
            (string) $data['mode'],
            $request->user(),
            $request->boolean('dry_run'),
        );

        $status = ($result['ok'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    public function undoEmployeeWeekTransfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'undo' => ['required', 'array'],
            'undo.mode' => ['required', 'in:copy,swap'],
        ]);

        // validated() solo conserva claves con regla; el payload completo va en input().
        $undo = $request->input('undo', []);
        if (! is_array($undo) || ! isset($undo['mode'])) {
            $undo = $data['undo'];
        }

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        try {
            $result = $this->copier->undoEmployeeWeekTransfer($draft, $undo, $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->validator->errors()->first() ?: 'No se puede deshacer de forma segura.',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json($result);
    }

    public function applyTemplate(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'integer'],
            'plan_version_id' => ['required', 'integer'],
            'day' => ['required', 'date'],
            'employee_id' => ['nullable', 'integer'],
            'repeat_until' => ['nullable', 'date'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
        ]);

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);
        $template = WorkforceScheduleTemplate::findOrFail($data['template_id']);

        if (! empty($data['repeat_until']) && ! empty($data['weekdays'])) {
            $result = $this->templates->repeatUntil(
                $template,
                $draft,
                CarbonImmutable::parse($data['day']),
                CarbonImmutable::parse($data['repeat_until']),
                $data['weekdays'],
                $request->user(),
                $data['employee_id'] ?? null,
            );
            if ($request->wantsJson()) {
                return response()->json($result);
            }

            return back()->with('status', 'Plantilla repetida: '.$result['created'].' turnos.');
        }

        $shift = $this->templates->applyToDay(
            $template,
            $draft,
            CarbonImmutable::parse($data['day']),
            $request->user(),
            $data['employee_id'] ?? null,
        );

        if ($request->wantsJson()) {
            return response()->json(['shift' => $shift]);
        }

        return back()->with('status', 'Plantilla aplicada.');
    }

    public function bulkRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shift_ids' => ['required', 'array', 'min:1'],
            'shift_ids.*' => ['integer'],
            'schedule_role_id' => ['nullable', 'integer'],
        ]);

        $updated = 0;
        foreach ($data['shift_ids'] as $id) {
            $shift = WorkforceScheduleShift::query()->with('planVersion.plan')->find($id);
            if (! $shift) {
                continue;
            }
            $this->authorizeStoreAccess((int) $shift->planVersion->plan->store_id);
            $this->plans->updateShift($shift, ['schedule_role_id' => $data['schedule_role_id']], $request->user());
            $updated++;
        }

        return response()->json(['updated' => $updated]);
    }

    /**
     * Normaliza franjas desde el editor de celda (fecha + horas) o limpia slots vacíos
     * del formulario antiguo (causa del validation.required en franja 2 opcional).
     */
    private function mergeNormalizedShiftSlots(Request $request): void
    {
        $companyId = (int) session('company_id');
        $storeId = (int) ($request->input('store_id')
            ?? WorkforceSchedulePlanVersion::query()->with('plan')->find($request->input('plan_version_id'))?->plan?->store_id
            ?? 0);

        if ($request->filled('date') && $request->filled('start_time') && $request->filled('end_time')) {
            $date = $request->input('date');
            $offset1 = $this->parseEndDayOffset($request->input('end_day_offset'), $request->boolean('end_next_day'));
            $slots = [
                $this->buildSlotFromDateAndTimes(
                    $date,
                    $request->input('start_time'),
                    $request->input('end_time'),
                    $companyId,
                    $storeId,
                    $offset1,
                    [
                        'start_offset' => $request->input('start_offset'),
                        'end_offset' => $request->input('end_offset'),
                    ]
                ),
            ];
            if ($request->filled('start_time_2') && $request->filled('end_time_2')) {
                $offset2 = $this->parseEndDayOffset($request->input('end_day_offset_2'), $request->boolean('end_next_day_2'));
                $slots[] = $this->buildSlotFromDateAndTimes(
                    $date,
                    $request->input('start_time_2'),
                    $request->input('end_time_2'),
                    $companyId,
                    $storeId,
                    $offset2,
                    [
                        'start_offset' => $request->input('start_offset_2'),
                        'end_offset' => $request->input('end_offset_2'),
                    ]
                );
            }
            $warnings = [];
            $clean = [];
            foreach ($slots as $slot) {
                foreach ($slot['warnings'] ?? [] as $w) {
                    if (! empty($w['message'])) {
                        $warnings[] = $w['message'];
                    }
                }
                $clean[] = [
                    'starts_at' => $slot['starts_at'],
                    'ends_at' => $slot['ends_at'],
                    'starts_utc_offset_minutes' => $slot['starts_utc_offset_minutes'] ?? null,
                    'ends_utc_offset_minutes' => $slot['ends_utc_offset_minutes'] ?? null,
                ];
            }
            $request->merge([
                'slots' => $clean,
                '_slot_warnings' => array_values(array_unique($warnings)),
            ]);

            return;
        }

        // Solo tocar slots si vienen en el payload (evita romper updates parciales / puesto masivo).
        if (! $request->has('slots')) {
            return;
        }

        $slots = [];
        foreach ((array) $request->input('slots', []) as $slot) {
            $start = trim((string) ($slot['starts_at'] ?? ''));
            $end = trim((string) ($slot['ends_at'] ?? ''));
            if ($start === '' || $end === '') {
                continue;
            }
            // Si llegan datetime completos ya resueltos, respetarlos (no reinterpretar).
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $start) && preg_match('/^\d{4}-\d{2}-\d{2}/', $end)) {
                $slots[] = [
                    'starts_at' => str_replace('T', ' ', $start),
                    'ends_at' => str_replace('T', ' ', $end),
                    'starts_utc_offset_minutes' => isset($slot['starts_utc_offset_minutes']) ? (int) $slot['starts_utc_offset_minutes'] : null,
                    'ends_utc_offset_minutes' => isset($slot['ends_utc_offset_minutes']) ? (int) $slot['ends_utc_offset_minutes'] : null,
                ];
                continue;
            }
            $slots[] = [
                'starts_at' => str_replace('T', ' ', $start),
                'ends_at' => str_replace('T', ' ', $end),
                'starts_utc_offset_minutes' => isset($slot['starts_utc_offset_minutes']) ? (int) $slot['starts_utc_offset_minutes'] : null,
                'ends_utc_offset_minutes' => isset($slot['ends_utc_offset_minutes']) ? (int) $slot['ends_utc_offset_minutes'] : null,
            ];
        }
        $request->merge(['slots' => $slots]);
    }

    /**
     * @param  array{start_offset?:?string,end_offset?:?string}  $dstOptions
     * @return array{starts_at:string,ends_at:string,starts_utc_offset_minutes:?int,ends_utc_offset_minutes:?int,warnings?:list<array>}
     */
    private function buildSlotFromDateAndTimes(
        string $date,
        string $startTime,
        string $endTime,
        int $companyId,
        int $storeId,
        ?int $endDayOffset = null,
        array $dstOptions = [],
    ): array {
        if ($storeId <= 0 || $companyId <= 0) {
            $startTime = strlen($startTime) === 5 ? $startTime.':00' : $startTime;
            $endTime = strlen($endTime) === 5 ? $endTime.':00' : $endTime;
            $starts = CarbonImmutable::parse($date.' '.$startTime, 'Europe/Madrid');
            $ends = CarbonImmutable::parse($date.' '.$endTime, 'Europe/Madrid');
            if ($ends->lte($starts)) {
                $ends = $ends->addDay();
            }

            return [
                'starts_at' => $starts->format('Y-m-d H:i:s'),
                'ends_at' => $ends->format('Y-m-d H:i:s'),
                'starts_utc_offset_minutes' => null,
                'ends_utc_offset_minutes' => null,
                'warnings' => [],
            ];
        }

        $resolved = $this->operatingHours->resolveSlot(
            $date,
            $startTime,
            $endTime,
            $companyId,
            $storeId,
            $endDayOffset,
            null,
            [
                'start_offset' => $dstOptions['start_offset'] ?? null,
                'end_offset' => $dstOptions['end_offset'] ?? null,
            ],
        );

        if ($resolved['blocked']) {
            $field = ! empty($resolved['requires_valid_local_time'])
                ? 'end_time'
                : (! empty($resolved['requires_dst_clarification']) ? 'end_offset' : 'end_time');
            throw ValidationException::withMessages([
                $field => $resolved['block_message'] ?: 'Confirma el horario del turno.',
                'end_day_offset' => $resolved['block_message'] ?: 'Confirma el día de salida del turno nocturno.',
                'dst' => $resolved['block_message'] ?: 'Confirma el cambio de horario.',
            ]);
        }

        return [
            'starts_at' => $resolved['starts_at'],
            'ends_at' => $resolved['ends_at'],
            'starts_utc_offset_minutes' => $resolved['starts_utc_offset_minutes'],
            'ends_utc_offset_minutes' => $resolved['ends_utc_offset_minutes'],
            'warnings' => $resolved['warnings'],
        ];
    }

    public function previewSlot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'end_day_offset' => ['nullable', 'integer', 'in:0,1'],
            'end_next_day' => ['nullable', 'boolean'],
            'start_offset' => ['nullable', 'string', 'max:8'],
            'end_offset' => ['nullable', 'string', 'max:8'],
        ]);
        $storeId = (int) $data['store_id'];
        $this->authorizeStoreAccess($storeId);
        $companyId = (int) session('company_id');
        $endDayOffset = $this->parseEndDayOffset($data['end_day_offset'] ?? null, (bool) ($data['end_next_day'] ?? false));

        $resolved = $this->operatingHours->resolveSlot(
            $data['date'],
            $data['start_time'],
            $data['end_time'],
            $companyId,
            $storeId,
            $endDayOffset,
            null,
            [
                'start_offset' => $data['start_offset'] ?? null,
                'end_offset' => $data['end_offset'] ?? null,
            ],
        );

        return response()->json($resolved);
    }

    private function parseEndDayOffset(mixed $offset, bool $endNextDayFlag): ?int
    {
        if ($offset === null || $offset === '') {
            return $endNextDayFlag ? 1 : null;
        }
        $n = (int) $offset;

        return in_array($n, [0, 1], true) ? $n : null;
    }

    private function mergeNormalizedAbsenceDates(Request $request): void
    {
        if ($request->filled('date') && ! $request->filled('starts_on')) {
            $request->merge([
                'starts_on' => $request->input('date'),
                'ends_on' => $request->input('ends_on') ?: $request->input('date'),
            ]);
        }
        if (! $request->filled('ends_on') && $request->filled('starts_on')) {
            $request->merge(['ends_on' => $request->input('starts_on')]);
        }
        if ($request->input('coverage_mode') === 'custom' && $request->filled('custom_hours')) {
            $hours = (float) $request->input('custom_hours');
            $request->merge(['covered_minutes' => (int) round($hours * 60)]);
        }
    }

    /**
     * Repite el turno en otros días de la misma semana reinterpretando cada franja
     * en la fecha destino. Una hora ambigua o inexistente se omite, no se guarda a ciegas.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function extraWeekdayShiftPayloads(array $data, int $companyId, int $storeId): array
    {
        $weekdays = array_map('intval', $data['repeat_weekdays'] ?? []);
        if ($weekdays === [] || empty($data['slots'][0]['starts_at'])) {
            return [[], []];
        }

        $baseStart = CarbonImmutable::parse($data['slots'][0]['starts_at'], 'Europe/Madrid');
        $baseDow = $baseStart->dayOfWeekIso;
        $extras = [];
        $skipped = [];
        foreach ($weekdays as $dow) {
            if ($dow === $baseDow) {
                continue;
            }
            $delta = $dow - $baseDow;
            $dayLabel = $baseStart->addDays($delta)->format('d/m/Y');
            try {
                $slots = [];
                foreach ($data['slots'] as $slot) {
                    $start = $this->operatingHours->shiftWallClock((string) $slot['starts_at'], $delta);
                    $end = $this->operatingHours->shiftWallClock((string) $slot['ends_at'], $delta);
                    $endDayOffset = $start['date'] === $end['date'] ? 0 : 1;
                    $slots[] = $this->operatingHours->reconcileCopiedSlot(
                        $start['date'],
                        $start['time'],
                        $end['time'],
                        $companyId,
                        $storeId,
                        $endDayOffset,
                    );
                }
                $extras[] = array_merge($data, ['slots' => $slots]);
            } catch (ValidationException $e) {
                $detail = collect($e->errors())->flatten()->filter()->first() ?: 'No se pudo repetir el turno.';
                $skipped[] = $dayLabel.': '.$detail;
            }
        }

        return [$extras, $skipped];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function extraWeekdayAbsencePayloads(array $data): array
    {
        $weekdays = array_map('intval', $data['repeat_weekdays'] ?? []);
        if ($weekdays === []) {
            return [];
        }
        $base = CarbonImmutable::parse($data['starts_on'], 'Europe/Madrid');
        $extras = [];
        foreach ($weekdays as $dow) {
            if ($dow === $base->dayOfWeekIso) {
                continue;
            }
            $delta = $dow - $base->dayOfWeekIso;
            $day = $base->addDays($delta)->toDateString();
            $extras[] = array_merge($data, [
                'starts_on' => $day,
                'ends_on' => $day,
            ]);
        }

        return $extras;
    }

    /** @return array<string, string> */
    private function scheduleValidationMessages(): array
    {
        return [
            'slots.required' => 'Indica al menos una franja horaria (inicio y fin).',
            'slots.min' => 'Indica al menos una franja horaria (inicio y fin).',
            'slots.*.starts_at.required' => 'La hora de inicio es obligatoria.',
            'slots.*.ends_at.required' => 'La hora de fin es obligatoria.',
            'employee_id.required' => 'Selecciona un empleado para la ausencia.',
            'absence_type_id.required' => 'Selecciona el tipo de ausencia.',
            'starts_on.required' => 'La fecha de la ausencia es obligatoria.',
            'plan_version_id.required' => 'No hay un borrador de planificación activo.',
            'date.required' => 'La fecha es obligatoria.',
            'start_time.required' => 'La hora de inicio es obligatoria.',
            'end_time.required' => 'La hora de fin es obligatoria.',
        ];
    }

    /** @return array<string, string> */
    private function scheduleValidationAttributes(): array
    {
        return [
            'plan_version_id' => 'versión del plan',
            'employee_id' => 'empleado',
            'schedule_role_id' => 'puesto',
            'absence_type_id' => 'tipo de ausencia',
            'starts_on' => 'fecha de inicio',
            'ends_on' => 'fecha de fin',
            'slots' => 'franjas horarias',
            'date' => 'fecha',
            'start_time' => 'hora de inicio',
            'end_time' => 'hora de fin',
        ];
    }

    private function isCalendarJsonRequest(Request $request): bool
    {
        if ($request->expectsJson() || $request->ajax() || $request->wantsJson()) {
            return true;
        }

        $accept = strtolower((string) $request->header('Accept', ''));

        return str_contains($accept, 'application/json');
    }

    /**
     * Payload ligero para pintar el bloque en el calendario sin recarga completa.
     *
     * @return array<string, mixed>
     */
    private function shiftCalendarPayload(WorkforceScheduleShift $shift): array
    {
        $shift->loadMissing(['slots', 'role']);
        $slots = [];
        foreach ($shift->slots as $slot) {
            $start = $slot->startsInstant();
            $end = $slot->endsInstant();
            $startOff = $slot->starts_utc_offset_minutes;
            $endOff = $slot->ends_utc_offset_minutes;
            $slots[] = [
                'starts_at' => CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
                'ends_at' => CarbonImmutable::parse($slot->getRawOriginal('ends_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
                'start_time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'),
                'date' => $start->toDateString(),
                'crosses_midnight' => $start->toDateString() !== $end->toDateString(),
                'starts_utc_offset_minutes' => $startOff,
                'ends_utc_offset_minutes' => $endOff,
                'start_offset' => $startOff !== null ? $this->operatingHours->minutesToOffset((int) $startOff) : null,
                'end_offset' => $endOff !== null ? $this->operatingHours->minutesToOffset((int) $endOff) : null,
                'duration_minutes' => $slot->durationMinutes(),
            ];
        }

        $color = $shift->role?->color ?: '#64748B';

        return [
            'id' => $shift->id,
            'employee_id' => $shift->employee_id,
            'schedule_role_id' => $shift->schedule_role_id,
            'role_name' => $shift->role?->name ?: 'Turno',
            'role_color' => $color,
            'text_color' => $this->contrastTextColor($color),
            'planned_break_minutes' => (int) $shift->planned_break_minutes,
            'notes' => $shift->notes,
            'slots' => $slots,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function absenceCalendarPayload(WorkforceScheduleAbsence $absence): array
    {
        $absence->loadMissing('type');
        $startsOn = CarbonImmutable::parse($absence->getRawOriginal('starts_on'), 'Europe/Madrid')->toDateString();
        $endsOn = CarbonImmutable::parse($absence->getRawOriginal('ends_on'), 'Europe/Madrid')->toDateString();

        return [
            'id' => $absence->id,
            'employee_id' => $absence->employee_id,
            'absence_type_id' => $absence->absence_type_id,
            'type_name' => $absence->type?->name ?: 'Ausencia',
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'coverage_mode' => $absence->coverage_mode,
            'covered_minutes' => $absence->covered_minutes,
            'notes' => $absence->notes,
            'coverage_label' => match ($absence->coverage_mode) {
                'half' => 'Medio día',
                'custom' => 'Personalizado',
                default => 'Todo el día',
            },
        ];
    }

    private function contrastTextColor(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            return '#ffffff';
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        $yiq = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;

        return $yiq >= 160 ? '#0f172a' : '#ffffff';
    }

    private function renderCalendar(Request $request, string $viewMode): View
    {
        $stores = $this->storesForCurrentUser()->sortBy('name')->values();
        $storeId = $request->filled('store_id')
            ? (int) $request->input('store_id')
            : ($stores->first()?->id);

        abort_unless($storeId, 404, 'No hay establecimientos disponibles.');
        $this->authorizeStoreAccess($storeId);
        $store = Store::findOrFail($storeId);

        $anchor = $request->filled('week')
            ? CarbonImmutable::parse($request->input('week'))
            : ($request->filled('date')
                ? CarbonImmutable::parse($request->input('date'))
                : CarbonImmutable::now('Europe/Madrid'));

        [$weekStart, $weekEnd] = $this->plans->weekBounds($anchor);
        $bundle = $this->plans->getOrCreateDraft($store, $weekStart, $request->user());
        $draft = $bundle['draft']->load([
            'shifts.slots',
            'shifts.role',
            'shifts.employee',
            'absences.type',
            'absences.employee',
            'plan',
        ]);
        $published = $bundle['plan']->publishedVersion();

        $employees = $this->plans->employeesForStore($store);
        $roles = WorkforceScheduleRole::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(fn ($r) => $r->isAvailableForStore($store->id))
            ->values();

        $absenceTypes = WorkforceAbsenceType::query()
            ->forCompany((int) $store->company_id)
            ->active()
            ->where('is_absence_block', true)
            ->orderBy('sort_order')
            ->get();

        $templates = WorkforceScheduleTemplate::query()
            ->where('is_active', true)
            ->where(function ($q) use ($store) {
                $q->whereNull('store_id')->orWhere('store_id', $store->id);
            })
            ->orderBy('name')
            ->with('slots')
            ->get();

        $summaries = [];
        foreach ($employees as $employee) {
            $summaries[$employee->id] = $this->coverage->summarizeEmployeeWeek(
                $employee,
                $draft,
                $weekStart,
                $weekEnd,
            );
        }

        $compensationProposals = collect(
            $this->compensations->proposeForDraftWeek($store, $draft, $weekStart, $weekEnd, $employees)
        )->keyBy('employee_id');

        $unassignedMinutes = $draft->shifts->whereNull('employee_id')->sum(fn ($s) => $s->plannedMinutes());

        $days = collect(range(0, 6))->map(fn ($i) => $weekStart->addDays($i));
        $contractLabelFrom = $weekStart;
        $contractLabelTo = $weekEnd;
        if ($viewMode === 'day') {
            $dayAnchor = $anchor->startOfDay();
            $days = collect([$dayAnchor]);
            $contractLabelFrom = $dayAnchor;
            $contractLabelTo = $dayAnchor;
            // Plan de la semana que contiene el día (misma lógica de borrador).
        }

        $contractLabels = [];
        foreach ($employees as $employee) {
            $contractLabels[$employee->id] = $this->contracts->contractHoursLabelForRange(
                $employee,
                $contractLabelFrom,
                $contractLabelTo,
            );
        }

        $monthStart = $anchor->startOfMonth();
        $monthEnd = $anchor->endOfMonth();
        $monthCells = [];
        $monthWeekStatuses = [];
        if ($viewMode === 'month') {
            $weekDrafts = [];
            $cursorWeek = $monthStart->startOfWeek(CarbonImmutable::MONDAY);
            $lastWeek = $monthEnd->startOfWeek(CarbonImmutable::MONDAY);
            while ($cursorWeek->lte($lastWeek)) {
                $key = $cursorWeek->toDateString();
                $weekBundle = $this->plans->getOrCreateDraft($store, $cursorWeek, $request->user());
                $weekDrafts[$key] = $weekBundle['draft']->load(['shifts.slots', 'absences']);
                $monthWeekStatuses[$key] = $this->diff->statusForPlan($weekBundle['plan']);
                $cursorWeek = $cursorWeek->addWeek();
            }

            $cursor = $monthStart->startOfWeek(CarbonImmutable::MONDAY);
            $last = $monthEnd->endOfWeek(CarbonImmutable::SUNDAY);
            while ($cursor->lte($last)) {
                $date = $cursor->toDateString();
                $weekKey = $cursor->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
                $weekDraft = $weekDrafts[$weekKey] ?? null;
                $shiftCount = 0;
                $absenceCount = 0;
                if ($weekDraft) {
                    $shiftCount = $weekDraft->shifts->sum(fn ($shift) => $shift->slots->filter(
                        fn ($slot) => $slot->starts_at->timezone('Europe/Madrid')->toDateString() === $date
                    )->count());
                    $absenceCount = $weekDraft->absences->filter(
                        fn ($absence) => $date >= $absence->starts_on->toDateString() && $date <= $absence->ends_on->toDateString()
                    )->count();
                }
                $monthCells[] = [
                    'date' => $cursor,
                    'in_month' => $cursor->month === $monthStart->month,
                    'shift_count' => $shiftCount,
                    'absence_count' => $absenceCount,
                    'is_today' => $cursor->isToday(),
                    'week_start' => $weekKey,
                    'week_status' => $monthWeekStatuses[$weekKey]['status'] ?? SchedulePlanUiStatus::UNPLANNED,
                ];
                $cursor = $cursor->addDay();
            }
        }

        $planStatus = $this->diff->statusForVersions($draft, $published);
        $versions = $bundle['plan']->versions()->orderByDesc('version')->limit(12)->get();

        return view('workforce.admin.schedules.calendar', [
            'viewMode' => $viewMode,
            'stores' => $stores,
            'store' => $store,
            'plan' => $bundle['plan'],
            'draft' => $draft,
            'published' => $published,
            'planStatus' => $planStatus,
            'employees' => $employees,
            'roles' => $roles,
            'absenceTypes' => $absenceTypes,
            'templates' => $templates,
            'weekStart' => $weekStart,
            'weekEnd' => $weekEnd,
            'days' => $days,
            'anchor' => $anchor,
            'summaries' => $summaries,
            'compensationProposals' => $compensationProposals,
            'contractLabels' => $contractLabels,
            'unassignedMinutes' => $unassignedMinutes,
            'canEdit' => $request->user()->hasPermission('hr.workforce_schedules.edit'),
            'canDelete' => $request->user()->hasPermission('hr.workforce_schedules.delete'),
            'canPublish' => $request->user()->hasPermission('hr.workforce_schedules.publish'),
            'canManageScheduleRoles' => $request->user()->hasPermission('settings.workforce_schedule_roles.manage'),
            'prevWeek' => $weekStart->subWeek()->toDateString(),
            'nextWeek' => $weekStart->addWeek()->toDateString(),
            'prevDay' => $anchor->subDay()->toDateString(),
            'nextDay' => $anchor->addDay()->toDateString(),
            'prevMonth' => $monthStart->subMonth()->toDateString(),
            'nextMonth' => $monthStart->addMonth()->toDateString(),
            'monthStart' => $monthStart,
            'monthCells' => $monthCells,
            'monthWeekStatuses' => $monthWeekStatuses,
            'versions' => $versions,
        ]);
    }
}
