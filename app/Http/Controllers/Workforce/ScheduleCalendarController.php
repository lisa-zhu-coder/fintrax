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
use App\Services\Workforce\ScheduleCopyService;
use App\Services\Workforce\ScheduleCoverageService;
use App\Services\Workforce\SchedulePlanService;
use App\Services\Workforce\SchedulePublishService;
use App\Services\Workforce\ScheduleTemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
    ) {
        $this->middleware('permission:hr.workforce_schedules.view')->only(['index', 'day', 'month', 'showJson']);
        $this->middleware('permission:hr.workforce_schedules.edit')->except(['index', 'day', 'month', 'showJson']);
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
            'repeat_weekdays' => ['nullable', 'array'],
            'repeat_weekdays.*' => ['integer', 'between:1,7'],
        ], $this->scheduleValidationMessages(), $this->scheduleValidationAttributes());

        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);

        $created = [];
        $skipped = [];
        $payloads = array_merge([$data], $this->extraWeekdayShiftPayloads($data));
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
        $model = WorkforceScheduleShift::query()->with('planVersion.plan')->findOrFail($shift);
        $this->authorizeStoreAccess((int) $model->planVersion->plan->store_id);
        $this->plans->deleteShift($model, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json(['ok' => true, 'deleted_shift_id' => $shift]);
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
        $this->plans->deleteAbsence($model, $request->user());

        if ($this->isCalendarJsonRequest($request)) {
            return response()->json(['ok' => true, 'deleted_absence_id' => $absence]);
        }

        return back()->with('status', 'Ausencia eliminada del borrador.');
    }

    public function publish(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'plan_version_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $draft = WorkforceSchedulePlanVersion::query()->with('plan')->findOrFail($data['plan_version_id']);
        $this->authorizeStoreAccess((int) $draft->plan->store_id);
        $this->publisher->publish($draft, $request->user(), $data['notes'] ?? null);

        return back()->with('status', 'Planificación publicada. Los turnos sin asignar no se materializan hasta asignarse.');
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
            $msg .= ' Conflictos omitidos: '.count($result['conflicts']).'.';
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
        if ($request->filled('date') && $request->filled('start_time') && $request->filled('end_time')) {
            $date = $request->input('date');
            $slots = [
                $this->buildSlotFromDateAndTimes($date, $request->input('start_time'), $request->input('end_time')),
            ];
            if ($request->filled('start_time_2') && $request->filled('end_time_2')) {
                $slots[] = $this->buildSlotFromDateAndTimes($date, $request->input('start_time_2'), $request->input('end_time_2'));
            }
            $request->merge(['slots' => $slots]);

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
            $slots[] = [
                'starts_at' => str_replace('T', ' ', $start),
                'ends_at' => str_replace('T', ' ', $end),
            ];
        }
        $request->merge(['slots' => $slots]);
    }

    private function buildSlotFromDateAndTimes(string $date, string $startTime, string $endTime): array
    {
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
        ];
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
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function extraWeekdayShiftPayloads(array $data): array
    {
        $weekdays = array_map('intval', $data['repeat_weekdays'] ?? []);
        if ($weekdays === [] || empty($data['slots'][0]['starts_at'])) {
            return [];
        }

        $baseStart = CarbonImmutable::parse($data['slots'][0]['starts_at'], 'Europe/Madrid');
        $baseDow = $baseStart->dayOfWeekIso;
        $extras = [];
        foreach ($weekdays as $dow) {
            if ($dow === $baseDow) {
                continue;
            }
            $delta = $dow - $baseDow;
            $slots = [];
            foreach ($data['slots'] as $slot) {
                $slots[] = [
                    'starts_at' => CarbonImmutable::parse($slot['starts_at'], 'Europe/Madrid')->addDays($delta)->format('Y-m-d H:i:s'),
                    'ends_at' => CarbonImmutable::parse($slot['ends_at'], 'Europe/Madrid')->addDays($delta)->format('Y-m-d H:i:s'),
                ];
            }
            $extras[] = array_merge($data, ['slots' => $slots]);
        }

        return $extras;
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
            $start = CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid');
            $end = CarbonImmutable::parse($slot->getRawOriginal('ends_at'), 'Europe/Madrid');
            $slots[] = [
                'starts_at' => $start->format('Y-m-d H:i:s'),
                'ends_at' => $end->format('Y-m-d H:i:s'),
                'start_time' => $start->format('H:i'),
                'end_time' => $end->format('H:i'),
                'date' => $start->toDateString(),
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

        $unassignedMinutes = $draft->shifts->whereNull('employee_id')->sum(fn ($s) => $s->plannedMinutes());

        $days = collect(range(0, 6))->map(fn ($i) => $weekStart->addDays($i));
        if ($viewMode === 'day') {
            $dayAnchor = $anchor->startOfDay();
            $days = collect([$dayAnchor]);
            // Plan de la semana que contiene el día (misma lógica de borrador).
        }

        $monthStart = $anchor->startOfMonth();
        $monthEnd = $anchor->endOfMonth();
        $monthCells = [];
        if ($viewMode === 'month') {
            $weekDrafts = [];
            $cursorWeek = $monthStart->startOfWeek(CarbonImmutable::MONDAY);
            $lastWeek = $monthEnd->startOfWeek(CarbonImmutable::MONDAY);
            while ($cursorWeek->lte($lastWeek)) {
                $key = $cursorWeek->toDateString();
                $weekDrafts[$key] = $this->plans->getOrCreateDraft($store, $cursorWeek, $request->user())['draft']
                    ->load(['shifts.slots', 'absences']);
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
                ];
                $cursor = $cursor->addDay();
            }
        }

        $versions = $bundle['plan']->versions()->orderByDesc('version')->limit(12)->get();

        return view('workforce.admin.schedules.calendar', [
            'viewMode' => $viewMode,
            'stores' => $stores,
            'store' => $store,
            'plan' => $bundle['plan'],
            'draft' => $draft,
            'published' => $published,
            'employees' => $employees,
            'roles' => $roles,
            'absenceTypes' => $absenceTypes,
            'templates' => $templates,
            'weekStart' => $weekStart,
            'weekEnd' => $weekEnd,
            'days' => $days,
            'anchor' => $anchor,
            'summaries' => $summaries,
            'unassignedMinutes' => $unassignedMinutes,
            'canEdit' => $request->user()->hasPermission('hr.workforce_schedules.edit'),
            'prevWeek' => $weekStart->subWeek()->toDateString(),
            'nextWeek' => $weekStart->addWeek()->toDateString(),
            'prevDay' => $anchor->subDay()->toDateString(),
            'nextDay' => $anchor->addDay()->toDateString(),
            'prevMonth' => $monthStart->subMonth()->toDateString(),
            'nextMonth' => $monthStart->addMonth()->toDateString(),
            'monthStart' => $monthStart,
            'monthCells' => $monthCells,
            'versions' => $versions,
        ]);
    }
}
