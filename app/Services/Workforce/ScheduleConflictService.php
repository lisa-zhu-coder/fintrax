<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\EmployeeVacationDay;
use App\Models\WorkforceSchedulePlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class ScheduleConflictService
{
    /**
     * @param  list<array{starts_at: string|\DateTimeInterface, ends_at: string|\DateTimeInterface}>  $slots
     */
    public function assertShiftSlotsValid(array $slots): void
    {
        foreach ($slots as $i => $slot) {
            $start = CarbonImmutable::parse($slot['starts_at']);
            $end = CarbonImmutable::parse($slot['ends_at']);
            if ($end->lte($start)) {
                throw ValidationException::withMessages([
                    'slots' => 'La franja #'.($i + 1).' tiene fin anterior o igual al inicio.',
                ]);
            }
        }

        $sorted = collect($slots)->sortBy(fn ($s) => CarbonImmutable::parse($s['starts_at'])->timestamp)->values();
        for ($i = 1; $i < $sorted->count(); $i++) {
            $prevEnd = CarbonImmutable::parse($sorted[$i - 1]['ends_at']);
            $currStart = CarbonImmutable::parse($sorted[$i]['starts_at']);
            if ($currStart->lt($prevEnd)) {
                throw ValidationException::withMessages([
                    'slots' => 'Las franjas del turno se solapan entre sí.',
                ]);
            }
        }
    }

    public function assertEmployeeAssignable(int $employeeId, int $storeId): void
    {
        $ok = Employee::query()
            ->whereKey($employeeId)
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $storeId))
            ->exists();

        if (! $ok) {
            throw ValidationException::withMessages([
                'employee_id' => 'El empleado no está asignado a este establecimiento.',
            ]);
        }
    }

    /**
     * @param  list<array{starts_at: mixed, ends_at: mixed}>  $slots
     */
    public function assertNoOverlapForEmployee(
        WorkforceSchedulePlanVersion $version,
        int $employeeId,
        array $slots,
        ?int $ignoreShiftId = null,
    ): void {
        $existing = $version->shifts()
            ->with('slots')
            ->where('employee_id', $employeeId)
            ->when($ignoreShiftId, fn ($q) => $q->where('id', '!=', $ignoreShiftId))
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
                                'Conflicto el %s: ya hay un turno %s–%s (se solapa con %s–%s). Recarga la página si no lo ves en el calendario.',
                                $otherStart->format('d/m/Y'),
                                $otherStart->format('H:i'),
                                $otherEnd->format('H:i'),
                                $start->format('H:i'),
                                $end->format('H:i'),
                            ),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  list<array{starts_at: mixed, ends_at: mixed}>  $slots
     */
    public function assertNoAbsenceConflict(
        WorkforceSchedulePlanVersion $version,
        int $employeeId,
        array $slots,
    ): void {
        foreach ($slots as $slot) {
            $day = CarbonImmutable::parse($slot['starts_at'])->toDateString();
            $hasAbsence = $version->absences()
                ->where('employee_id', $employeeId)
                ->whereDate('starts_on', '<=', $day)
                ->whereDate('ends_on', '>=', $day)
                ->whereHas('type', fn ($q) => $q->where('is_absence_block', true))
                ->exists();

            if ($hasAbsence) {
                throw ValidationException::withMessages([
                    'slots' => 'Conflicto con una ausencia planificada ese día.',
                ]);
            }
        }

        $this->assertNoVacationDayConflict($employeeId, $slots);
    }

    /**
     * Vacaciones oficiales de RR. HH. El registro no vive en el borrador y no se mueve con la planificación.
     *
     * @param  list<array{starts_at: mixed, ends_at: mixed}>  $slots
     */
    public function assertNoVacationDayConflict(int $employeeId, array $slots): void
    {
        foreach ($slots as $slot) {
            $day = CarbonImmutable::parse($slot['starts_at'])->toDateString();
            $onVacation = EmployeeVacationDay::query()
                ->where('employee_id', $employeeId)
                ->whereDate('date', $day)
                ->exists();

            if ($onVacation) {
                throw ValidationException::withMessages([
                    'slots' => 'Conflicto con vacaciones registradas en RR.HH. ese día.',
                ]);
            }
        }
    }
}
