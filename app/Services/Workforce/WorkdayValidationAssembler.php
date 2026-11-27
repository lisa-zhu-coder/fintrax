<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Construye filas de UI: Planificado / Fichado / Efectivo / Validado.
 */
final class WorkdayValidationAssembler
{
    /** @var array<string, bool> companyId|Y-m => isClosed */
    private array $closedPeriodCache = [];

    public function __construct(
        private readonly WorkdayShiftMatchingService $matching,
        private readonly EffectiveWorkdayService $effective,
        private readonly WorkdaySummaryService $summaries,
        private readonly TimeControlRulesService $rules,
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
                        $start = WorkforceDateTime::civil($slot->getRawOriginal('starts_at') ?? $slot->starts_at);
                        if ($start && $start->toDateString() === $date) {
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

                // Días libres / solo ausencia no cuentan como jornada pendiente de validar.
                if (! ($row['is_expected_non_working'] ?? false)
                    && ! in_array($row['status'], [ValidationStatus::RECONCILED], true)) {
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
        $plannedIntervals = $plannedSnapshot['intervals'] ?? [];
        $plannedAbsences = $plannedSnapshot['absences'] ?? [];
        // Día libre / ausencia: sin turno laboral planificado y sin fichajes → no es incidencia.
        $isExpectedNonWorking = ! $workday && $plannedIntervals === [];
        $isAbsenceOnlyDay = $isExpectedNonWorking && $plannedAbsences !== [];
        $isRestDay = $isExpectedNonWorking && $plannedAbsences === [];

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
        } elseif (! $isExpectedNonWorking) {
            // Había jornada planificada y faltan fichajes → sí es incidencia operativa.
            $incidents[] = 'Sin fichajes';
        }

        $manualFlags = $validation?->incident_flags ?? [];
        $isManualConfirmed = in_array('manual_confirmation_without_punches', $manualFlags, true)
            || in_array('confirmed_non_working_day', $manualFlags, true);

        if ($this->plannedIntervalsOverlap($plannedIntervals)) {
            $incidents[] = 'Turnos planificados solapados (no se tratan como un único intervalo)';
        }

        $status = $validation?->status ?? ValidationStatus::PENDING;
        if (! $validation) {
            if ($isExpectedNonWorking) {
                // Libre o ausencia: estado neutro, no «con incidencia».
                $status = ValidationStatus::PENDING;
            } else {
                $status = $this->deriveLiveStatus($match['match_status'], $incidents, $punched, $plannedSnapshot, $hoursConsolidated);
            }
        } elseif ($isExpectedNonWorking
            && in_array((string) $validation->status, [ValidationStatus::WITH_INCIDENT, ValidationStatus::PENDING], true)
            && ! $isManualConfirmed) {
            // Validación antigua marcada por el falso positivo: normalizar en UI.
            $status = ValidationStatus::PENDING;
        }

        $matchStatus = $validation?->match_status ?? $match['match_status'];
        if ($validation?->confirmed_schedule_shift_ids) {
            $matchStatus = ValidationMatchStatus::CONFIRMED;
        }

        $autoProposal = $this->buildAutoProposal(
            companyId: $companyId,
            storeId: $storeId,
            plannedSnapshot: $plannedSnapshot,
            punched: $effective ?? $punched,
            matchStatus: $matchStatus,
            incidents: $incidents,
            timezone: $tz,
            savedIntervals: $validation?->proposal_intervals,
            savedMeta: $validation?->proposal_rule_meta,
            savedConfigId: $validation?->time_control_config_id,
            expectedNonWorking: $isExpectedNonWorking,
        );

        if (! empty($autoProposal['warnings']) && ! $isExpectedNonWorking) {
            foreach ($autoProposal['warnings'] as $warn) {
                if (! in_array($warn, $incidents, true)) {
                    $incidents[] = $warn;
                }
            }
        }
        $proposalIntervals = $autoProposal['intervals'];
        $proposalBreaks = $validation?->proposal_breaks ?? [];

        $canBulk = $this->isBulkEligible($status, $matchStatus, $hoursConsolidated, $incidents, $validation, $punched, $plannedSnapshot);
        $canManual = $this->canManualConfirm(
            $status,
            $matchStatus,
            $workday,
            $hoursConsolidated,
            $plannedSnapshot,
            $validation,
            $isManualConfirmed,
            $isExpectedNonWorking,
        );
        $periodClosed = $this->isPeriodClosed($companyId, $date);
        $bulkBucket = $this->resolveBulkBucket(
            status: $status,
            canBulk: $canBulk,
            canManual: $canManual,
            isExpectedNonWorking: $isExpectedNonWorking,
            periodClosed: $periodClosed,
            matchStatus: $matchStatus,
            hoursConsolidated: $hoursConsolidated,
            incidents: $incidents,
            workday: $workday,
        );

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
            'confirmed_schedule_shift_ids' => $this->resolveConfirmedShiftIdsForRow(
                $validation?->confirmed_schedule_shift_ids,
                $matchStatus,
                $match['candidates'] ?? [],
                $plannedSnapshot,
                $workday === null,
            ),
            'plan_version_id' => $validation?->plan_version_id ?? $match['plan_version_id'],
            'time_control_config_id' => $autoProposal['config_id'],
            'timezone' => $tz,
            'planned' => [
                'intervals' => $this->normalizePlannedIntervals($plannedSnapshot['intervals'] ?? [], $tz),
                'breaks' => $plannedSnapshot['breaks'] ?? [],
                'absences' => $plannedSnapshot['absences'] ?? [],
                'label' => $this->formatIntervalsLabel($plannedSnapshot['intervals'] ?? [], $tz),
                'breaks_label' => $this->formatPlannedBreaks($plannedSnapshot['breaks'] ?? []),
            ],
            // Columna Fichado = secuencia efectiva (correcciones aprobadas) cuando exista.
            'punched' => $this->formatPunchLayer($effective ?? $punched, $tz),
            'effective' => $this->formatPunchLayer($effective, $tz),
            'punched_raw' => $this->formatPunchLayer($punched, $tz),
            'proposal' => [
                'intervals' => $this->normalizeProposalIntervals($proposalIntervals, $tz),
                'breaks' => $proposalBreaks,
                'label' => $this->formatProposalLabel($proposalIntervals, $tz),
                'breaks_label' => $this->formatProposalBreaks($proposalBreaks, $tz),
                'rule_label' => $autoProposal['rule_label'],
                'rule_meta' => $autoProposal['meta'],
                'auto_filled' => $autoProposal['auto_filled'],
                'requires_manual' => $autoProposal['requires_manual'],
            ],
            'duration_label' => $this->safeDurationLabel($effective, $punched),
            'duration_incoherent' => $this->durationLooksIncoherent($effective, $punched),
            'hours_consolidated' => $hoursConsolidated,
            'incidents' => $incidents,
            'notes' => $validation?->notes,
            'reconciled_at' => optional($validation?->reconciled_at)?->toDateTimeString(),
            'is_expected_non_working' => $isExpectedNonWorking,
            'is_rest_day' => $isRestDay,
            'is_absence_only_day' => $isAbsenceOnlyDay,
            'non_working_label' => $isAbsenceOnlyDay
                ? 'Ausencia/descanso programado'
                : ($isRestDay ? 'Día libre' : null),
            'can_bulk' => $canBulk,
            'can_manual_confirm' => $canManual,
            'manual_confirmation_without_punches' => $isManualConfirmed,
            'manual_confirmation_label' => $isManualConfirmed
                ? (in_array('confirmed_non_working_day', $manualFlags, true)
                    ? 'Día no laboral confirmado'
                    : 'Confirmación manual sin fichajes')
                : null,
            'period_closed' => $periodClosed,
            'bulk_bucket' => $bulkBucket,
            'bulk_selectable' => in_array($bulkBucket, ['ready', 'needs_manual'], true),
        ];
    }

    /**
     * @param  list<string>  $incidents
     */
    public function resolveBulkBucket(
        string $status,
        bool $canBulk,
        bool $canManual,
        bool $isExpectedNonWorking,
        bool $periodClosed,
        string $matchStatus,
        bool $hoursConsolidated,
        array $incidents,
        ?WorkforceWorkday $workday,
    ): string {
        if ($periodClosed) {
            return 'closed';
        }
        if ($status === ValidationStatus::RECONCILED) {
            return 'done';
        }
        if ($isExpectedNonWorking) {
            return 'skip';
        }
        if ($canBulk) {
            return 'ready';
        }
        if ($canManual) {
            return 'needs_manual';
        }

        return 'blocked';
    }

    public function isPeriodClosed(int $companyId, string $workDate): bool
    {
        $periodKey = CarbonImmutable::parse($workDate, 'Europe/Madrid')->format('Y-m');
        $cacheKey = $companyId.'|'.$periodKey;
        if (array_key_exists($cacheKey, $this->closedPeriodCache)) {
            return $this->closedPeriodCache[$cacheKey];
        }

        $period = WorkforceLaborPeriod::query()
            ->where('company_id', $companyId)
            ->where('period_type', 'calendar_month')
            ->where('period_key', $periodKey)
            ->first();

        $closed = $period?->isClosed() ?? false;
        $this->closedPeriodCache[$cacheKey] = $closed;

        return $closed;
    }

    /**
     * Evita enviar a la UI IDs de turno obsoletos (p. ej. tras republicar el plan).
     * Sin fichajes, la referencia estable son los turnos planificados del día.
     *
     * @param  list<int>|null  $saved
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $plannedSnapshot
     * @return list<int>
     */
    private function resolveConfirmedShiftIdsForRow(
        ?array $saved,
        string $matchStatus,
        array $candidates,
        array $plannedSnapshot,
        bool $withoutPunches,
    ): array {
        $plannedIds = collect($plannedSnapshot['intervals'] ?? [])
            ->pluck('schedule_shift_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $candidateIds = collect($candidates)
            ->pluck('schedule_shift_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowed = $withoutPunches
            ? array_values(array_unique(array_merge($plannedIds, $candidateIds)))
            : $candidateIds;

        $savedIds = collect($saved ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values()
            ->all();

        if ($savedIds !== []) {
            $validSaved = array_values(array_intersect($savedIds, $allowed !== [] ? $allowed : $savedIds));
            if ($validSaved !== []) {
                return $validSaved;
            }
            // Guardados obsoletos: no reenviar IDs inválidos.
        }

        if ($matchStatus === ValidationMatchStatus::MATCHED && $candidateIds !== []) {
            return [$candidateIds[0]];
        }

        if ($withoutPunches && count($plannedIds) === 1) {
            return $plannedIds;
        }

        if ($withoutPunches && $plannedIds !== []) {
            return $plannedIds;
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $plannedSnapshot
     */
    private function canManualConfirm(
        string $status,
        string $matchStatus,
        ?WorkforceWorkday $workday,
        bool $hoursConsolidated,
        array $plannedSnapshot,
        ?WorkforceWorkdayValidation $validation,
        bool $alreadyManual,
        bool $expectedNonWorking = false,
    ): bool {
        if ($alreadyManual || $status === ValidationStatus::RECONCILED) {
            return false;
        }
        if ($expectedNonWorking) {
            // Libre / ausencia: no requiere confirmación de jornada.
            return false;
        }
        if ($status === ValidationStatus::CORRECTION_PENDING) {
            return false;
        }
        if ($matchStatus === ValidationMatchStatus::AMBIGUOUS
            && empty($validation?->confirmed_schedule_shift_ids)) {
            return false;
        }
        // Turno planificado sin fichajes, o fichaje incompleto: se puede validar con motivo.
        if (! $workday) {
            return true;
        }

        return ! $hoursConsolidated;
    }

    /**
     * @param  array<string, mixed>  $plannedSnapshot
     * @param  array<string, mixed>|null  $punched
     * @param  list<string>  $incidents
     * @param  list<array>|null  $savedIntervals
     * @param  array<string, mixed>|null  $savedMeta
     * @return array{
     *   intervals: list<array>,
     *   meta: array,
     *   config_id: ?int,
     *   rule_label: ?string,
     *   auto_filled: bool,
     *   requires_manual: bool,
     *   warnings: list<string>
     * }
     */
    private function buildAutoProposal(
        int $companyId,
        int $storeId,
        array $plannedSnapshot,
        ?array $punched,
        string $matchStatus,
        array $incidents,
        string $timezone,
        ?array $savedIntervals,
        ?array $savedMeta,
        ?int $savedConfigId,
        bool $expectedNonWorking = false,
    ): array {
        if ($expectedNonWorking) {
            $absences = $plannedSnapshot['absences'] ?? [];

            return [
                'intervals' => [],
                'meta' => ['reason' => $absences !== [] ? 'scheduled_absence' : 'rest_day'],
                'config_id' => $savedConfigId,
                'rule_label' => $absences !== [] ? 'Ausencia/descanso programado' : 'Día libre',
                'auto_filled' => false,
                'requires_manual' => false,
                'warnings' => [],
            ];
        }

        if (is_array($savedIntervals) && $savedIntervals !== []) {
            return [
                'intervals' => $savedIntervals,
                'meta' => is_array($savedMeta) ? $savedMeta : [],
                'config_id' => $savedConfigId,
                'rule_label' => $this->describeRuleMeta($savedMeta),
                'auto_filled' => false,
                'requires_manual' => false,
                'warnings' => [],
            ];
        }

        $hasPendingCorrection = collect($incidents)->contains(
            fn ($i) => str_contains(mb_strtolower((string) $i), 'corrección pendiente')
        );
        if ($matchStatus === ValidationMatchStatus::AMBIGUOUS || $hasPendingCorrection) {
            return [
                'intervals' => [],
                'meta' => ['reason' => $hasPendingCorrection ? 'pending_correction' : 'ambiguous'],
                'config_id' => null,
                'rule_label' => $hasPendingCorrection ? 'Corrección pendiente' : 'Revisión manual (ambigüedad)',
                'auto_filled' => false,
                'requires_manual' => true,
                'warnings' => [],
            ];
        }

        $plannedIntervals = $plannedSnapshot['intervals'] ?? [];
        $workIntervals = $punched['work_intervals'] ?? [];
        $plannedCount = count($plannedIntervals);
        $workCount = count($workIntervals);
        $hasOpenWork = collect($workIntervals)->contains(
            fn ($i) => ($i['end'] ?? null) === null || ! empty($i['incomplete'])
        );

        // Jornada partida / varios intervalos: no aplicar reglas solo sobre inicio–fin globales.
        if ($workCount > 1 || $plannedCount > 1 || $hasOpenWork) {
            if ($hasOpenWork || ($punched['is_incomplete'] ?? false)) {
                return [
                    'intervals' => [],
                    'meta' => ['reason' => 'split_incomplete'],
                    'config_id' => null,
                    'rule_label' => 'Revisión manual (intervalos incompletos)',
                    'auto_filled' => false,
                    'requires_manual' => true,
                    'warnings' => ['Hay intervalos fichados incompletos: no se propone validación automática.'],
                ];
            }

            if ($workCount >= 1) {
                $proposed = collect($workIntervals)->map(fn ($i) => [
                    'start' => WorkforceDateTime::toIsoUtc($i['start'] ?? null),
                    'end' => WorkforceDateTime::toIsoUtc($i['end'] ?? null),
                    'source' => TimeControlRulesService::SOURCE_PUNCHED,
                    'source_start' => TimeControlRulesService::SOURCE_PUNCHED,
                    'source_end' => TimeControlRulesService::SOURCE_PUNCHED,
                ])->all();

                $needsManual = $plannedCount !== $workCount;

                return [
                    'intervals' => $proposed,
                    'meta' => [
                        'reason' => 'split_punch_mirror',
                        'planned_count' => $plannedCount,
                        'punched_count' => $workCount,
                    ],
                    'config_id' => null,
                    'rule_label' => $needsManual
                        ? 'Jornada partida: revisar (plan y fichaje no alineados 1:1)'
                        : 'Jornada partida: propuesta = fichado por intervalo',
                    'auto_filled' => ! $needsManual,
                    'requires_manual' => $needsManual,
                    'warnings' => $needsManual
                        ? ['Varios intervalos: las reglas automáticas no se aplican al conjunto; revisa cada franja.']
                        : [],
                ];
            }

            return [
                'intervals' => [],
                'meta' => ['reason' => 'split_no_punch'],
                'config_id' => null,
                'rule_label' => 'Revisión manual (varios turnos planificados)',
                'auto_filled' => false,
                'requires_manual' => true,
                'warnings' => ['Varios turnos planificados sin fichaje completo por intervalo.'],
            ];
        }

        $planned = null;
        if ($plannedIntervals !== []) {
            $first = $plannedIntervals[0];
            $last = $plannedIntervals[array_key_last($plannedIntervals)];
            $planned = [
                'starts_at' => $first['starts_at'] ?? null,
                'ends_at' => $last['ends_at'] ?? null,
            ];
        }

        $result = $this->rules->proposeForInterval(
            $companyId,
            $storeId,
            $planned,
            [
                'clock_in' => $punched['clock_in'] ?? null,
                'clock_out' => $punched['clock_out'] ?? null,
            ],
            $timezone,
        );

        return [
            'intervals' => $result['intervals'],
            'meta' => $result['meta'],
            'config_id' => $result['meta']['config_id'] ?? null,
            'rule_label' => $this->describeRuleMeta($result['meta']),
            'auto_filled' => $result['intervals'] !== [] && ! $result['requires_manual'],
            'requires_manual' => $result['requires_manual'],
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function describeRuleMeta(?array $meta): ?string
    {
        if (! $meta) {
            return null;
        }
        $entry = $meta['entry_rule'] ?? null;
        $exit = $meta['exit_rule'] ?? null;
        if (! $entry && ! $exit) {
            return null;
        }
        $map = [
            'early_arrival' => 'Llegada anticipada',
            'late_arrival' => 'Llegada tardía',
            'early_departure' => 'Salida anticipada',
            'late_departure' => 'Salida tardía',
            'arrival_exact' => 'Entrada exacta',
            'departure_exact' => 'Salida exacta',
            'no_plan' => 'Sin plan',
        ];
        $src = [
            TimeControlRulesService::SOURCE_PLANNED => 'planificada',
            TimeControlRulesService::SOURCE_PUNCHED => 'fichada',
            TimeControlRulesService::SOURCE_MANUAL => 'manual',
        ];
        $parts = [];
        if ($entry) {
            $parts[] = ($map[$entry] ?? $entry).': '.($src[$meta['entry_source'] ?? ''] ?? ($meta['entry_source'] ?? ''));
        }
        if ($exit) {
            $parts[] = ($map[$exit] ?? $exit).': '.($src[$meta['exit_source'] ?? ''] ?? ($meta['exit_source'] ?? ''));
        }
        $scope = match ($meta['scope'] ?? null) {
            'store' => 'establecimiento',
            'company' => 'empresa',
            'defaults' => 'predeterminado',
            default => null,
        };
        $suffix = $scope ? ' · '.$scope.($meta['version'] ? ' v'.$meta['version'] : '') : '';

        return implode(' · ', $parts).$suffix;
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
        $planned = $plannedSnapshot['intervals'];
        $work = $punched['work_intervals'] ?? [];
        $tz = WorkforceDateTime::DEFAULT_TZ;

        if (count($planned) > 1 || count($work) > 1) {
            if (count($planned) !== count($work) || $work === []) {
                return false;
            }
            foreach ($planned as $idx => $p) {
                $w = $work[$idx] ?? null;
                if (! $w || empty($w['start']) || empty($w['end'])) {
                    return false;
                }
                $pIn = WorkforceDateTime::formatCivil($p['starts_at'] ?? null, 'H:i', $tz);
                $pOut = WorkforceDateTime::formatCivil($p['ends_at'] ?? null, 'H:i', $tz);
                $fIn = WorkforceDateTime::formatLocal($w['start'], 'H:i', $tz);
                $fOut = WorkforceDateTime::formatLocal($w['end'], 'H:i', $tz);
                if ($pIn !== $fIn || $pOut !== $fOut) {
                    return false;
                }
            }

            return true;
        }

        $clockIn = $punched['clock_in'] ?? null;
        $clockOut = $punched['clock_out'] ?? null;
        if (! $clockIn || ! $clockOut) {
            return false;
        }
        $first = $planned[0];
        $last = $planned[array_key_last($planned)];
        $pIn = WorkforceDateTime::formatCivil($first['starts_at'], 'H:i', $tz);
        $pOut = WorkforceDateTime::formatCivil($last['ends_at'], 'H:i', $tz);
        $fIn = WorkforceDateTime::formatLocal($clockIn, 'H:i', $tz);
        $fOut = WorkforceDateTime::formatLocal($clockOut, 'H:i', $tz);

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
        $workIntervals = $punched['work_intervals'] ?? [];
        if (collect($workIntervals)->contains(fn ($i) => ($i['end'] ?? null) === null || ! empty($i['incomplete']))) {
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
        if ($intervals === []) {
            return false;
        }
        $tz = WorkforceDateTime::DEFAULT_TZ;
        $work = $punched['work_intervals'] ?? [];
        if (count($intervals) > 1 || count($work) > 1) {
            if (count($intervals) !== count($work)) {
                return false;
            }
            foreach ($intervals as $idx => $interval) {
                $w = $work[$idx] ?? null;
                if (! $w || empty($w['start']) || empty($w['end'])) {
                    return false;
                }
                $pIn = WorkforceDateTime::formatLocal($interval['start'] ?? $interval['starts_at'] ?? null, 'H:i', $tz);
                $pOut = WorkforceDateTime::formatLocal($interval['end'] ?? $interval['ends_at'] ?? null, 'H:i', $tz);
                $fIn = WorkforceDateTime::formatLocal($w['start'], 'H:i', $tz);
                $fOut = WorkforceDateTime::formatLocal($w['end'], 'H:i', $tz);
                if ($pIn !== $fIn || $pOut !== $fOut) {
                    return false;
                }
            }

            return true;
        }
        if (empty($punched['clock_in']) || empty($punched['clock_out'])) {
            return false;
        }
        $first = $intervals[0];
        $last = $intervals[array_key_last($intervals)];
        $pIn = WorkforceDateTime::formatLocal($first['start'] ?? $first['starts_at'] ?? null, 'H:i', $tz);
        $pOut = WorkforceDateTime::formatLocal($last['end'] ?? $last['ends_at'] ?? null, 'H:i', $tz);
        $fIn = WorkforceDateTime::formatLocal($punched['clock_in'], 'H:i', $tz);
        $fOut = WorkforceDateTime::formatLocal($punched['clock_out'], 'H:i', $tz);

        return $pIn === $fIn && $pOut === $fOut;
    }

    /**
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>
     */
    private function formatPunchLayer(?array $summary, string $tz): array
    {
        if (! $summary) {
            return [
                'clock_in' => null,
                'clock_out' => null,
                'clock_in_label' => '—',
                'clock_out_label' => '—',
                'intervals' => [],
                'breaks' => [],
                'label' => '—',
                'breaks_label' => '—',
                'worked_hours_label' => '—',
                'elapsed_hours_label' => '—',
                'break_hours_label' => '—',
                'is_incomplete' => false,
                'has_open_interval' => false,
            ];
        }

        $in = $summary['clock_in'] ?? null;
        $out = $summary['clock_out'] ?? null;
        $workIntervals = $summary['work_intervals'] ?? [];
        if ($workIntervals === [] && $in) {
            $workIntervals = [[
                'start' => $in,
                'end' => $out,
                'incomplete' => $out === null,
            ]];
        }

        $normalizedIntervals = collect($workIntervals)->values()->map(function ($i, $idx) use ($tz) {
            $start = $i['start'] ?? null;
            $end = $i['end'] ?? null;
            $incomplete = (bool) ($i['incomplete'] ?? ($end === null));
            $crossesMidnight = false;
            if ($start && $end) {
                $crossesMidnight = WorkforceDateTime::formatLocal($start, 'Y-m-d', $tz)
                    !== WorkforceDateTime::formatLocal($end, 'Y-m-d', $tz);
            }

            return [
                'index' => $idx,
                'starts_at' => WorkforceDateTime::toIsoUtc($start),
                'ends_at' => $end ? WorkforceDateTime::toIsoUtc($end) : null,
                'start_label' => $start ? WorkforceDateTime::formatLocal($start, 'H:i', $tz) : '—',
                'end_label' => $end ? WorkforceDateTime::formatLocal($end, 'H:i', $tz) : '…',
                'incomplete' => $incomplete,
                'crosses_midnight' => $crossesMidnight,
            ];
        })->all();

        $breakSeconds = (int) ($summary['break_seconds'] ?? 0);
        $breaksLabel = $summary['breaks_label'] ?? '—';
        if ($breakSeconds > 0 && count($summary['breaks'] ?? []) === 1) {
            // Mantener label de franja; el total en horas se expone aparte.
        }

        return [
            'clock_in' => WorkforceDateTime::toIsoUtc($in),
            'clock_out' => WorkforceDateTime::toIsoUtc($out),
            'clock_in_label' => WorkforceDateTime::formatLocal($in, 'H:i', $tz),
            'clock_out_label' => $out ? WorkforceDateTime::formatLocal($out, 'H:i', $tz) : '…',
            'intervals' => $normalizedIntervals,
            'breaks' => collect($summary['breaks'] ?? [])->map(fn ($b) => [
                'start' => isset($b['start']) ? WorkforceDateTime::toIsoUtc($b['start']) : null,
                'end' => isset($b['end']) ? WorkforceDateTime::toIsoUtc($b['end']) : null,
                'start_label' => isset($b['start']) ? WorkforceDateTime::formatLocal($b['start'], 'H:i', $tz) : null,
                'end_label' => isset($b['end']) ? WorkforceDateTime::formatLocal($b['end'], 'H:i', $tz) : null,
            ])->all(),
            'label' => collect($normalizedIntervals)
                ->map(fn ($i) => ($i['start_label'] ?? '—').'–'.($i['end_label'] ?? '…'))
                ->implode(' · ') ?: WorkforceDateTime::formatLocalInterval($in, $out, $tz),
            'breaks_label' => $breaksLabel,
            'worked_hours_label' => $summary['worked_hours_label'] ?? '—',
            'elapsed_hours_label' => $summary['elapsed_hours_label'] ?? '—',
            'break_hours_label' => $summary['break_hours_label']
                ?? ($breakSeconds > 0 ? sprintf('%d:%02d', intdiv($breakSeconds, 3600), intdiv($breakSeconds % 3600, 60)) : '—'),
            'is_incomplete' => (bool) ($summary['is_incomplete'] ?? false),
            'has_open_interval' => collect($normalizedIntervals)->contains(fn ($i) => ! empty($i['incomplete'])),
        ];
    }

    /**
     * Detecta solapes entre intervalos planificados (turnos duplicados / solapados).
     * No fusiona intervalos: solo marca incidencia para revisión manual.
     *
     * @param  list<array<string, mixed>>  $intervals
     */
    private function plannedIntervalsOverlap(array $intervals): bool
    {
        if (count($intervals) < 2) {
            return false;
        }

        $normalized = [];
        foreach ($intervals as $interval) {
            $start = WorkforceDateTime::civil($interval['starts_at'] ?? null);
            $end = WorkforceDateTime::civil($interval['ends_at'] ?? null);
            if (! $start || ! $end) {
                continue;
            }
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            $normalized[] = [$start, $end];
        }

        usort($normalized, fn ($a, $b) => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        for ($i = 1, $n = count($normalized); $i < $n; $i++) {
            // Solape real (no solo contiguo): inicio del siguiente < fin del anterior.
            if ($normalized[$i][0]->lessThan($normalized[$i - 1][1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $intervals
     * @return list<array<string, mixed>>
     */
    private function normalizePlannedIntervals(array $intervals, string $tz): array
    {
        $seen = [];

        return collect($intervals)->map(function ($i) use ($tz) {
            $start = WorkforceDateTime::civil($i['starts_at'] ?? null, $tz);
            $end = WorkforceDateTime::civil($i['ends_at'] ?? null, $tz);

            return array_merge($i, [
                'starts_at' => $start?->format('Y-m-d\TH:i:sP'),
                'ends_at' => $end?->format('Y-m-d\TH:i:sP'),
                'start_label' => $start?->format('H:i'),
                'end_label' => $end?->format('H:i'),
                'crosses_midnight' => $start && $end && $start->toDateString() !== $end->toDateString(),
                'label' => WorkforceDateTime::formatCivilInterval($start, $end, $tz),
            ]);
        })->filter(function (array $i) use (&$seen) {
            $key = ($i['starts_at'] ?? '').'|'.($i['ends_at'] ?? '');
            if ($key === '|' || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $intervals
     * @return list<array<string, mixed>>
     */
    private function normalizeProposalIntervals(array $intervals, string $tz): array
    {
        return collect($intervals)->map(function ($i) use ($tz) {
            $startRaw = $i['start'] ?? $i['starts_at'] ?? null;
            $endRaw = $i['end'] ?? $i['ends_at'] ?? null;
            // Propuestas pueden venir de fichaje (UTC) o planificado (civil); instant() cubre ISO con offset.
            $start = WorkforceDateTime::instant($startRaw) ?? WorkforceDateTime::civil($startRaw, $tz)?->utc();
            $end = WorkforceDateTime::instant($endRaw) ?? WorkforceDateTime::civil($endRaw, $tz)?->utc();

            return [
                'start' => $start ? WorkforceDateTime::toIsoUtc($start) : null,
                'end' => $end ? WorkforceDateTime::toIsoUtc($end) : null,
                'source' => $i['source'] ?? 'manual',
                'start_label' => $start ? WorkforceDateTime::formatLocal($start, 'H:i', $tz) : null,
                'end_label' => $end ? WorkforceDateTime::formatLocal($end, 'H:i', $tz) : null,
            ];
        })->all();
    }

    private function formatIntervalsLabel(array $intervals, string $tz): string
    {
        if ($intervals === []) {
            return '—';
        }

        return collect($intervals)
            ->map(fn ($i) => WorkforceDateTime::formatCivilInterval($i['starts_at'] ?? null, $i['ends_at'] ?? null, $tz))
            ->implode(' · ');
    }

    private function formatPlannedBreaks(array $breaks): string
    {
        if ($breaks === []) {
            return '—';
        }
        $mins = collect($breaks)->sum(fn ($b) => (int) ($b['planned_break_minutes'] ?? 0));

        return $mins > 0 ? $mins.' min' : '—';
    }

    private function formatProposalLabel(array $intervals, string $tz): string
    {
        if ($intervals === []) {
            return '—';
        }

        return collect($intervals)->map(function ($i) use ($tz) {
            $start = $i['start'] ?? $i['starts_at'] ?? null;
            $end = $i['end'] ?? $i['ends_at'] ?? null;
            if (! $start || ! $end) {
                return null;
            }
            $src = $i['source'] ?? 'manual';

            return WorkforceDateTime::formatLocalInterval($start, $end, $tz).' ('.$src.')';
        })->filter()->implode(' · ') ?: '—';
    }

    private function formatProposalBreaks(array $breaks, string $tz): string
    {
        if ($breaks === []) {
            return '—';
        }

        $mins = collect($breaks)->sum(function ($b) use ($tz) {
            if (isset($b['minutes']) || isset($b['planned_break_minutes'])) {
                return (int) ($b['minutes'] ?? $b['planned_break_minutes'] ?? 0);
            }
            $start = WorkforceDateTime::instant($b['start'] ?? null)
                ?? WorkforceDateTime::civil($b['start'] ?? null, $tz)?->utc();
            $end = WorkforceDateTime::instant($b['end'] ?? null)
                ?? WorkforceDateTime::civil($b['end'] ?? null, $tz)?->utc();
            if ($start && $end && $end->greaterThan($start)) {
                return (int) round($start->diffInSeconds($end) / 60);
            }

            return 0;
        });

        return $mins > 0 ? $mins.' min' : '0 min';
    }

    /**
     * @param  array<string, mixed>|null  $effective
     * @param  array<string, mixed>|null  $punched
     */
    private function safeDurationLabel(?array $effective, ?array $punched): string
    {
        $label = $effective['worked_hours_label'] ?? $punched['worked_hours_label'] ?? '—';
        if ($this->durationLooksIncoherent($effective, $punched)) {
            return $label.' · revisar';
        }

        return $label;
    }

    /**
     * @param  array<string, mixed>|null  $effective
     * @param  array<string, mixed>|null  $punched
     */
    private function durationLooksIncoherent(?array $effective, ?array $punched): bool
    {
        $summary = $effective ?? $punched;
        if (! $summary) {
            return false;
        }
        $in = $summary['clock_in'] ?? null;
        $out = $summary['clock_out'] ?? null;
        if (! $in || ! $out) {
            return (bool) ($summary['is_incomplete'] ?? false);
        }
        $start = WorkforceDateTime::instant($in);
        $end = WorkforceDateTime::instant($out);
        if (! $start || ! $end) {
            return true;
        }
        if ($end->lessThanOrEqualTo($start)) {
            return true;
        }
        // Duración < 2 min con entrada y salida presentes suele indicar prueba o error de fichaje.
        return ($end->getTimestamp() - $start->getTimestamp()) < 120
            && ($summary['is_provisional'] ?? false);
    }
}
