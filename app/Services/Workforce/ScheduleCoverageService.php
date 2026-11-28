<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resumen de cobertura de jornada planificada (Fase 4.3).
 * No fusiona fichajes reales ni escribe overtime/nóminas.
 * labor_policy_final permanece false hasta 4.4.
 */
final class ScheduleCoverageService
{
    /**
     * @return array{
     *   contractual_hours: float,
     *   planned_work_minutes: int,
     *   justified_absence_minutes: int,
     *   covered_obligation_minutes: int,
     *   uncovered_minutes: int,
     *   planned_delta_minutes: int,
     *   unjustified_minutes: int,
     *   unjustified_absence_count: int,
     *   effective_work_activity_minutes: int,
     *   labor_policy_final: bool,
     *   incidents: list<string>
     * }
     */
    public function summarizeEmployeeWeek(
        Employee $employee,
        WorkforceSchedulePlanVersion $version,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
        ?float $dailyReferenceMinutes = null,
    ): array {
        // Fuente efectiva Workforce: personalización > perfil > employees.hours
        $contractualHours = (float) (app(ContractProfileService::class)->weeklyHoursFor($employee, $weekStart) ?? $employee->hours ?? 0);
        $dailyRef = $dailyReferenceMinutes ?? ($contractualHours > 0 ? (int) round(($contractualHours / 5) * 60) : 8 * 60);

        $shifts = $version->shifts()
            ->with(['slots', 'role'])
            ->where('employee_id', $employee->id)
            ->get();

        $absences = $version->absences()
            ->with('type')
            ->where('employee_id', $employee->id)
            ->whereDate('starts_on', '<=', $weekEnd->toDateString())
            ->whereDate('ends_on', '>=', $weekStart->toDateString())
            ->get();

        $plannedWork = 0;
        foreach ($shifts as $shift) {
            $plannedWork += $shift->plannedMinutes();
        }

        $justified = 0;
        $covered = 0;
        $unjustified = 0;
        $unjustifiedAbsences = [];
        $effectiveActivity = 0;
        $incidents = [];

        foreach ($absences as $absence) {
            $minutes = $this->absenceCoveredMinutes($absence, $dailyRef, $weekStart, $weekEnd);
            $storeId = (int) ($version->plan?->store_id ?? $absence->store_id ?? 0);
            $assignment = app(ContractProfileService::class)->resolveForEmployee($employee, CarbonImmutable::parse($absence->starts_on));
            $flags = $absence->type?->effectiveFlags(
                (int) $employee->company_id,
                $absence->starts_on,
                $storeId > 0 ? $storeId : null,
                $assignment?->contract_profile_id ? (int) $assignment->contract_profile_id : null,
            ) ?? [];
            $group = $flags['counter_group'] ?? null;

            // Compatibilidad legacy: bloque injustificado no cubierto → excluded
            // (también si el default de migración dejó counter_group=neutral).
            if (
                ($group === null || $group === '' || $group === 'neutral')
                && ! empty($flags['is_absence_block'])
                && empty($flags['is_justified'])
                && empty($flags['covers_scheduled_obligation'])
            ) {
                $group = 'excluded';
            } elseif (! empty($flags['covers_scheduled_obligation']) && $group !== 'excluded') {
                // Legacy / sync: covers_scheduled_obligation implica included en el contador.
                $group = 'included';
            } elseif ($group === null || $group === '') {
                $group = 'neutral';
            }

            if ($group === 'excluded' && empty($flags['is_justified'])) {
                $unjustified += $minutes;
                $unjustifiedAbsences[] = $absence;
                $incidents[] = 'Ausencia no justificada: '.$absence->type->name;

                continue;
            }

            if (! empty($flags['counts_as_effective_work'])) {
                $effectiveActivity += $minutes;
            }
            if (! empty($flags['is_justified'])) {
                $justified += $minutes;
            }

            // Contador = cobertura de jornada. Neutral no suma ni genera deuda por sí sola.
            if ($group === 'included') {
                $covered += $minutes;
            }
        }

        if ($unjustifiedAbsences !== []) {
            $plannedWork -= $this->missedShiftMinutes($shifts, $unjustifiedAbsences, $dailyRef, $weekStart, $weekEnd);
        }

        $obligationTarget = (int) round($contractualHours * 60);
        $coveredObligation = $plannedWork + $covered;
        $uncovered = max(0, $obligationTarget - $coveredObligation);

        if ($uncovered > 0 && $unjustified === 0 && $absences->isEmpty()) {
            $incidents[] = 'Horas contractuales potencialmente no cubiertas por planificación.';
        }

        return [
            'contractual_hours' => $contractualHours,
            'planned_work_minutes' => $plannedWork,
            'justified_absence_minutes' => $justified,
            'covered_obligation_minutes' => $coveredObligation,
            'uncovered_minutes' => $uncovered,
            'planned_delta_minutes' => $plannedWork - $obligationTarget,
            'unjustified_minutes' => $unjustified,
            'unjustified_absence_count' => count($unjustifiedAbsences),
            'effective_work_activity_minutes' => $effectiveActivity,
            'labor_policy_final' => false,
            'incidents' => array_values(array_unique($incidents)),
        ];
    }

    /**
     * @param  Collection<int, WorkforceScheduleShift>  $shifts
     * @param  list<WorkforceScheduleAbsence>  $absences
     */
    private function missedShiftMinutes(
        Collection $shifts,
        array $absences,
        int $dailyReferenceMinutes,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
    ): int {
        $remainingByDay = [];
        foreach ($shifts as $shift) {
            // El descanso solo tiene duración. Se descuenta al final del turno.
            $remainingInShift = $shift->plannedMinutes();
            foreach ($shift->slots as $slot) {
                $start = CarbonImmutable::parse($slot->getRawOriginal('starts_at'), 'Europe/Madrid');
                $end = CarbonImmutable::parse($slot->getRawOriginal('ends_at'), 'Europe/Madrid');
                while ($start->lt($end) && $remainingInShift > 0) {
                    $segmentEnd = $start->startOfDay()->addDay()->min($end);
                    $minutes = min($remainingInShift, (int) $start->diffInMinutes($segmentEnd));
                    $day = $start->toDateString();
                    $remainingByDay[$day] = ($remainingByDay[$day] ?? 0) + $minutes;
                    $remainingInShift -= $minutes;
                    $start = $segmentEnd;
                }
            }
        }
        ksort($remainingByDay);

        $missed = 0;
        foreach (collect($absences)->sortBy(fn ($absence) => $absence->coverage_mode !== 'day') as $absence) {
            $start = max($absence->starts_on->toDateString(), $weekStart->toDateString());
            $end = min($absence->ends_on->toDateString(), $weekEnd->toDateString());
            $remainingAbsence = $absence->coverage_mode === 'day'
                ? PHP_INT_MAX
                : $this->absenceCoveredMinutes($absence, $dailyReferenceMinutes, $weekStart, $weekEnd);

            foreach ($remainingByDay as $day => $scheduled) {
                if ($day < $start || $day > $end) {
                    continue;
                }
                $dayLimit = $absence->coverage_mode === 'half' && $absence->covered_minutes === null
                    ? intdiv($dailyReferenceMinutes, 2)
                    : $remainingAbsence;
                $minutes = min($scheduled, $remainingAbsence, $dayLimit);
                $remainingByDay[$day] -= $minutes;
                $remainingAbsence -= $minutes;
                $missed += $minutes;
            }
        }

        return $missed;
    }

    /**
     * Ejemplo IT: no suma a trabajo efectivo planificado; sí cubre obligación.
     *
     * @param  Collection<int, WorkforceScheduleShift>  $workedShifts
     * @param  Collection<int, WorkforceScheduleAbsence>  $itAbsences
     * @return array{effective_planned_minutes: int, covered_by_it_minutes: int, obligation_covered_minutes: int}
     */
    public function medicalLeaveExample(
        Collection $workedShifts,
        Collection $itAbsences,
        int $dailyReferenceMinutes = 480,
    ): array {
        $effective = 0;
        foreach ($workedShifts as $shift) {
            $effective += $shift->plannedMinutes();
        }

        $itMinutes = 0;
        foreach ($itAbsences as $absence) {
            $itMinutes += $this->absenceCoveredMinutes(
                $absence,
                $dailyReferenceMinutes,
                CarbonImmutable::parse($absence->starts_on)->startOfDay(),
                CarbonImmutable::parse($absence->ends_on)->endOfDay(),
            );
        }

        return [
            'effective_planned_minutes' => $effective,
            'covered_by_it_minutes' => $itMinutes,
            'obligation_covered_minutes' => $effective + $itMinutes,
            'adds_to_real_punches' => false,
            'generates_overtime' => false,
        ];
    }

    public function absenceCoveredMinutes(
        WorkforceScheduleAbsence $absence,
        int $dailyReferenceMinutes,
        CarbonImmutable $rangeStart,
        CarbonImmutable $rangeEnd,
    ): int {
        if ($absence->covered_minutes !== null) {
            return max(0, (int) $absence->covered_minutes);
        }

        $start = CarbonImmutable::parse($absence->starts_on)->max($rangeStart->startOfDay());
        $end = CarbonImmutable::parse($absence->ends_on)->min($rangeEnd->startOfDay());
        if ($end->lt($start)) {
            return 0;
        }

        $days = (int) $start->diffInDays($end) + 1;

        return match ($absence->coverage_mode) {
            'half' => $days * (int) floor($dailyReferenceMinutes / 2),
            'custom' => $this->customIntervalMinutes($absence) * max(1, $days),
            default => $days * $dailyReferenceMinutes,
        };
    }

    private function customIntervalMinutes(WorkforceScheduleAbsence $absence): int
    {
        if (! $absence->starts_at || ! $absence->ends_at) {
            return 0;
        }
        $start = CarbonImmutable::parse('2000-01-01 '.$absence->starts_at);
        $end = CarbonImmutable::parse('2000-01-01 '.$absence->ends_at);
        if ($end->lte($start)) {
            $end = $end->addDay();
        }

        return max(0, (int) $start->diffInMinutes($end, true));
    }
}
