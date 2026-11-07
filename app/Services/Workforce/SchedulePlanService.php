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
            if (! $draft) {
                $lastVersion = (int) $plan->versions()->max('version');
                $draft = WorkforceSchedulePlanVersion::create([
                    'plan_id' => $plan->id,
                    'status' => 'draft',
                    'version' => $lastVersion + 1,
                    'created_by' => $actor->id,
                ]);

                // Si hay publicada, clonar a borrador.
                $published = $plan->versions()->where('status', 'published')->orderByDesc('version')->first();
                if ($published) {
                    $this->cloneVersionContents($published, $draft);
                }
            }

            return ['plan' => $plan->fresh(), 'draft' => $draft->fresh()];
        });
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
                        'sort_order' => $i,
                    ]);
                }
            }

            $this->audit($actor, 'schedule.shift.updated', $shift, $before, $shift->fresh('slots')->toArray(), $draft->plan->store_id, $draft->plan->company_id);

            return $shift->fresh(['slots', 'role', 'employee']);
        });
    }

    public function deleteShift(WorkforceScheduleShift $shift, User $actor): void
    {
        $draft = $shift->planVersion;
        $this->assertDraft($draft);
        DB::transaction(function () use ($shift, $actor, $draft) {
            $before = $shift->load('slots')->toArray();
            $shift->slots()->delete();
            $shift->delete();
            $this->audit($actor, 'schedule.shift.deleted', $shift, $before, null, $draft->plan->store_id, $draft->plan->company_id);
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

    public function deleteAbsence(WorkforceScheduleAbsence $absence, User $actor): void
    {
        $draft = $absence->planVersion;
        $this->assertDraft($draft);
        DB::transaction(function () use ($absence, $actor, $draft) {
            $before = $absence->toArray();
            $absence->delete();
            $this->audit($actor, 'schedule.absence.deleted', $absence, $before, null, $draft->plan->store_id, $draft->plan->company_id);
        });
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
                    'sort_order' => $i,
                ]);
            }
        }

        foreach ($from->absences as $absence) {
            if ($absence->type && ! $absence->type->copy_allowed) {
                continue;
            }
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
