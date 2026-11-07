<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Construye filas de UI: Planificado / Fichado / Efectivo / Validado.
 */
final class WorkdayValidationAssembler
{
    public function __construct(
        private readonly WorkdayShiftMatchingService $matching,
        private readonly EffectiveWorkdayService $effective,
        private readonly WorkdaySummaryService $summaries,
    ) {}

    /**
     * @return array{
     *   week_start: string,
     *   week_end: string,
     *   plan_version: ?array,
     *   days: list<array{date: string, label: string, pending_count: int}>,
     *   rows: list<array>,
     *   pending_total: int
     * }
     */
    public function assembleWeek(int $companyId, int $storeId, CarbonImmutable $weekStart, ?int $employeeFilter = null, ?string $statusFilter = null): array
    {
        $weekStart = $weekStart->startOfWeek(CarbonImmutable::MONDAY);
        $weekEnd = $weekStart->endOfWeek(CarbonImmutable::SUNDAY);
        $version = $this->matching->resolvePlanVersionForDate($companyId, $storeId, $weekStart);
        if ($version) {
            $version->load(['shifts.slots', 'absences.type', 'plan']);
        }

        $workdays = WorkforceWorkday::query()
            ->with(['punchEvents', 'corrections', 'employee:id,full_name'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereDate('opened_at', '>=', $weekStart->toDateString())
            ->whereDate('opened_at', '<=', $weekEnd->toDateString())
            ->when($employeeFilter, fn ($q) => $q->where('employee_id', $employeeFilter))
            ->orderBy('opened_at')
            ->get();

        $validations = WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->whereBetween('work_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
            ->when($employeeFilter, fn ($q) => $q->where('employee_id', $employeeFilter))
            ->get()
            ->keyBy(fn (WorkforceWorkdayValidation $v) => $v->employee_id.'|'.$v->work_date->toDateString());

        $employeeIds = collect()
            ->merge($workdays->pluck('employee_id'))
            ->merge($validations->pluck('employee_id'));

        if ($version) {
            foreach ($version->shifts as $shift) {
                if ($shift->employee_id && (int) $shift->store_id === $storeId) {
                    $employeeIds->push($shift->employee_id);
                }
            }
            foreach ($version->absences as $absence) {
                $employeeIds->push($absence->employee_id);
            }
        }

        $employeeIds = $employeeIds->unique()->filter()->values();
        if ($employeeFilter) {
            $employeeIds = $employeeIds->filter(fn ($id) => (int) $id === $employeeFilter)->values();
        }

        $employees = Employee::query()
            ->whereIn('id', $employeeIds->all() ?: [0])
            ->orderBy('full_name')
            ->get(['id', 'full_name'])
            ->keyBy('id');

        $days = [];
        for ($d = $weekStart; $d->lte($weekEnd); $d = $d->addDay()) {
            $days[] = [
                'date' => $d->toDateString(),
                'label' => $d->locale('es')->isoFormat('ddd DD/MM'),
            ];
        }

        $rows = [];
        $pendingTotal = 0;

        foreach ($days as $dayMeta) {
            $date = $dayMeta['date'];
            $dayAnchor = CarbonImmutable::parse($date, 'Europe/Madrid');

            $dayWorkdays = $workdays->filter(
                fn (WorkforceWorkday $w) => CarbonImmutable::parse($w->opened_at)->toDateString() === $date
            );

            $dayEmployeeIds = collect($dayWorkdays->pluck('employee_id'));
            if ($version) {
                foreach ($version->shifts as $shift) {
                    if ((int) $shift->store_id !== $storeId || ! $shift->employee_id) {
                        continue;
                    }
                    foreach ($shift->slots as $slot) {
                        $start = CarbonImmutable::parse($slot->starts_at);
                        $end = CarbonImmutable::parse($slot->ends_at);
                        if ($end->greaterThan($dayAnchor->startOfDay()) && $start->lessThan($dayAnchor->endOfDay()->addDay())) {
                            $dayEmployeeIds->push($shift->employee_id);
                        }
                    }
                }
                foreach ($version->absences as $absence) {
                    $from = CarbonImmutable::parse($absence->starts_on)->toDateString();
                    $to = CarbonImmutable::parse($absence->ends_on)->toDateString();
                    if ($date >= $from && $date <= $to) {
                        $dayEmployeeIds->push($absence->employee_id);
                    }
                }
            }
            foreach ($validations as $key => $validation) {
                if (str_ends_with($key, '|'.$date)) {
                    $dayEmployeeIds->push($validation->employee_id);
                }
            }

            $dayEmployeeIds = $dayEmployeeIds->unique()->filter()->values();
            if ($employeeFilter) {
                $dayEmployeeIds = $dayEmployeeIds->filter(fn ($id) => (int) $id === $employeeFilter)->values();
            }

            $dayPending = 0;
            foreach ($dayEmployeeIds as $employeeId) {
                $employee = $employees->get($employeeId);
                if (! $employee) {
                    continue;
                }

                $workday = $dayWorkdays->firstWhere('employee_id', (int) $employeeId);
                $validation = $validations->get($employeeId.'|'.$date);
                $row = $this->buildRow(
                    companyId: $companyId,
                    storeId: $storeId,
                    employee: $employee,
                    date: $date,
                    workday: $workday,
                    validation: $validation,
                    version: $version,
                );

                if ($statusFilter && $row['status'] !== $statusFilter) {
                    continue;
                }

                if (! in_array($row['status'], [ValidationStatus::RECONCILED], true)) {
                    $dayPending++;
                    $pendingTotal++;
                }

                $rows[] = $row;
            }

            $dayMeta['pending_count'] = $dayPending;
            $days[array_search($date, array_column($days, 'date'), true)]['pending_count'] = $dayPending;
        }

        return [
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'plan_version' => $version ? [
                'id' => $version->id,
                'version' => $version->version,
                'status' => $version->status,
                'published_at' => optional($version->published_at)?->toDateTimeString(),
            ] : null,
            'days' => $days,
            'rows' => $rows,
            'pending_total' => $pendingTotal,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildRow(
        int $companyId,
        int $storeId,
        Employee $employee,
        string $date,
        ?WorkforceWorkday $workday,
        ?WorkforceWorkdayValidation $validation,
        ?WorkforceSchedulePlanVersion $version,
    ): array {
        $tz = $workday?->timezone ?: 'Europe/Madrid';
        $dayAnchor = CarbonImmutable::parse($date, $tz);

        $match = $workday
            ? $this->matching->matchWorkday($workday, $version)
            : $this->matching->matchInterval(
                $companyId,
                $storeId,
                (int) $employee->id,
                $dayAnchor->setTime(0, 0),
                $dayAnchor->setTime(23, 59, 59),
                $version,
            );

        $plannedSnapshot = $validation?->planned_snapshot
            ?? $match['planned_snapshot'];

        $punched = null;
        $effective = null;
        $incidents = [];
        $hoursConsolidated = false;

        if ($workday) {
            $resolved = $this->effective->resolve($workday);
            $punched = $this->summaries->summarize($workday);
            $effective = $resolved['effective_summary'];
            $hoursConsolidated = (bool) $resolved['hours_consolidated'];
            $incidents = array_values(array_unique(array_merge(
                $punched['incidents'] ?? [],
                $effective['incidents'] ?? [],
                $resolved['pending_incidents'] ?? [],
            )));
            if ($resolved['pending_corrections']->isNotEmpty()) {
                $incidents[] = 'Corrección pendiente de aprobación';
            }
            if ($match['match_status'] === ValidationMatchStatus::AMBIGUOUS) {
                $incidents[] = 'Asociación turno-jornada ambigua';
            }
        } else {
            $incidents[] = 'Sin fichajes';
            if (($plannedSnapshot['intervals'] ?? []) === [] && ($plannedSnapshot['absences'] ?? []) === []) {
                $incidents[] = 'Sin horario planificado';
            }
        }

        $status = $validation?->status ?? ValidationStatus::PENDING;
        if (! $validation) {
            if ($incidents !== [] && ! ($workday && $hoursConsolidated && $match['match_status'] === ValidationMatchStatus::MATCHED)) {
                $status = $this->deriveLiveStatus($match['match_status'], $incidents, $punched, $plannedSnapshot, $hoursConsolidated);
            } else {
                $status = $this->deriveLiveStatus($match['match_status'], $incidents, $punched, $plannedSnapshot, $hoursConsolidated);
            }
        }

        $matchStatus = $validation?->match_status ?? $match['match_status'];
        if ($validation?->confirmed_schedule_shift_ids) {
            $matchStatus = ValidationMatchStatus::CONFIRMED;
        }

        return [
            'key' => $employee->id.'|'.$date,
            'employee_id' => (int) $employee->id,
            'employee_name' => $employee->full_name,
            'work_date' => $date,
            'workday_id' => $workday?->id,
            'validation_id' => $validation?->id,
            'lock_version' => $validation?->lock_version ?? 1,
            'status' => $status,
            'status_label' => ValidationStatus::label($status),
            'match_status' => $matchStatus,
            'match_status_label' => ValidationMatchStatus::label($matchStatus),
            'match_candidates' => $match['candidates'],
            'confirmed_schedule_shift_ids' => $validation?->confirmed_schedule_shift_ids ?? (
                $matchStatus === ValidationMatchStatus::MATCHED
                    ? [($match['candidates'][0]['schedule_shift_id'] ?? null)]
                    : []
            ),
            'plan_version_id' => $validation?->plan_version_id ?? $match['plan_version_id'],
            'planned' => [
                'intervals' => $plannedSnapshot['intervals'] ?? [],
                'breaks' => $plannedSnapshot['breaks'] ?? [],
                'absences' => $plannedSnapshot['absences'] ?? [],
                'label' => $this->formatIntervalsLabel($plannedSnapshot['intervals'] ?? []),
                'breaks_label' => $this->formatPlannedBreaks($plannedSnapshot['breaks'] ?? []),
            ],
            'punched' => $this->formatPunchLayer($punched),
            'effective' => $this->formatPunchLayer($effective),
            'proposal' => [
                'intervals' => $validation?->proposal_intervals ?? [],
                'breaks' => $validation?->proposal_breaks ?? [],
                'label' => $this->formatProposalLabel($validation?->proposal_intervals ?? []),
                'breaks_label' => $this->formatProposalBreaks($validation?->proposal_breaks ?? []),
            ],
            'duration_label' => $effective['worked_hours_label']
                ?? $punched['worked_hours_label']
                ?? '—',
            'hours_consolidated' => $hoursConsolidated,
            'incidents' => $incidents,
            'notes' => $validation?->notes,
            'reconciled_at' => optional($validation?->reconciled_at)?->toDateTimeString(),
            'can_bulk' => $this->isBulkEligible($status, $matchStatus, $hoursConsolidated, $incidents, $validation, $punched, $plannedSnapshot),
        ];
    }

    private function deriveLiveStatus(
        string $matchStatus,
        array $incidents,
        ?array $punched,
        array $plannedSnapshot,
        bool $hoursConsolidated,
    ): string {
        if ($matchStatus === ValidationMatchStatus::AMBIGUOUS) {
            return ValidationStatus::WITH_INCIDENT;
        }
        if (collect($incidents)->contains(fn ($i) => str_contains(mb_strtolower($i), 'corrección pendiente'))) {
            return ValidationStatus::CORRECTION_PENDING;
        }
        if (! $punched || ($punched['is_provisional'] ?? false) || ($punched['is_incomplete'] ?? false)) {
            return ValidationStatus::WITH_INCIDENT;
        }
        if ($hoursConsolidated && $this->timesAlign($punched, $plannedSnapshot)) {
            return ValidationStatus::NO_DISCREPANCY;
        }
        if ($plannedSnapshot['intervals'] ?? []) {
            return ValidationStatus::WITH_DIFFERENCES;
        }

        return ValidationStatus::PENDING;
    }

    private function timesAlign(?array $punched, array $plannedSnapshot): bool
    {
        if (! $punched || empty($plannedSnapshot['intervals'])) {
            return false;
        }
        $clockIn = $punched['clock_in'] ?? null;
        $clockOut = $punched['clock_out'] ?? null;
        if (! $clockIn || ! $clockOut) {
            return false;
        }
        $first = $plannedSnapshot['intervals'][0];
        $last = $plannedSnapshot['intervals'][array_key_last($plannedSnapshot['intervals'])];
        $pIn = CarbonImmutable::parse($first['starts_at'])->format('H:i');
        $pOut = CarbonImmutable::parse($last['ends_at'])->format('H:i');
        $fIn = CarbonImmutable::parse($clockIn)->format('H:i');
        $fOut = CarbonImmutable::parse($clockOut)->format('H:i');

        return $pIn === $fIn && $pOut === $fOut;
    }

    private function isBulkEligible(
        string $status,
        string $matchStatus,
        bool $hoursConsolidated,
        array $incidents,
        ?WorkforceWorkdayValidation $validation,
        ?array $punched,
        array $plannedSnapshot,
    ): bool {
        if (in_array($status, [ValidationStatus::RECONCILED, ValidationStatus::CORRECTION_PENDING, ValidationStatus::WITH_INCIDENT], true)) {
            return false;
        }
        if ($matchStatus === ValidationMatchStatus::AMBIGUOUS) {
            return false;
        }
        if (! $hoursConsolidated) {
            return false;
        }
        if ($incidents !== []) {
            return false;
        }
        if (! $punched || ($punched['is_incomplete'] ?? true)) {
            return false;
        }
        // Solo sin discrepancias o propuesta que replica el fichado efectivo
        if ($status === ValidationStatus::NO_DISCREPANCY) {
            return true;
        }
        if ($validation && $validation->proposal_intervals) {
            return $this->proposalMatchesPunched($validation->proposal_intervals, $punched);
        }

        return false;
    }

    private function proposalMatchesPunched(array $intervals, array $punched): bool
    {
        if ($intervals === [] || empty($punched['clock_in']) || empty($punched['clock_out'])) {
            return false;
        }
        $first = $intervals[0];
        $last = $intervals[array_key_last($intervals)];
        $pIn = CarbonImmutable::parse($first['start'] ?? $first['starts_at'])->format('H:i');
        $pOut = CarbonImmutable::parse($last['end'] ?? $last['ends_at'])->format('H:i');
        $fIn = CarbonImmutable::parse($punched['clock_in'])->format('H:i');
        $fOut = CarbonImmutable::parse($punched['clock_out'])->format('H:i');

        return $pIn === $fIn && $pOut === $fOut;
    }

    private function formatPunchLayer(?array $summary): array
    {
        if (! $summary) {
            return [
                'clock_in' => null,
                'clock_out' => null,
                'breaks' => [],
                'label' => '—',
                'breaks_label' => '—',
                'worked_hours_label' => '—',
            ];
        }

        $in = $summary['clock_in'] ?? null;
        $out = $summary['clock_out'] ?? null;
        $label = ($in && $out)
            ? CarbonImmutable::parse($in)->format('H:i').'–'.CarbonImmutable::parse($out)->format('H:i')
            : ($in ? CarbonImmutable::parse($in)->format('H:i').'–…' : '—');

        return [
            'clock_in' => $in ? CarbonImmutable::parse($in)->format('Y-m-d H:i:s') : null,
            'clock_out' => $out ? CarbonImmutable::parse($out)->format('Y-m-d H:i:s') : null,
            'breaks' => collect($summary['breaks'] ?? [])->map(fn ($b) => [
                'start' => isset($b['start']) ? CarbonImmutable::parse($b['start'])->format('Y-m-d H:i:s') : null,
                'end' => isset($b['end']) ? CarbonImmutable::parse($b['end'])->format('Y-m-d H:i:s') : null,
            ])->all(),
            'label' => $label,
            'breaks_label' => $summary['breaks_label'] ?? '—',
            'worked_hours_label' => $summary['worked_hours_label'] ?? '—',
        ];
    }

    private function formatIntervalsLabel(array $intervals): string
    {
        if ($intervals === []) {
            return '—';
        }

        return collect($intervals)->map(function ($i) {
            $a = CarbonImmutable::parse($i['starts_at'])->format('H:i');
            $b = CarbonImmutable::parse($i['ends_at'])->format('H:i');

            return $a.'–'.$b;
        })->implode(' · ');
    }

    private function formatPlannedBreaks(array $breaks): string
    {
        if ($breaks === []) {
            return '—';
        }
        $mins = collect($breaks)->sum(fn ($b) => (int) ($b['planned_break_minutes'] ?? 0));

        return $mins > 0 ? $mins.' min' : '—';
    }

    private function formatProposalLabel(array $intervals): string
    {
        if ($intervals === []) {
            return '—';
        }

        return collect($intervals)->map(function ($i) {
            $start = $i['start'] ?? $i['starts_at'] ?? null;
            $end = $i['end'] ?? $i['ends_at'] ?? null;
            if (! $start || ! $end) {
                return null;
            }
            $src = $i['source'] ?? 'manual';

            return CarbonImmutable::parse($start)->format('H:i').'–'.CarbonImmutable::parse($end)->format('H:i').' ('.$src.')';
        })->filter()->implode(' · ') ?: '—';
    }

    private function formatProposalBreaks(array $breaks): string
    {
        if ($breaks === []) {
            return '—';
        }

        return collect($breaks)->map(function ($b) {
            $start = $b['start'] ?? null;
            $end = $b['end'] ?? null;
            if (! $start) {
                return null;
            }
            $src = $b['source'] ?? 'manual';
            $label = CarbonImmutable::parse($start)->format('H:i');
            if ($end) {
                $label .= '–'.CarbonImmutable::parse($end)->format('H:i');
            }

            return $label.' ('.$src.')';
        })->filter()->implode(' · ') ?: '—';
    }
}
