<?php

namespace App\Services\Workforce;

use App\Models\WorkforceSchedulePlan;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceScheduleShift;
use App\Models\WorkforceWorkday;
use App\Workforce\ValidationMatchStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Matching determinista jornada ↔ turnos de una versión publicada/archivada.
 * No usa workday.shift_id (no se rellena al fichar).
 * Nunca elige un turno arbitrario si hay ambigüedad.
 */
final class WorkdayShiftMatchingService
{
    /**
     * Versión histórica aplicable a una tienda y fecha:
     * 1) published del plan de esa semana, si existe
     * 2) si no, la archived más reciente con published_at de ese plan
     * Las franjas se leen de schedule_shifts/slots de esa versión (inmutables tras publicar).
     */
    public function resolvePlanVersionForDate(int $companyId, int $storeId, CarbonImmutable $date): ?WorkforceSchedulePlanVersion
    {
        $weekStart = $date->startOfWeek(CarbonImmutable::MONDAY)->toDateString();

        $plan = WorkforceSchedulePlan::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereDate('period_start', $weekStart)
            ->first();

        if (! $plan) {
            return null;
        }

        $published = $plan->versions()
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();

        if ($published) {
            return $published;
        }

        return $plan->versions()
            ->where('status', 'archived')
            ->whereNotNull('published_at')
            ->orderByDesc('published_at')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * @return array{
     *   match_status: string,
     *   plan_version_id: ?int,
     *   candidates: list<array{
     *     schedule_shift_id: int,
     *     employee_id: ?int,
     *     store_id: int,
     *     planned_break_minutes: int,
     *     slots: list<array{starts_at: string, ends_at: string}>,
     *     overlap_seconds: int
     *   }>,
     *   planned_snapshot: array
     * }
     */
    public function matchWorkday(WorkforceWorkday $workday, ?WorkforceSchedulePlanVersion $version = null): array
    {
        $tz = $workday->timezone ?: 'Europe/Madrid';
        $opened = CarbonImmutable::parse($workday->opened_at, $tz);
        $closed = $workday->closed_at
            ? CarbonImmutable::parse($workday->closed_at, $tz)
            : CarbonImmutable::now($tz);

        $version ??= $this->resolvePlanVersionForDate(
            (int) $workday->company_id,
            (int) $workday->store_id,
            $opened
        );

        return $this->matchInterval(
            companyId: (int) $workday->company_id,
            storeId: (int) $workday->store_id,
            employeeId: (int) $workday->employee_id,
            windowStart: $opened,
            windowEnd: $closed->greaterThan($opened) ? $closed : $opened->addMinute(),
            version: $version,
        );
    }

    /**
     * Matching por empleado/tienda/ventana temporal contra una versión concreta.
     *
     * @return array{
     *   match_status: string,
     *   plan_version_id: ?int,
     *   candidates: list<array>,
     *   planned_snapshot: array
     * }
     */
    public function matchInterval(
        int $companyId,
        int $storeId,
        int $employeeId,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
        ?WorkforceSchedulePlanVersion $version,
    ): array {
        if (! $version) {
            return [
                'match_status' => ValidationMatchStatus::NONE_PLANNED,
                'plan_version_id' => null,
                'candidates' => [],
                'planned_snapshot' => ['intervals' => [], 'breaks' => [], 'absences' => []],
            ];
        }

        $version->loadMissing(['shifts.slots', 'plan']);

        if ((int) $version->plan->company_id !== $companyId) {
            return [
                'match_status' => ValidationMatchStatus::NONE_PLANNED,
                'plan_version_id' => $version->id,
                'candidates' => [],
                'planned_snapshot' => $this->buildPlannedSnapshot($version, $employeeId, $storeId, $windowStart),
            ];
        }

        $employeeShifts = $version->shifts
            ->filter(function (WorkforceScheduleShift $shift) use ($storeId, $employeeId) {
                return (int) $shift->store_id === $storeId
                    && (int) $shift->employee_id === $employeeId
                    && $shift->slots->isNotEmpty();
            })
            ->values();

        if ($employeeShifts->isEmpty()) {
            return [
                'match_status' => ValidationMatchStatus::NONE_PLANNED,
                'plan_version_id' => $version->id,
                'candidates' => [],
                'planned_snapshot' => $this->buildPlannedSnapshot($version, $employeeId, $storeId, $windowStart),
            ];
        }

        $candidates = [];
        foreach ($employeeShifts as $shift) {
            $overlap = $this->overlapSecondsWithShift($shift, $windowStart, $windowEnd);
            if ($overlap <= 0) {
                continue;
            }
            $candidates[] = $this->candidatePayload($shift, $overlap);
        }

        usort($candidates, fn ($a, $b) => $b['overlap_seconds'] <=> $a['overlap_seconds'] ?: $a['schedule_shift_id'] <=> $b['schedule_shift_id']);

        $status = match (true) {
            count($candidates) === 0 => ValidationMatchStatus::UNMATCHED,
            count($candidates) === 1 => ValidationMatchStatus::MATCHED,
            default => ValidationMatchStatus::AMBIGUOUS,
        };

        return [
            'match_status' => $status,
            'plan_version_id' => $version->id,
            'candidates' => $candidates,
            'planned_snapshot' => $this->buildPlannedSnapshot($version, $employeeId, $storeId, $windowStart),
        ];
    }

    /**
     * Confirma la asociación elegida por el responsable.
     * Solo acepta IDs que estuvieran entre los candidatos (o el único matched).
     *
     * @param  list<int>  $confirmedIds
     * @param  list<array>  $candidates
     * @return list<int>
     */
    public function assertConfirmable(array $confirmedIds, array $candidates): array
    {
        $allowed = collect($candidates)->pluck('schedule_shift_id')->map(fn ($id) => (int) $id)->all();
        $confirmed = array_values(array_unique(array_map('intval', $confirmedIds)));

        if ($confirmed === []) {
            throw new \InvalidArgumentException('Debes confirmar al menos un turno planificado.');
        }

        foreach ($confirmed as $id) {
            if (! in_array($id, $allowed, true)) {
                throw new \InvalidArgumentException('El turno confirmado no está entre las coincidencias candidatas.');
            }
        }

        return $confirmed;
    }

    private function overlapSecondsWithShift(
        WorkforceScheduleShift $shift,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
    ): int {
        $total = 0;
        foreach ($shift->slots as $slot) {
            $start = CarbonImmutable::parse($slot->starts_at);
            $end = CarbonImmutable::parse($slot->ends_at);
            if ($end->lessThanOrEqualTo($start)) {
                continue;
            }
            $overlapStart = $start->greaterThan($windowStart) ? $start : $windowStart;
            $overlapEnd = $end->lessThan($windowEnd) ? $end : $windowEnd;
            if ($overlapEnd->greaterThan($overlapStart)) {
                $total += $overlapEnd->getTimestamp() - $overlapStart->getTimestamp();
            }
        }

        return $total;
    }

    /**
     * @return array{
     *   schedule_shift_id: int,
     *   employee_id: ?int,
     *   store_id: int,
     *   planned_break_minutes: int,
     *   slots: list<array{starts_at: string, ends_at: string}>,
     *   overlap_seconds: int
     * }
     */
    private function candidatePayload(WorkforceScheduleShift $shift, int $overlapSeconds): array
    {
        return [
            'schedule_shift_id' => (int) $shift->id,
            'employee_id' => $shift->employee_id !== null ? (int) $shift->employee_id : null,
            'store_id' => (int) $shift->store_id,
            'planned_break_minutes' => (int) $shift->planned_break_minutes,
            'slots' => $shift->slots
                ->sortBy('sort_order')
                ->values()
                ->map(fn ($s) => [
                    'starts_at' => CarbonImmutable::parse($s->starts_at)->format('Y-m-d H:i:s'),
                    'ends_at' => CarbonImmutable::parse($s->ends_at)->format('Y-m-d H:i:s'),
                ])
                ->all(),
            'overlap_seconds' => $overlapSeconds,
        ];
    }

    /**
     * Snapshot de lo planificado ese día para el empleado (franjas + breaks + ausencias).
     * Se congela en la validación para no reinterpretar un republish posterior.
     *
     * @return array{intervals: list<array>, breaks: list<array>, absences: list<array>, plan_version_id: int, plan_version: int|null, plan_status: string}
     */
    public function buildPlannedSnapshot(
        WorkforceSchedulePlanVersion $version,
        int $employeeId,
        int $storeId,
        CarbonImmutable $dayAnchor,
    ): array {
        $version->loadMissing(['shifts.slots', 'absences.type']);
        $day = $dayAnchor->toDateString();
        $dayStart = $dayAnchor->startOfDay();
        $dayEnd = $dayAnchor->endOfDay()->addDay(); // incluye cruce nocturno

        $intervals = [];
        $breaks = [];
        foreach ($version->shifts as $shift) {
            if ((int) $shift->store_id !== $storeId || (int) $shift->employee_id !== $employeeId) {
                continue;
            }
            $slotsForDay = [];
            foreach ($shift->slots as $slot) {
                $start = CarbonImmutable::parse($slot->starts_at);
                $end = CarbonImmutable::parse($slot->ends_at);
                if ($end->lessThanOrEqualTo($dayStart) || $start->greaterThanOrEqualTo($dayEnd)) {
                    continue;
                }
                $slotsForDay[] = [
                    'starts_at' => $start->format('Y-m-d H:i:s'),
                    'ends_at' => $end->format('Y-m-d H:i:s'),
                    'schedule_shift_id' => (int) $shift->id,
                    'source' => 'planned',
                ];
            }
            if ($slotsForDay === []) {
                continue;
            }
            $intervals = array_merge($intervals, $slotsForDay);
            if ((int) $shift->planned_break_minutes > 0) {
                $breaks[] = [
                    'schedule_shift_id' => (int) $shift->id,
                    'planned_break_minutes' => (int) $shift->planned_break_minutes,
                    'source' => 'planned',
                ];
            }
        }

        $absences = [];
        foreach ($version->absences as $absence) {
            if ((int) $absence->employee_id !== $employeeId) {
                continue;
            }
            $from = CarbonImmutable::parse($absence->starts_on)->toDateString();
            $to = CarbonImmutable::parse($absence->ends_on)->toDateString();
            if ($day < $from || $day > $to) {
                continue;
            }
            $absences[] = [
                'absence_id' => (int) $absence->id,
                'type_name' => $absence->type?->name,
                'coverage_mode' => $absence->coverage_mode,
                'starts_on' => $from,
                'ends_on' => $to,
                'source' => 'planned',
            ];
        }

        usort($intervals, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));

        return [
            'plan_version_id' => (int) $version->id,
            'plan_version' => (int) $version->version,
            'plan_status' => (string) $version->status,
            'intervals' => $intervals,
            'breaks' => $breaks,
            'absences' => $absences,
        ];
    }

    /**
     * @param  Collection<int, WorkforceScheduleShift>  $shifts
     */
    public function shiftsForEmployeeDay(Collection $shifts, int $employeeId, int $storeId, string $day): Collection
    {
        $dayStart = CarbonImmutable::parse($day)->startOfDay();
        $dayEnd = $dayStart->endOfDay()->addDay();

        return $shifts->filter(function (WorkforceScheduleShift $shift) use ($employeeId, $storeId, $dayStart, $dayEnd) {
            if ((int) $shift->employee_id !== $employeeId || (int) $shift->store_id !== $storeId) {
                return false;
            }
            foreach ($shift->slots as $slot) {
                $start = CarbonImmutable::parse($slot->starts_at);
                $end = CarbonImmutable::parse($slot->ends_at);
                if ($end->greaterThan($dayStart) && $start->lessThan($dayEnd)) {
                    return true;
                }
            }

            return false;
        })->values();
    }
}
