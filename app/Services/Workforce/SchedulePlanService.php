<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SchedulePlanService
{
    public function __construct(
        private readonly ScheduleConflictService $conflicts,
    ) {}

    public function weekBounds(CarbonImmutable $anyDayInWeek): array
    {
        $start = $anyDayInWeek->startOfWeek(CarbonImmutable::MONDAY);
        $end = $start->addDays(6);

        return [$start, $end];
    }

    public function getOrCreateDraft(Store $store, CarbonImmutable $weekStart, User $actor): array
    {
        [$start, $end] = $this->weekBounds($weekStart);

        return DB::transaction(function () use ($store, $start, $end, $actor) {
            // whereDate evita desajustes SQLite date vs datetime en firstOrCreate.
            $plan = WorkforceSchedulePlan::query()
                ->where('store_id', $store->id)
                ->whereDate('period_start', $start->toDateString())
                ->first();

            if (! $plan) {
                $plan = WorkforceSchedulePlan::create([
                    'company_id' => $store->company_id,
                    'store_id' => $store->id,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'timezone' => 'Europe/Madrid',
                ]);
            }

            $draft = $plan->versions()->where('status', 'draft')->orderByDesc('version')->first();
            $published = $plan->versions()->where('status', 'published')->orderByDesc('version')->first();
            if (! $draft) {
                $lastVersion = (int) $plan->versions()->max('version');
                $draft = WorkforceSchedulePlanVersion::create([
                    'plan_id' => $plan->id,
                    'status' => 'draft',
                    'version' => $lastVersion + 1,
                    'created_by' => $actor->id,
                ]);

                // Si hay publicada, clonar a borrador (todas las ausencias; sin filtro copy_allowed).
                if ($published) {
                    $this->cloneVersionContents($published, $draft);
                }
            }
            // No restaurar ausencias desde publicada en cada carga: una eliminación
            // intencional del borrador debe persistir hasta la siguiente publicación.

            return ['plan' => $plan->fresh(), 'draft' => $draft->fresh()];
        });
    }

    /**
     * Copia al borrador solo las ausencias de la publicada que aún no existen
     * (misma identidad lógica), sin duplicar ni tocar las ya editadas en borrador.
     */
    public function restoreMissingAbsencesFromPublished(
        WorkforceSchedulePlanVersion $published,
        WorkforceSchedulePlanVersion $draft,
    ): int {
        if (! $draft->isDraft() || $published->status !== 'published') {
            return 0;
        }

        $published->loadMissing('absences');
        $draft->loadMissing('absences');

        $existing = [];
        foreach ($draft->absences as $absence) {
            $existing[$this->absenceIdentityKey($absence)] = true;
        }

        $restored = 0;
        foreach ($published->absences as $absence) {
            $key = $this->absenceIdentityKey($absence);
            if (isset($existing[$key])) {
                continue;
            }
            WorkforceScheduleAbsence::create([
                'plan_version_id' => $draft->id,
                'employee_id' => $absence->employee_id,
                'absence_type_id' => $absence->absence_type_id,
                'starts_on' => $absence->starts_on,
                'ends_on' => $absence->ends_on,
                'starts_at' => $absence->starts_at,
                'ends_at' => $absence->ends_at,
                'coverage_mode' => $absence->coverage_mode,
                'covered_minutes' => $absence->covered_minutes,
                'approval_status' => $absence->approval_status,
                'vacation_day_id' => $absence->vacation_day_id,
                'notes' => $absence->notes,
            ]);
            $existing[$key] = true;
            $restored++;
        }

        return $restored;
    }

    private function absenceIdentityKey(WorkforceScheduleAbsence $absence): string
    {
        $starts = $absence->starts_on instanceof \DateTimeInterface
            ? $absence->starts_on->format('Y-m-d')
            : (string) $absence->starts_on;
        $ends = $absence->ends_on instanceof \DateTimeInterface
            ? $absence->ends_on->format('Y-m-d')
            : (string) $absence->ends_on;

        return implode(':', [
            (int) $absence->employee_id,
            (int) ($absence->absence_type_id ?? 0),
            $starts,
            $ends,
            (string) $absence->coverage_mode,
            (string) ($absence->covered_minutes ?? ''),
        ]);
    }

    public function createShift(WorkforceSchedulePlanVersion $draft, array $data, User $actor): WorkforceScheduleShift
    {
        $this->assertDraft($draft);

        $slots = $data['slots'] ?? [];
        if ($slots === []) {
            throw ValidationException::withMessages(['slots' => 'Indica al menos una franja horaria.']);
        }

        $this->conflicts->assertShiftSlotsValid($slots);
        if (! empty($data['employee_id'])) {
            $this->conflicts->assertEmployeeAssignable((int) $data['employee_id'], (int) $draft->plan->store_id);
            $this->conflicts->assertNoOverlapForEmployee($draft, (int) $data['employee_id'], $slots);
            $this->conflicts->assertNoAbsenceConflict($draft, (int) $data['employee_id'], $slots);
        }

        return DB::transaction(function () use ($draft, $data, $slots, $actor) {
            $shift = WorkforceScheduleShift::create([
                'plan_version_id' => $draft->id,
                'store_id' => $draft->plan->store_id,
                'employee_id' => $data['employee_id'] ?? null,
                'schedule_role_id' => $data['schedule_role_id'] ?? null,
                'source_template_id' => $data['source_template_id'] ?? null,
                'planned_break_minutes' => (int) ($data['planned_break_minutes'] ?? 0),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach (array_values($slots) as $i => $slot) {
                WorkforceScheduleShiftSlot::create([
                    'schedule_shift_id' => $shift->id,
                    'starts_at' => $slot['starts_at'],
                    'ends_at' => $slot['ends_at'],
                    'starts_utc_offset_minutes' => $slot['starts_utc_offset_minutes'] ?? null,
                    'ends_utc_offset_minutes' => $slot['ends_utc_offset_minutes'] ?? null,
                    'sort_order' => $i,
                ]);
            }

            $this->audit($actor, 'schedule.shift.created', $shift, null, $shift->load('slots')->toArray(), $draft->plan->store_id, $draft->plan->company_id);

            return $shift->fresh(['slots', 'role', 'employee']);
        });
    }

    public function updateShift(WorkforceScheduleShift $shift, array $data, User $actor): WorkforceScheduleShift
    {
        $draft = $shift->planVersion;
        $this->assertDraft($draft);

        $slots = $data['slots'] ?? null;
        if (is_array($slots)) {
            $this->conflicts->assertShiftSlotsValid($slots);
            $employeeId = array_key_exists('employee_id', $data) ? $data['employee_id'] : $shift->employee_id;
            if ($employeeId) {
                $this->conflicts->assertEmployeeAssignable((int) $employeeId, (int) $draft->plan->store_id);
                $this->conflicts->assertNoOverlapForEmployee($draft, (int) $employeeId, $slots, $shift->id);
                $this->conflicts->assertNoAbsenceConflict($draft, (int) $employeeId, $slots);
            }
        }

        return DB::transaction(function () use ($shift, $data, $slots, $actor, $draft) {
            $before = $shift->load('slots')->toArray();
            $shift->fill([
                'employee_id' => array_key_exists('employee_id', $data) ? $data['employee_id'] : $shift->employee_id,
                'schedule_role_id' => array_key_exists('schedule_role_id', $data) ? $data['schedule_role_id'] : $shift->schedule_role_id,
                'planned_break_minutes' => array_key_exists('planned_break_minutes', $data) ? (int) $data['planned_break_minutes'] : $shift->planned_break_minutes,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $shift->notes,
            ])->save();

            if (is_array($slots)) {
                $shift->slots()->delete();
                foreach (array_values($slots) as $i => $slot) {
                    WorkforceScheduleShiftSlot::create([
                        'schedule_shift_id' => $shift->id,
                        'starts_at' => $slot['starts_at'],
                        'ends_at' => $slot['ends_at'],
                        'starts_utc_offset_minutes' => $slot['starts_utc_offset_minutes'] ?? null,
                        'ends_utc_offset_minutes' => $slot['ends_utc_offset_minutes'] ?? null,
                        'sort_order' => $i,
                    ]);
                }
            }

            $this->audit($actor, 'schedule.shift.updated', $shift, $before, $shift->fresh('slots')->toArray(), $draft->plan->store_id, $draft->plan->company_id);

            return $shift->fresh(['slots', 'role', 'employee']);
        });
    }

    /**
     * Soft-delete del turno conservando franjas e IDs para poder deshacer con restore().
     *
     * @return array{id: int, fingerprint: string}
     */
    public function deleteShift(WorkforceScheduleShift $shift, User $actor): array
    {
        $draft = $shift->planVersion;
        $this->assertDraft($draft);

        return DB::transaction(function () use ($shift, $actor, $draft) {
            $shift->loadMissing('slots');
            $before = $shift->toArray();
            $fingerprint = $this->shiftContentFingerprint($shift);
            // Soft-delete sin borrar slots: permite restaurar el mismo id/uuid.
            $shift->delete();
            $this->audit($actor, 'schedule.shift.deleted', $shift, $before, null, $draft->plan->store_id, $draft->plan->company_id);

            return [
                'id' => (int) $shift->id,
                'fingerprint' => $fingerprint,
            ];
        });
    }

    public function createAbsence(WorkforceSchedulePlanVersion $draft, array $data, User $actor): WorkforceScheduleAbsence
    {
        $this->assertDraft($draft);
        $this->conflicts->assertEmployeeAssignable((int) $data['employee_id'], (int) $draft->plan->store_id);

        return DB::transaction(function () use ($draft, $data, $actor) {
            $absence = WorkforceScheduleAbsence::create([
                'plan_version_id' => $draft->id,
                'employee_id' => $data['employee_id'],
                'absence_type_id' => $data['absence_type_id'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? $data['starts_on'],
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'coverage_mode' => $data['coverage_mode'] ?? 'day',
                'covered_minutes' => $data['covered_minutes'] ?? null,
                'approval_status' => $data['approval_status'] ?? 'approved',
                'vacation_day_id' => $data['vacation_day_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->audit($actor, 'schedule.absence.created', $absence, null, $absence->toArray(), $draft->plan->store_id, $draft->plan->company_id);

            return $absence->fresh('type');
        });
    }

    public function updateAbsence(WorkforceScheduleAbsence $absence, array $data, User $actor): WorkforceScheduleAbsence
    {
        $draft = $absence->planVersion;
        $this->assertDraft($draft);
        $this->conflicts->assertEmployeeAssignable((int) $data['employee_id'], (int) $draft->plan->store_id);

        return DB::transaction(function () use ($absence, $data, $actor, $draft) {
            $before = $absence->toArray();
            $absence->fill([
                'employee_id' => $data['employee_id'],
                'absence_type_id' => $data['absence_type_id'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? $data['starts_on'],
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'coverage_mode' => $data['coverage_mode'] ?? $absence->coverage_mode,
                'covered_minutes' => array_key_exists('covered_minutes', $data) ? $data['covered_minutes'] : $absence->covered_minutes,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $absence->notes,
            ])->save();

            $this->audit($actor, 'schedule.absence.updated', $absence, $before, $absence->fresh()->toArray(), $draft->plan->store_id, $draft->plan->company_id);

            return $absence->fresh('type');
        });
    }

    /**
     * @return array{id: int, fingerprint: string}
     */
    public function deleteAbsence(WorkforceScheduleAbsence $absence, User $actor): array
    {
        $draft = $absence->planVersion;
        $this->assertDraft($draft);
        $this->assertAbsenceDeletableFromDraft($absence);

        return DB::transaction(function () use ($absence, $actor, $draft) {
            $before = $absence->toArray();
            $fingerprint = $this->absenceContentFingerprint($absence);
            $absence->delete();
            $this->audit($actor, 'schedule.absence.deleted', $absence, $before, null, $draft->plan->store_id, $draft->plan->company_id);

            return [
                'id' => (int) $absence->id,
                'fingerprint' => $fingerprint,
            ];
        });
    }

    /**
     * Elimina en una sola transacción turnos y/o ausencias del borrador (unidad de undo).
     *
     * @param  list<int>  $shiftIds
     * @param  list<int>  $absenceIds
     * @return array{shifts: list<array{id: int, fingerprint: string}>, absences: list<array{id: int, fingerprint: string}>}
     */
    public function deleteDraftItems(
        WorkforceSchedulePlanVersion $draft,
        array $shiftIds,
        array $absenceIds,
        User $actor,
    ): array {
        $this->assertDraft($draft);

        $shiftIds = array_values(array_unique(array_map('intval', $shiftIds)));
        $absenceIds = array_values(array_unique(array_map('intval', $absenceIds)));
        if ($shiftIds === [] && $absenceIds === []) {
            throw ValidationException::withMessages(['items' => 'No hay elementos que eliminar.']);
        }

        return DB::transaction(function () use ($draft, $shiftIds, $absenceIds, $actor) {
            $shiftsOut = [];
            $absencesOut = [];
            $loadedShifts = [];
            $loadedAbsences = [];

            foreach ($shiftIds as $id) {
                $shift = $draft->shifts()->with('slots')->whereKey($id)->first();
                if (! $shift) {
                    throw ValidationException::withMessages([
                        'shifts' => 'El turno #'.$id.' ya no está disponible en este borrador.',
                    ]);
                }
                $loadedShifts[] = $shift;
            }

            foreach ($absenceIds as $id) {
                $absence = $draft->absences()->whereKey($id)->first();
                if (! $absence) {
                    throw ValidationException::withMessages([
                        'absences' => 'La ausencia #'.$id.' ya no está disponible en este borrador.',
                    ]);
                }
                $this->assertAbsenceDeletableFromDraft($absence);
                $loadedAbsences[] = $absence;
            }

            foreach ($loadedShifts as $shift) {
                $shiftsOut[] = $this->deleteShift($shift, $actor);
            }

            foreach ($loadedAbsences as $absence) {
                $absencesOut[] = $this->deleteAbsence($absence, $actor);
            }

            $this->audit($actor, 'schedule.items.batch_deleted', $draft, [
                'shift_ids' => $shiftIds,
                'absence_ids' => $absenceIds,
            ], [
                'shifts' => $shiftsOut,
                'absences' => $absencesOut,
            ], $draft->plan->store_id, $draft->plan->company_id);

            return [
                'shifts' => $shiftsOut,
                'absences' => $absencesOut,
            ];
        });
    }

    /**
     * Restaura turnos/ausencias soft-deleted conservando IDs. Todo-o-nada.
     *
     * @param  list<array{id: int|string, fingerprint: string}>  $shifts
     * @param  list<array{id: int|string, fingerprint: string}>  $absences
     * @return array{shifts: list<int>, absences: list<int>}
     */
    public function restoreDeletedDraftItems(
        WorkforceSchedulePlanVersion $draft,
        array $shifts,
        array $absences,
        User $actor,
    ): array {
        $this->assertDraft($draft);

        $shiftSpecs = $this->normalizeRestoreSpecs($shifts);
        $absenceSpecs = $this->normalizeRestoreSpecs($absences);
        if ($shiftSpecs === [] && $absenceSpecs === []) {
            throw ValidationException::withMessages(['items' => 'No hay elementos que restaurar.']);
        }

        $restoreShiftIds = array_column($shiftSpecs, 'id');
        $restoreAbsenceIds = array_column($absenceSpecs, 'id');

        $loadedShifts = [];
        foreach ($shiftSpecs as $spec) {
            $shift = WorkforceScheduleShift::withTrashed()
                ->with('slots')
                ->where('plan_version_id', $draft->id)
                ->whereKey($spec['id'])
                ->first();
            if (! $shift || ! $shift->trashed()) {
                throw ValidationException::withMessages([
                    'undo' => 'No se puede deshacer: el turno #'.$spec['id'].' no está disponible para restaurar.',
                ]);
            }
            if ($shift->slots->isEmpty()) {
                throw ValidationException::withMessages([
                    'undo' => 'No se puede deshacer: el turno #'.$spec['id'].' perdió sus franjas y no se restaurará.',
                ]);
            }
            $fp = $this->shiftContentFingerprint($shift);
            if ($fp !== $spec['fingerprint']) {
                throw ValidationException::withMessages([
                    'undo' => 'No se puede deshacer: el turno #'.$spec['id'].' cambió después de eliminarlo.',
                ]);
            }
            $loadedShifts[] = $shift;
        }

        $loadedAbsences = [];
        foreach ($absenceSpecs as $spec) {
            $absence = WorkforceScheduleAbsence::withTrashed()
                ->where('plan_version_id', $draft->id)
                ->whereKey($spec['id'])
                ->first();
            if (! $absence || ! $absence->trashed()) {
                throw ValidationException::withMessages([
                    'undo' => 'No se puede deshacer: la ausencia #'.$spec['id'].' no está disponible para restaurar.',
                ]);
            }
            $fp = $this->absenceContentFingerprint($absence);
            if ($fp !== $spec['fingerprint']) {
                throw ValidationException::withMessages([
                    'undo' => 'No se puede deshacer: la ausencia #'.$spec['id'].' cambió después de eliminarla.',
                ]);
            }
            $loadedAbsences[] = $absence;
        }

        // Conflictos contra el estado actual (sin aplicar cambios parciales).
        foreach ($loadedShifts as $shift) {
            $slots = $this->shiftSlotsPayload($shift);
            $employeeId = $shift->employee_id ? (int) $shift->employee_id : null;
            if ($employeeId) {
                try {
                    $this->conflicts->assertEmployeeAssignable($employeeId, (int) $draft->plan->store_id);
                    $this->assertNoOverlapExcluding($draft, $employeeId, $slots, $restoreShiftIds);
                    // Las ausencias a restaurar siguen soft-deleted: no entran en el conflicto.
                    $this->conflicts->assertNoAbsenceConflict($draft, $employeeId, $slots);
                } catch (ValidationException $e) {
                    $msg = collect($e->errors())->flatten()->filter()->first() ?: 'conflicto';
                    throw ValidationException::withMessages([
                        'undo' => 'No se puede deshacer el turno #'.$shift->id.': '.$msg,
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($draft, $loadedShifts, $loadedAbsences, $actor, $restoreShiftIds, $restoreAbsenceIds) {
            foreach ($loadedAbsences as $absence) {
                $absence->restore();
            }
            foreach ($loadedShifts as $shift) {
                $shift->restore();
            }

            $this->audit($actor, 'schedule.items.batch_restored', $draft, [
                'shift_ids' => $restoreShiftIds,
                'absence_ids' => $restoreAbsenceIds,
            ], [
                'restored_shifts' => $restoreShiftIds,
                'restored_absences' => $restoreAbsenceIds,
            ], $draft->plan->store_id, $draft->plan->company_id);

            return [
                'shifts' => $restoreShiftIds,
                'absences' => $restoreAbsenceIds,
            ];
        });
    }

    /**
     * Vuelve a soft-eliminar elementos restaurados (rehacer), con fingerprint.
     *
     * @param  list<array{id: int|string, fingerprint: string}>  $shifts
     * @param  list<array{id: int|string, fingerprint: string}>  $absences
     * @return array{shifts: list<array{id: int, fingerprint: string}>, absences: list<array{id: int, fingerprint: string}>}
     */
    public function redeleteRestoredDraftItems(
        WorkforceSchedulePlanVersion $draft,
        array $shifts,
        array $absences,
        User $actor,
    ): array {
        $this->assertDraft($draft);

        $shiftSpecs = $this->normalizeRestoreSpecs($shifts);
        $absenceSpecs = $this->normalizeRestoreSpecs($absences);
        if ($shiftSpecs === [] && $absenceSpecs === []) {
            throw ValidationException::withMessages(['items' => 'No hay elementos que volver a eliminar.']);
        }

        $shiftIds = [];
        $absenceIds = [];

        foreach ($shiftSpecs as $spec) {
            $shift = $draft->shifts()->with('slots')->whereKey($spec['id'])->first();
            if (! $shift) {
                throw ValidationException::withMessages([
                    'redo' => 'No se puede rehacer: el turno #'.$spec['id'].' ya no existe o fue modificado.',
                ]);
            }
            if ($this->shiftContentFingerprint($shift) !== $spec['fingerprint']) {
                throw ValidationException::withMessages([
                    'redo' => 'No se puede rehacer: el turno #'.$spec['id'].' fue editado después de restaurarlo.',
                ]);
            }
            $shiftIds[] = (int) $shift->id;
        }

        foreach ($absenceSpecs as $spec) {
            $absence = $draft->absences()->whereKey($spec['id'])->first();
            if (! $absence) {
                throw ValidationException::withMessages([
                    'redo' => 'No se puede rehacer: la ausencia #'.$spec['id'].' ya no existe o fue modificada.',
                ]);
            }
            if ($this->absenceContentFingerprint($absence) !== $spec['fingerprint']) {
                throw ValidationException::withMessages([
                    'redo' => 'No se puede rehacer: la ausencia #'.$spec['id'].' fue editada después de restaurarla.',
                ]);
            }
            $absenceIds[] = (int) $absence->id;
        }

        return $this->deleteDraftItems($draft, $shiftIds, $absenceIds, $actor);
    }

    /**
     * @param  list<array{id?: mixed, fingerprint?: mixed}|int|string>  $specs
     * @return list<array{id: int, fingerprint: string}>
     */
    private function normalizeRestoreSpecs(array $specs): array
    {
        $out = [];
        foreach ($specs as $row) {
            if (is_array($row)) {
                $id = (int) ($row['id'] ?? 0);
                $fp = (string) ($row['fingerprint'] ?? '');
            } else {
                $id = (int) $row;
                $fp = '';
            }
            if ($id <= 0 || $fp === '') {
                throw ValidationException::withMessages([
                    'items' => 'Cada elemento a restaurar necesita id y fingerprint.',
                ]);
            }
            $out[] = ['id' => $id, 'fingerprint' => $fp];
        }

        return $out;
    }

    /**
     * @param  list<array{starts_at: string, ends_at: string}>  $slots
     * @param  list<int>  $ignoreShiftIds
     */
    private function assertNoOverlapExcluding(
        WorkforceSchedulePlanVersion $version,
        int $employeeId,
        array $slots,
        array $ignoreShiftIds,
    ): void {
        $existing = $version->shifts()
            ->with('slots')
            ->where('employee_id', $employeeId)
            ->when($ignoreShiftIds !== [], fn ($q) => $q->whereNotIn('id', $ignoreShiftIds))
            ->get();

        foreach ($slots as $slot) {
            $start = CarbonImmutable::parse($slot['starts_at'], 'Europe/Madrid');
            $end = CarbonImmutable::parse($slot['ends_at'], 'Europe/Madrid');
            foreach ($existing as $shift) {
                foreach ($shift->slots as $other) {
                    $otherStart = CarbonImmutable::parse($other->getRawOriginal('starts_at'), 'Europe/Madrid');
                    $otherEnd = CarbonImmutable::parse($other->getRawOriginal('ends_at'), 'Europe/Madrid');
                    if ($start->lt($otherEnd) && $end->gt($otherStart)) {
                        throw ValidationException::withMessages([
                            'slots' => sprintf(
                                'Conflicto el %s: ya hay un turno %s–%s.',
                                $otherStart->format('d/m/Y'),
                                $otherStart->format('H:i'),
                                $otherEnd->format('H:i'),
                            ),
                        ]);
                    }
                }
            }
        }
    }

    public function shiftContentFingerprint(WorkforceScheduleShift $shift): string
    {
        $shift->loadMissing('slots');
        $slots = collect($this->shiftSlotsPayload($shift))
            ->map(fn ($s) => ($s['starts_at'] ?? '').'>'.($s['ends_at'] ?? ''))
            ->implode(',');

        return hash('sha256', implode('|', [
            (string) $shift->id,
            (string) ($shift->employee_id ?? ''),
            (string) ($shift->schedule_role_id ?? ''),
            (string) ((int) $shift->planned_break_minutes),
            (string) ($shift->notes ?? ''),
            $slots,
        ]));
    }

    public function absenceContentFingerprint(WorkforceScheduleAbsence $absence): string
    {
        return hash('sha256', implode('|', [
            (string) $absence->id,
            (string) $absence->employee_id,
            (string) $absence->absence_type_id,
            (string) ($absence->getRawOriginal('starts_on') ?? $absence->starts_on),
            (string) ($absence->getRawOriginal('ends_on') ?? $absence->ends_on),
            (string) ($absence->coverage_mode ?? ''),
            (string) ($absence->covered_minutes ?? ''),
            (string) ($absence->vacation_day_id ?? ''),
            (string) ($absence->notes ?? ''),
        ]));
    }

    /**
     * @return list<array{starts_at: string, ends_at: string}>
     */
    private function shiftSlotsPayload(WorkforceScheduleShift $shift): array
    {
        return $shift->slots->map(fn ($slot) => [
            'starts_at' => CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
            'ends_at' => CarbonImmutable::parse($slot->getRawOriginal('ends_at'), 'Europe/Madrid')->format('Y-m-d H:i:s'),
            'starts_utc_offset_minutes' => $slot->starts_utc_offset_minutes,
            'ends_utc_offset_minutes' => $slot->ends_utc_offset_minutes,
        ])->values()->all();
    }

    public function employeesForStore(Store $store): \Illuminate\Support\Collection
    {
        return Employee::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))
            ->orderBy('sort_order')
            ->orderBy('full_name')
            ->get();
    }

    public function cloneVersionContents(WorkforceSchedulePlanVersion $from, WorkforceSchedulePlanVersion $to): void
    {
        foreach ($from->shifts()->with('slots')->get() as $shift) {
            $clone = WorkforceScheduleShift::create([
                'plan_version_id' => $to->id,
                'store_id' => $shift->store_id,
                'employee_id' => $shift->employee_id,
                'schedule_role_id' => $shift->schedule_role_id,
                'source_template_id' => $shift->source_template_id,
                'planned_break_minutes' => $shift->planned_break_minutes,
                'notes' => $shift->notes,
            ]);
            foreach ($shift->slots as $i => $slot) {
                WorkforceScheduleShiftSlot::create([
                    'schedule_shift_id' => $clone->id,
                    'starts_at' => $slot->starts_at,
                    'ends_at' => $slot->ends_at,
                    'starts_utc_offset_minutes' => $slot->starts_utc_offset_minutes,
                    'ends_utc_offset_minutes' => $slot->ends_utc_offset_minutes,
                    'sort_order' => $i,
                ]);
            }
        }

        // Continuidad de versión (publicar / recrear borrador): clonar TODAS las ausencias.
        // El filtro copy_allowed aplica solo a "copiar semana" (ScheduleCopyService).
        $from->loadMissing('absences');
        foreach ($from->absences as $absence) {
            WorkforceScheduleAbsence::create([
                'plan_version_id' => $to->id,
                'employee_id' => $absence->employee_id,
                'absence_type_id' => $absence->absence_type_id,
                'starts_on' => $absence->starts_on,
                'ends_on' => $absence->ends_on,
                'starts_at' => $absence->starts_at,
                'ends_at' => $absence->ends_at,
                'coverage_mode' => $absence->coverage_mode,
                'covered_minutes' => $absence->covered_minutes,
                'approval_status' => $absence->approval_status,
                'vacation_day_id' => $absence->vacation_day_id,
                'notes' => $absence->notes,
            ]);
        }
    }

    /**
     * Las ausencias del borrador se pueden quitar de la planificación.
     * Una ausencia ligada a vacaciones de RR. HH. no se borra desde el calendario:
     * ese vínculo pertenece al proceso oficial y no debe desaparecer en un borrado masivo.
     */
    private function assertAbsenceDeletableFromDraft(WorkforceScheduleAbsence $absence): void
    {
        if ($absence->vacation_day_id) {
            $day = $absence->starts_on?->format('d/m/Y') ?: 'la fecha indicada';
            throw ValidationException::withMessages([
                'absences' => 'La ausencia del '.$day.' está vinculada a vacaciones de RR. HH. No se ha eliminado ningún turno ni ninguna ausencia.',
            ]);
        }
    }

    private function assertDraft(WorkforceSchedulePlanVersion $version): void
    {
        if (! $version->isDraft()) {
            throw ValidationException::withMessages([
                'version' => 'Solo se pueden editar versiones en borrador.',
            ]);
        }
        $version->loadMissing('plan');
    }

    private function audit(
        User $actor,
        string $action,
        object $subject,
        ?array $before,
        ?array $after,
        ?int $storeId,
        ?int $companyId,
    ): void {
        WorkforceAuditLog::create([
            'company_id' => $companyId,
            'store_id' => $storeId,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->id ?? null,
            'before' => $before,
            'after' => $after,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
