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

                $slots = [];
                foreach ($shift->slots as $slot) {
                    $slots[] = [
                        'starts_at' => $slot->starts_at->copy()->addDays($deltaDays),
                        'ends_at' => $slot->ends_at->copy()->addDays($deltaDays),
                    ];
                }

                try {
                    if ($shift->employee_id) {
                        $this->conflicts->assertNoOverlapForEmployee($target, (int) $shift->employee_id, $slots);
                        $this->conflicts->assertNoAbsenceConflict($target, (int) $shift->employee_id, $slots);
                    }
                } catch (ValidationException $e) {
                    $conflicts[] = $e->getMessage();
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
        foreach ($items as $item) {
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
                $created[] = $this->plans->createShift($draft, $item, $actor);
            } catch (ValidationException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return ['created' => count($created), 'errors' => $errors, 'shifts' => $created];
    }
}
