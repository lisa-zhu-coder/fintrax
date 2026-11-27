<?php

namespace App\Services\Workforce;

use App\Models\Store;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceScheduleShiftSlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScheduleCopyService
{
    public function __construct(
        private readonly SchedulePlanService $plans,
        private readonly ScheduleConflictService $conflicts,
        private readonly StoreOperatingHoursService $operatingHours,
    ) {}

    /**
     * Copia turnos (y ausencias copy_allowed) de una semana origen a destino.
     *
     * @param  list<int>|null  $employeeIds  null = todos + sin asignar
     * @return array{copied_shifts: int, skipped_absences: int, conflicts: list<string>}
     */
    public function copyWeek(
        Store $store,
        CarbonImmutable $sourceWeekStart,
        CarbonImmutable $targetWeekStart,
        User $actor,
        ?array $employeeIds = null,
        bool $replaceDraft = false,
    ): array {
        if ($sourceWeekStart->equalTo($targetWeekStart)) {
            throw ValidationException::withMessages(['target' => 'La semana destino debe ser distinta.']);
        }

        $sourceBundle = $this->plans->getOrCreateDraft($store, $sourceWeekStart, $actor);
        $targetBundle = $this->plans->getOrCreateDraft($store, $targetWeekStart, $actor);
        $source = $sourceBundle['draft']->load(['shifts.slots', 'absences.type']);
        $target = $targetBundle['draft'];

        $deltaDays = (int) $sourceWeekStart->startOfWeek(CarbonImmutable::MONDAY)
            ->diffInDays($targetWeekStart->startOfWeek(CarbonImmutable::MONDAY), false);

        return DB::transaction(function () use ($source, $target, $deltaDays, $employeeIds, $replaceDraft, $actor, $store) {
            if ($replaceDraft) {
                $query = $target->shifts();
                if ($employeeIds !== null) {
                    $query->where(function ($q) use ($employeeIds) {
                        $q->whereIn('employee_id', $employeeIds)->orWhereNull('employee_id');
                    });
                }
                foreach ($query->get() as $shift) {
                    $shift->slots()->delete();
                    $shift->delete();
                }
            }

            $copied = 0;
            $skippedAbsences = 0;
            $conflicts = [];

            foreach ($source->shifts as $shift) {
                if ($employeeIds !== null && $shift->employee_id !== null && ! in_array((int) $shift->employee_id, $employeeIds, true)) {
                    continue;
                }

                try {
                    $slots = $this->remapShiftSlotsForDateDelta(
                        $shift,
                        $deltaDays,
                        (int) $store->company_id,
                        (int) $store->id,
                    );
                    if ($shift->employee_id) {
                        $this->conflicts->assertNoOverlapForEmployee($target, (int) $shift->employee_id, $slots);
                        $this->conflicts->assertNoAbsenceConflict($target, (int) $shift->employee_id, $slots);
                    }
                } catch (ValidationException $e) {
                    $detail = collect($e->errors())->flatten()->filter()->first() ?: $e->getMessage();
                    $conflicts[] = $this->shiftConflictLabel($shift, (int) ($shift->employee_id ?: 0), $e).' · '.$detail;
                    continue;
                }

                $clone = WorkforceScheduleShift::create([
                    'plan_version_id' => $target->id,
                    'store_id' => $shift->store_id,
                    'employee_id' => $shift->employee_id,
                    'schedule_role_id' => $shift->schedule_role_id,
                    'source_template_id' => $shift->source_template_id,
                    'planned_break_minutes' => $shift->planned_break_minutes,
                    'notes' => $shift->notes,
                ]);
                foreach ($slots as $i => $slot) {
                    WorkforceScheduleShiftSlot::create([
                        'schedule_shift_id' => $clone->id,
                        'starts_at' => $slot['starts_at'],
                        'ends_at' => $slot['ends_at'],
                        'starts_utc_offset_minutes' => $slot['starts_utc_offset_minutes'] ?? null,
                        'ends_utc_offset_minutes' => $slot['ends_utc_offset_minutes'] ?? null,
                        'sort_order' => $i,
                    ]);
                }
                $copied++;
            }

            foreach ($source->absences as $absence) {
                if (! $absence->type?->copy_allowed) {
                    $skippedAbsences++;
                    continue;
                }
                if ($employeeIds !== null && ! in_array((int) $absence->employee_id, $employeeIds, true)) {
                    continue;
                }
                WorkforceScheduleAbsence::create([
                    'plan_version_id' => $target->id,
                    'employee_id' => $absence->employee_id,
                    'absence_type_id' => $absence->absence_type_id,
                    'starts_on' => $absence->starts_on->copy()->addDays($deltaDays),
                    'ends_on' => $absence->ends_on->copy()->addDays($deltaDays),
                    'starts_at' => $absence->starts_at,
                    'ends_at' => $absence->ends_at,
                    'coverage_mode' => $absence->coverage_mode,
                    'covered_minutes' => $absence->covered_minutes,
                    'approval_status' => $absence->approval_status,
                    'notes' => $absence->notes,
                ]);
            }

            WorkforceAuditLog::create([
                'company_id' => $store->company_id,
                'store_id' => $store->id,
                'actor_user_id' => $actor->id,
                'action' => 'schedule.week_copied',
                'subject_type' => $target::class,
                'subject_id' => $target->id,
                'before' => null,
                'after' => compact('copied', 'skippedAbsences', 'conflicts'),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return [
                'copied_shifts' => $copied,
                'skipped_absences' => $skippedAbsences,
                'conflicts' => $conflicts,
            ];
        });
    }

    /**
     * Copia o intercambia la planificación semanal (solo turnos) entre dos empleados del mismo borrador.
     * Las ausencias nunca se transfieren.
     *
     * @return array{
     *   ok: bool,
     *   mode: string,
     *   dry_run: bool,
     *   source_shifts: int,
     *   target_shifts: int,
     *   source_absences: int,
     *   target_absences: int,
     *   conflicts: list<string>,
     *   warnings: list<string>,
     *   created_shift_ids: list<int>,
     *   removed_shift_ids: list<int>,
     *   reassignments: list<array{shift_id:int, from_employee_id:int, to_employee_id:int}>,
     *   undo: array<string, mixed>
     * }
     */
    public function transferEmployeeWeek(
        WorkforceSchedulePlanVersion $draft,
        int $fromEmployeeId,
        int $toEmployeeId,
        string $mode,
        User $actor,
        bool $dryRun = false,
    ): array {
        if (! $draft->isDraft()) {
            throw ValidationException::withMessages(['version' => 'Solo se puede transferir en un borrador.']);
        }
        if (! in_array($mode, ['copy', 'swap'], true)) {
            throw ValidationException::withMessages(['mode' => 'Modo no válido.']);
        }
        if ($fromEmployeeId === $toEmployeeId) {
            throw ValidationException::withMessages(['employee' => 'Origen y destino deben ser distintos.']);
        }

        $draft->loadMissing(['plan', 'shifts.slots', 'absences.type']);
        $storeId = (int) $draft->plan->store_id;

        $this->conflicts->assertEmployeeAssignable($fromEmployeeId, $storeId);
        $this->conflicts->assertEmployeeAssignable($toEmployeeId, $storeId);

        $fromShifts = $draft->shifts->where('employee_id', $fromEmployeeId)->values();
        $toShifts = $draft->shifts->where('employee_id', $toEmployeeId)->values();
        $fromAbsences = $draft->absences->where('employee_id', $fromEmployeeId)->values();
        $toAbsences = $draft->absences->where('employee_id', $toEmployeeId)->values();

        $conflictsCopy = [];
        $conflictsSwap = [];
        $warnings = [];

        if ($fromAbsences->isNotEmpty()) {
            $warnings[] = 'Las ausencias de origen ('.$fromAbsences->count().') no se transfieren.';
        }
        if ($toAbsences->isNotEmpty()) {
            $warnings[] = 'Las ausencias de destino ('.$toAbsences->count().') se mantienen intactas.';
        }

        if ($fromShifts->isEmpty()) {
            $conflictsCopy[] = 'El empleado de origen no tiene turnos que copiar.';
        }

        // Turnos de origen vs ausencias del destino (afecta copiar e intercambiar).
        foreach ($fromShifts as $shift) {
            $slots = $this->shiftSlotsPayload($shift);
            try {
                $this->conflicts->assertNoAbsenceConflict($draft, $toEmployeeId, $slots);
            } catch (ValidationException $e) {
                $label = $this->shiftConflictLabel($shift, $toEmployeeId, $e);
                $conflictsCopy[] = $label;
                $conflictsSwap[] = $label;
            }
        }

        // Turnos de destino vs ausencias del origen (solo intercambiar).
        foreach ($toShifts as $shift) {
            $slots = $this->shiftSlotsPayload($shift);
            try {
                $this->conflicts->assertNoAbsenceConflict($draft, $fromEmployeeId, $slots);
            } catch (ValidationException $e) {
                $conflictsSwap[] = $this->shiftConflictLabel($shift, $fromEmployeeId, $e);
            }
        }

        $replaceCount = $toShifts->count();
        if ($replaceCount > 0) {
            $warnings[] = 'Al copiar se sustituirán '.$replaceCount.' turno(s) existentes del empleado destino. Se reemplaza su planificación actual; las ausencias se conservan.';
        }

        $conflicts = $mode === 'swap' ? $conflictsSwap : $conflictsCopy;

        $resultBase = [
            'ok' => $conflicts === [],
            'mode' => $mode,
            'dry_run' => $dryRun,
            'source_shifts' => $fromShifts->count(),
            'target_shifts' => $toShifts->count(),
            'replace_target_shifts' => $replaceCount,
            'source_absences' => $fromAbsences->count(),
            'target_absences' => $toAbsences->count(),
            'conflicts' => $conflicts,
            'conflicts_copy' => $conflictsCopy,
            'conflicts_swap' => $conflictsSwap,
            'warnings' => $warnings,
            'created_shift_ids' => [],
            'removed_shift_ids' => [],
            'reassignments' => [],
            'undo' => [],
        ];

        if ($conflicts !== [] || $dryRun) {
            return $resultBase;
        }

        return DB::transaction(function () use (
            $draft,
            $fromEmployeeId,
            $toEmployeeId,
            $mode,
            $actor,
            $fromShifts,
            $toShifts,
            $resultBase,
            $storeId,
        ) {
            $createdIds = [];
            $createdFingerprints = [];
            $removedIds = [];
            $reassignments = [];

            if ($mode === 'swap') {
                foreach ($fromShifts as $shift) {
                    $shift->employee_id = $toEmployeeId;
                    $shift->save();
                    $reassignments[] = [
                        'shift_id' => (int) $shift->id,
                        'from_employee_id' => $fromEmployeeId,
                        'to_employee_id' => $toEmployeeId,
                        'fingerprint' => $this->shiftFingerprint($shift->fresh('slots')),
                    ];
                }
                foreach ($toShifts as $shift) {
                    $shift->employee_id = $fromEmployeeId;
                    $shift->save();
                    $reassignments[] = [
                        'shift_id' => (int) $shift->id,
                        'from_employee_id' => $toEmployeeId,
                        'to_employee_id' => $fromEmployeeId,
                        'fingerprint' => $this->shiftFingerprint($shift->fresh('slots')),
                    ];
                }
            } else {
                // Soft-delete: conserva IDs/uuid para restaurar sin romper referencias.
                foreach ($toShifts as $shift) {
                    $removedIds[] = (int) $shift->id;
                    $shift->delete();
                }

                foreach ($fromShifts as $shift) {
                    $payload = $this->shiftClonePayload($shift, $toEmployeeId);
                    $created = $this->plans->createShift($draft, $payload, $actor);
                    $createdIds[] = (int) $created->id;
                    $createdFingerprints[(int) $created->id] = $this->shiftFingerprint($created);
                }
            }

            WorkforceAuditLog::create([
                'company_id' => $draft->plan->company_id,
                'store_id' => $storeId,
                'actor_user_id' => $actor->id,
                'action' => 'schedule.employee_week_'.$mode,
                'subject_type' => $draft::class,
                'subject_id' => $draft->id,
                'before' => [
                    'from_employee_id' => $fromEmployeeId,
                    'to_employee_id' => $toEmployeeId,
                    'source_shift_ids' => $fromShifts->pluck('id')->all(),
                    'target_shift_ids' => $toShifts->pluck('id')->all(),
                ],
                'after' => [
                    'created_shift_ids' => $createdIds,
                    'removed_shift_ids' => $removedIds,
                    'reassignments' => $reassignments,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return array_merge($resultBase, [
                'created_shift_ids' => $createdIds,
                'removed_shift_ids' => $removedIds,
                'reassignments' => $reassignments,
                'undo' => [
                    'mode' => $mode,
                    'plan_version_id' => (int) $draft->id,
                    'from_employee_id' => $fromEmployeeId,
                    'to_employee_id' => $toEmployeeId,
                    'reassignments' => $reassignments,
                    'created_shift_ids' => $createdIds,
                    'created_fingerprints' => $createdFingerprints,
                    'removed_shift_ids' => $removedIds,
                ],
            ]);
        });
    }

    /**
     * Deshace una transferencia entre empleados usando el payload undo del servidor.
     * Bloquea la operación si detecta referencias rotas o turnos alterados después.
     *
     * @param  array<string, mixed>  $undo
     * @return array{ok: bool, mode: string, message?: string, blockers?: list<string>}
     */
    public function undoEmployeeWeekTransfer(
        WorkforceSchedulePlanVersion $draft,
        array $undo,
        User $actor,
    ): array {
        if (! $draft->isDraft()) {
            throw ValidationException::withMessages([
                'version' => 'Solo se puede deshacer en un borrador. La versión ya no es editable.',
            ]);
        }

        $mode = (string) ($undo['mode'] ?? '');
        if (! in_array($mode, ['copy', 'swap'], true)) {
            throw ValidationException::withMessages(['undo' => 'No hay operación que deshacer.']);
        }

        if (isset($undo['plan_version_id']) && (int) $undo['plan_version_id'] !== (int) $draft->id) {
            throw ValidationException::withMessages([
                'undo' => 'No se puede deshacer: el borrador de planificación ha cambiado desde la transferencia.',
            ]);
        }

        $blockers = $this->assertUndoIntegrity($draft, $undo, $mode);
        if ($blockers !== []) {
            throw ValidationException::withMessages([
                'undo' => 'No se puede deshacer de forma segura: '.implode(' ', $blockers),
            ]);
        }

        return DB::transaction(function () use ($draft, $undo, $mode, $actor) {
            if ($mode === 'swap') {
                foreach ($undo['reassignments'] ?? [] as $row) {
                    $shift = $draft->shifts()->whereKey((int) ($row['shift_id'] ?? 0))->first();
                    if (! $shift) {
                        throw ValidationException::withMessages([
                            'undo' => 'No se puede deshacer: falta el turno #'.((int) ($row['shift_id'] ?? 0)).'.',
                        ]);
                    }
                    $shift->employee_id = (int) ($row['from_employee_id'] ?? $shift->employee_id);
                    $shift->save();
                }
            } else {
                foreach ($undo['created_shift_ids'] ?? [] as $id) {
                    $shift = WorkforceScheduleShift::query()
                        ->where('plan_version_id', $draft->id)
                        ->whereKey((int) $id)
                        ->first();
                    if (! $shift) {
                        throw ValidationException::withMessages([
                            'undo' => 'No se puede deshacer: el turno copiado #'.((int) $id).' ya no existe o fue modificado.',
                        ]);
                    }
                    // Soft-delete de las copias: no reescribe histórico publicado.
                    $shift->delete();
                }
                foreach ($undo['removed_shift_ids'] ?? [] as $id) {
                    $shift = WorkforceScheduleShift::withTrashed()
                        ->where('plan_version_id', $draft->id)
                        ->whereKey((int) $id)
                        ->first();
                    if (! $shift || ! $shift->trashed()) {
                        throw ValidationException::withMessages([
                            'undo' => 'No se puede deshacer: el turno original #'.((int) $id).' no está disponible para restaurar.',
                        ]);
                    }
                    $shift->restore();
                }
            }

            WorkforceAuditLog::create([
                'company_id' => $draft->plan->company_id,
                'store_id' => $draft->plan->store_id,
                'actor_user_id' => $actor->id,
                'action' => 'schedule.employee_week_undo',
                'subject_type' => $draft::class,
                'subject_id' => $draft->id,
                'before' => $undo,
                'after' => ['undone' => true, 'mode' => $mode],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return ['ok' => true, 'mode' => $mode];
        });
    }

    /**
     * @param  array<string, mixed>  $undo
     * @return list<string>
     */
    private function assertUndoIntegrity(
        WorkforceSchedulePlanVersion $draft,
        array $undo,
        string $mode,
    ): array {
        $blockers = [];
        $toEmployeeId = (int) ($undo['to_employee_id'] ?? 0);

        if ($mode === 'swap') {
            foreach ($undo['reassignments'] ?? [] as $row) {
                $shiftId = (int) ($row['shift_id'] ?? 0);
                $expectedEmployee = (int) ($row['to_employee_id'] ?? 0);
                $shift = $draft->shifts()->whereKey($shiftId)->first();
                if (! $shift) {
                    $blockers[] = 'El turno #'.$shiftId.' ya no existe en este borrador.';
                    continue;
                }
                if ((int) $shift->employee_id !== $expectedEmployee) {
                    $blockers[] = 'El turno #'.$shiftId.' cambió de empleado después de la transferencia.';
                }
                $expectedFp = (string) ($row['fingerprint'] ?? '');
                if ($expectedFp !== '' && $this->shiftFingerprint($shift->loadMissing('slots')) !== $expectedFp) {
                    $blockers[] = 'El turno #'.$shiftId.' fue editado después de la transferencia.';
                }
            }

            return $blockers;
        }

        $fingerprints = $undo['created_fingerprints'] ?? [];
        foreach ($undo['created_shift_ids'] ?? [] as $id) {
            $shiftId = (int) $id;
            $shift = WorkforceScheduleShift::query()
                ->where('plan_version_id', $draft->id)
                ->whereKey($shiftId)
                ->first();
            if (! $shift) {
                $blockers[] = 'El turno copiado #'.$shiftId.' ya no existe (eliminado o fuera de este borrador).';
                continue;
            }
            if ($toEmployeeId > 0 && (int) $shift->employee_id !== $toEmployeeId) {
                $blockers[] = 'El turno copiado #'.$shiftId.' ya no pertenece al empleado destino.';
            }
            $expectedFp = (string) ($fingerprints[$shiftId] ?? $fingerprints[(string) $shiftId] ?? '');
            if ($expectedFp !== '' && $this->shiftFingerprint($shift->loadMissing('slots')) !== $expectedFp) {
                $blockers[] = 'El turno copiado #'.$shiftId.' fue editado después de la copia.';
            }
        }

        foreach ($undo['removed_shift_ids'] ?? [] as $id) {
            $shiftId = (int) $id;
            $shift = WorkforceScheduleShift::withTrashed()
                ->where('plan_version_id', $draft->id)
                ->whereKey($shiftId)
                ->first();
            if (! $shift) {
                $blockers[] = 'El turno original #'.$shiftId.' se eliminó de forma irreversible; no se puede restaurar.';
            } elseif (! $shift->trashed()) {
                $blockers[] = 'El turno original #'.$shiftId.' ya no está en estado restaurable.';
            } elseif ($toEmployeeId > 0 && (int) $shift->employee_id !== $toEmployeeId) {
                $blockers[] = 'El turno original #'.$shiftId.' cambió de empleado y no se restaurará.';
            }
        }

        return $blockers;
    }

    private function shiftFingerprint(WorkforceScheduleShift $shift): string
    {
        $slots = collect($this->shiftSlotsPayload($shift))
            ->map(fn ($s) => ($s['starts_at'] ?? '').'>'.($s['ends_at'] ?? ''))
            ->implode(',');

        return hash('sha256', implode('|', [
            (string) $shift->id,
            (string) ($shift->employee_id ?? ''),
            (string) ($shift->schedule_role_id ?? ''),
            (string) ((int) $shift->planned_break_minutes),
            $slots,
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

    /**
     * @return list<array{starts_at:string,ends_at:string,starts_utc_offset_minutes:?int,ends_utc_offset_minutes:?int}>
     */
    private function remapShiftSlotsForDateDelta(
        WorkforceScheduleShift $shift,
        int $deltaDays,
        int $companyId,
        int $storeId,
    ): array {
        $out = [];
        foreach ($shift->slots as $slot) {
            $start = $this->operatingHours->shiftWallClock((string) $slot->getRawOriginal('starts_at'), $deltaDays);
            $end = $this->operatingHours->shiftWallClock((string) $slot->getRawOriginal('ends_at'), $deltaDays);
            $endDayOffset = $start['date'] === $end['date'] ? 0 : 1;
            $preferredStart = $slot->starts_utc_offset_minutes !== null
                ? $this->operatingHours->minutesToOffset((int) $slot->starts_utc_offset_minutes)
                : null;
            $preferredEnd = $slot->ends_utc_offset_minutes !== null
                ? $this->operatingHours->minutesToOffset((int) $slot->ends_utc_offset_minutes)
                : null;

            $out[] = $this->operatingHours->reconcileCopiedSlot(
                $start['date'],
                $start['time'],
                $end['time'],
                $companyId,
                $storeId,
                $endDayOffset,
                $preferredStart,
                $preferredEnd,
            );
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $slots
     * @return list<array{starts_at:string,ends_at:string,starts_utc_offset_minutes:?int,ends_utc_offset_minutes:?int}>
     */
    private function remapPasteSlots(array $slots, int $companyId, int $storeId): array
    {
        if ($slots === []) {
            throw ValidationException::withMessages(['slots' => 'Indica al menos una franja horaria.']);
        }

        $out = [];
        foreach ($slots as $slot) {
            $startRaw = str_replace('T', ' ', (string) ($slot['starts_at'] ?? ''));
            $endRaw = str_replace('T', ' ', (string) ($slot['ends_at'] ?? ''));
            if ($startRaw === '' || $endRaw === '') {
                throw ValidationException::withMessages(['slots' => 'Franja incompleta al pegar.']);
            }
            $start = $this->operatingHours->shiftWallClock($startRaw);
            $end = $this->operatingHours->shiftWallClock($endRaw);
            $endDayOffset = $start['date'] === $end['date'] ? 0 : 1;

            $preferredStart = null;
            $preferredEnd = null;
            if (isset($slot['start_offset']) && is_string($slot['start_offset'])) {
                $preferredStart = $slot['start_offset'];
            } elseif (isset($slot['starts_utc_offset_minutes']) && $slot['starts_utc_offset_minutes'] !== null) {
                $preferredStart = $this->operatingHours->minutesToOffset((int) $slot['starts_utc_offset_minutes']);
            }
            if (isset($slot['end_offset']) && is_string($slot['end_offset'])) {
                $preferredEnd = $slot['end_offset'];
            } elseif (isset($slot['ends_utc_offset_minutes']) && $slot['ends_utc_offset_minutes'] !== null) {
                $preferredEnd = $this->operatingHours->minutesToOffset((int) $slot['ends_utc_offset_minutes']);
            }

            $out[] = $this->operatingHours->reconcileCopiedSlot(
                $start['date'],
                $start['time'],
                $end['time'],
                $companyId,
                $storeId,
                $endDayOffset,
                $preferredStart,
                $preferredEnd,
                (bool) ($slot['dst_choice_confirmed'] ?? false),
            );
        }

        return $out;
    }

    /**
     * @return array{employee_id: int, schedule_role_id: ?int, planned_break_minutes: int, notes: ?string, source_template_id: ?int, slots: list<array{starts_at: string, ends_at: string}>}
     */
    private function shiftClonePayload(WorkforceScheduleShift $shift, int $employeeId): array
    {
        return [
            'employee_id' => $employeeId,
            'schedule_role_id' => $shift->schedule_role_id,
            'planned_break_minutes' => (int) $shift->planned_break_minutes,
            'notes' => $shift->notes,
            'source_template_id' => $shift->source_template_id,
            'slots' => $this->shiftSlotsPayload($shift),
        ];
    }

    private function shiftConflictLabel(WorkforceScheduleShift $shift, int $targetEmployeeId, ValidationException $e): string
    {
        $detail = collect($e->errors())->flatten()->filter()->first() ?: 'conflicto';
        $day = $shift->slots->first()
            ? CarbonImmutable::parse($shift->slots->first()->getRawOriginal('starts_at'), 'Europe/Madrid')->format('d/m/Y')
            : '—';

        return 'Empleado #'.$targetEmployeeId.' · '.$day.': '.$detail;
    }

    /**
     * Pega un bloque de turnos (payload del editor) en el borrador.
     *
     * @param  list<array{employee_id?: ?int, schedule_role_id?: ?int, planned_break_minutes?: int, notes?: ?string, slots: list<array{starts_at: string, ends_at: string}>}>  $items
     */
    public function pasteBlock(WorkforceSchedulePlanVersion $draft, array $items, User $actor): array
    {
        if (! $draft->isDraft()) {
            throw ValidationException::withMessages(['version' => 'Solo se pega en borrador.']);
        }

        $created = [];
        $errors = [];
        $seen = [];
        foreach ($items as $item) {
            $dedupeKey = $this->pasteItemDedupeKey($item);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            try {
                if (! empty($item['absence_type_id'])) {
                    if (empty($item['employee_id'])) {
                        throw ValidationException::withMessages([
                            'employee_id' => 'La ausencia necesita una empleada.',
                        ]);
                    }
                    $created[] = $this->plans->createAbsence($draft, $item, $actor);
                    continue;
                }
                $item['slots'] = $this->remapPasteSlots(
                    (array) ($item['slots'] ?? []),
                    (int) $draft->plan->company_id,
                    (int) $draft->plan->store_id,
                );
                $created[] = $this->plans->createShift($draft, $item, $actor);
            } catch (ValidationException $e) {
                $detail = collect($e->errors())->flatten()->filter()->first()
                    ?: 'No se pudo pegar en esta celda.';
                $errors[] = $this->pasteItemLabel($item).': '.$detail;
            }
        }

        return [
            'created' => count($created),
            'errors' => $errors,
            'shifts' => $created,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function pasteItemDedupeKey(array $item): string
    {
        if (! empty($item['absence_type_id'])) {
            return implode('|', [
                'absence',
                (string) ($item['employee_id'] ?? ''),
                (string) ($item['absence_type_id'] ?? ''),
                (string) ($item['starts_on'] ?? ''),
                (string) ($item['ends_on'] ?? $item['starts_on'] ?? ''),
                (string) ($item['coverage_mode'] ?? 'day'),
                (string) ($item['covered_minutes'] ?? ''),
            ]);
        }

        $slots = collect($item['slots'] ?? [])
            ->map(fn ($s) => ($s['starts_at'] ?? '').'>'.($s['ends_at'] ?? ''))
            ->implode(',');

        return implode('|', [
            'shift',
            (string) ($item['employee_id'] ?? ''),
            (string) ($item['schedule_role_id'] ?? ''),
            (string) ($item['planned_break_minutes'] ?? 0),
            $slots,
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function pasteItemLabel(array $item): string
    {
        if (! empty($item['absence_type_id'])) {
            $day = (string) ($item['starts_on'] ?? '');

            return 'Ausencia '.($day !== '' ? $day : 'sin fecha');
        }

        $first = $item['slots'][0]['starts_at'] ?? null;
        if ($first) {
            try {
                return 'Turno '.CarbonImmutable::parse($first)->format('d/m/Y H:i');
            } catch (\Throwable) {
                // fallthrough
            }
        }

        return 'Turno';
    }
}
