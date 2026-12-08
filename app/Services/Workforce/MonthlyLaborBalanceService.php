<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceHourBankReservation;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Models\WorkforceScheduleAbsence;
use App\Models\WorkforceSchedulePlanVersion;
use App\Models\WorkforceWorkdayValidation;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\HourBankReservationStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Consolidación mensual (Fase 4.4.3).
 *
 * - Obligación contractual por calendario / distribución; sin ×4.
 * - Distingue planificado, registrado, validado y computable.
 * - Cobertura por counter_group (included/excluded/neutral).
 * - Multi-tienda: una obligación por empresa; desglose por store.
 * - No escribe extras, deudas ni overtime_records.
 */
final class MonthlyLaborBalanceService
{
    public const ALGORITHM_VERSION = 1;

    public const PERIOD_TYPE_CALENDAR_MONTH = 'calendar_month';

    public function __construct(
        private readonly ContractProfileService $contracts,
        private readonly LaborPolicyService $policies,
        private readonly ScheduleCoverageService $coverage,
        private readonly DailyLaborCalculationService $daily,
    ) {}

    /**
     * @return array{starts_on: CarbonImmutable, ends_on: CarbonImmutable, period_key: string, period_type: string}
     */
    public function resolvePeriodBounds(CarbonImmutable|string $month, string $periodType = self::PERIOD_TYPE_CALENDAR_MONTH): array
    {
        $anchor = $month instanceof CarbonImmutable
            ? $month->setTimezone('Europe/Madrid')
            : CarbonImmutable::parse($month, 'Europe/Madrid');

        // Estructura lista para otros tipos; inicial = mes natural.
        if ($periodType !== self::PERIOD_TYPE_CALENDAR_MONTH) {
            $periodType = self::PERIOD_TYPE_CALENDAR_MONTH;
        }

        $starts = $anchor->startOfMonth()->startOfDay();
        $ends = $anchor->endOfMonth()->startOfDay();

        return [
            'starts_on' => $starts,
            'ends_on' => $ends,
            'period_key' => $starts->format('Y-m'),
            'period_type' => $periodType,
        ];
    }

    public function ensurePeriod(int $companyId, CarbonImmutable|string $month): WorkforceLaborPeriod
    {
        $bounds = $this->resolvePeriodBounds($month);

        return WorkforceLaborPeriod::query()->firstOrCreate(
            [
                'company_id' => $companyId,
                'period_type' => $bounds['period_type'],
                'period_key' => $bounds['period_key'],
            ],
            [
                'starts_on' => $bounds['starts_on']->toDateString(),
                'ends_on' => $bounds['ends_on']->toDateString(),
                'status' => LaborPeriodStatus::OPEN,
                'closure_version' => 0,
            ]
        );
    }

    public function currentFor(int $companyId, int $employeeId, string $periodKey, string $periodType = self::PERIOD_TYPE_CALENDAR_MONTH): ?WorkforceMonthlyLaborBalance
    {
        return WorkforceMonthlyLaborBalance::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('period_type', $periodType)
            ->where('period_key', $periodKey)
            ->where('is_current', true)
            ->first();
    }

    public function calculate(
        Employee $employee,
        CarbonImmutable|string $month,
        ?User $actor = null,
        bool $force = false,
        bool $ensureDaily = false,
    ): WorkforceMonthlyLaborBalance {
        $companyId = (int) $employee->company_id;
        $bounds = $this->resolvePeriodBounds($month);
        $period = $this->ensurePeriod($companyId, $bounds['starts_on']);

        if ($period->isClosed()) {
            throw ValidationException::withMessages([
                'period' => 'El período está cerrado. Reábralo con autorización antes de recalcular.',
            ]);
        }

        return DB::transaction(function () use ($employee, $bounds, $period, $actor, $force, $ensureDaily, $companyId) {
            $existing = WorkforceMonthlyLaborBalance::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employee->id)
                ->where('period_type', $bounds['period_type'])
                ->where('period_key', $bounds['period_key'])
                ->where('is_current', true)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status === MonthlyLaborBalanceStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'status' => 'El balance está cerrado y no puede recalcularse.',
                ]);
            }

            if ($ensureDaily) {
                $this->ensureDailyResults($employee, $bounds['starts_on'], $bounds['ends_on'], $actor);
            }

            $payload = $this->buildPayload($employee, $bounds, $period);

            if ($existing && ! $force && $this->fingerprint($existing) === $payload['fingerprint']) {
                return $existing;
            }

            $nextVersion = $existing ? ((int) $existing->calculation_version + 1) : 1;

            if ($existing) {
                $existing->is_current = false;
                $existing->status = MonthlyLaborBalanceStatus::OUTDATED;
                $existing->save();
            }

            $row = new WorkforceMonthlyLaborBalance(array_merge($payload['attributes'], [
                'company_id' => $companyId,
                'employee_id' => $employee->id,
                'labor_period_id' => $period->id,
                'period_type' => $bounds['period_type'],
                'period_key' => $bounds['period_key'],
                'starts_on' => $bounds['starts_on']->toDateString(),
                'ends_on' => $bounds['ends_on']->toDateString(),
                'is_current' => true,
                'calculation_version' => $nextVersion,
                'algorithm_version' => self::ALGORITHM_VERSION,
                'calculated_at' => now(),
                'calculated_by' => $actor?->id,
                'supersedes_id' => $existing?->id,
            ]));
            $row->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $companyId,
                'actor_user_id' => $actor?->id,
                'action' => $existing ? 'monthly_labor_balance.recalculated' : 'monthly_labor_balance.calculated',
                'subject_type' => WorkforceMonthlyLaborBalance::class,
                'subject_id' => $row->id,
                'before' => $existing ? [
                    'id' => $existing->id,
                    'calculation_version' => $existing->calculation_version,
                    'status' => $existing->status,
                ] : null,
                'after' => [
                    'id' => $row->id,
                    'period_key' => $row->period_key,
                    'status' => $row->status,
                    'contractual_seconds' => $row->contractual_seconds,
                    'computable_seconds' => $row->computable_seconds,
                ],
            ]);

            $this->refreshPeriodStatus($period);

            $fresh = $row->fresh();
            if (class_exists(AdditionalHourDetectionService::class)) {
                try {
                    app(AdditionalHourDetectionService::class)->syncFromBalance($fresh, $actor);
                } catch (\Throwable) {
                    // La detección no debe romper el cálculo del balance.
                }
            }

            return $fresh;
        });
    }

    /**
     * @return list<WorkforceMonthlyLaborBalance>
     */
    public function calculateCompanyMonth(
        int $companyId,
        CarbonImmutable|string $month,
        ?User $actor = null,
        bool $force = false,
        bool $ensureDaily = false,
        ?int $storeId = null,
    ): array {
        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->when($storeId, fn ($q) => $q->whereHas('stores', fn ($s) => $s->where('stores.id', $storeId)))
            ->orderBy('full_name')
            ->get();

        $out = [];
        foreach ($employees as $employee) {
            $out[] = $this->calculate($employee, $month, $actor, $force, $ensureDaily);
        }

        return $out;
    }

    /**
     * Actualiza el balance oficial de los empleados y meses que cubre una semana
     * recién publicada. Reutiliza el cálculo diario y el mensual; no escribe
     * fichajes, validaciones ni períodos cerrados.
     *
     * @param  list<int>  $employeeIds
     */
    public function refreshAfterSchedulePublish(
        int $companyId,
        array $employeeIds,
        string $periodStart,
        string $periodEnd,
        ?User $actor = null,
    ): void {
        if ($companyId <= 0 || $employeeIds === []) {
            return;
        }

        $weekStart = CarbonImmutable::parse($periodStart, 'Europe/Madrid')->startOfDay();
        $weekEnd = CarbonImmutable::parse($periodEnd, 'Europe/Madrid')->startOfDay();
        $months = collect([$weekStart->startOfMonth(), $weekEnd->startOfMonth()])
            ->unique(fn (CarbonImmutable $month) => $month->format('Y-m'))
            ->values();

        foreach (array_unique(array_map('intval', $employeeIds)) as $employeeId) {
            if ($employeeId <= 0) {
                continue;
            }
            $employee = Employee::query()->find($employeeId);
            if (! $employee || (int) $employee->company_id !== $companyId) {
                continue;
            }

            foreach ($months as $month) {
                $this->refreshEmployeeMonthAfterPublish($employee, $month, $weekStart, $weekEnd, $actor);
            }
        }
    }

    public function markOutdatedForEmployeePeriod(
        int $companyId,
        int $employeeId,
        CarbonImmutable|string $on,
        ?User $actor = null,
        string $reason = 'source_changed',
    ): void {
        $bounds = $this->resolvePeriodBounds($on);
        $period = WorkforceLaborPeriod::query()
            ->where('company_id', $companyId)
            ->where('period_type', $bounds['period_type'])
            ->where('period_key', $bounds['period_key'])
            ->first();

        if ($period && $period->isClosed()) {
            return;
        }

        $current = $this->currentFor($companyId, $employeeId, $bounds['period_key'], $bounds['period_type']);
        if (! $current || $current->status === MonthlyLaborBalanceStatus::CLOSED) {
            return;
        }

        $current->status = MonthlyLaborBalanceStatus::OUTDATED;
        $current->save();

        WorkforceAuditLog::query()->create([
            'company_id' => $companyId,
            'actor_user_id' => $actor?->id,
            'action' => 'monthly_labor_balance.marked_outdated',
            'subject_type' => WorkforceMonthlyLaborBalance::class,
            'subject_id' => $current->id,
            'before' => null,
            'after' => ['period_key' => $bounds['period_key'], 'reason' => $reason],
        ]);

        if (app()->bound(AdditionalHourDetectionService::class)
            || class_exists(AdditionalHourDetectionService::class)) {
            try {
                app(AdditionalHourDetectionService::class)->markOutdatedForBalance($current, $actor, $reason);
            } catch (\Throwable) {
                // La detección 4.4.4 puede no estar cableada en contextos parciales de test.
            }
        }
    }

    public function markOutdatedForOpenCompanyPeriods(
        int $companyId,
        ?User $actor = null,
        string $reason = 'policy_changed',
    ): void {
        $balances = WorkforceMonthlyLaborBalance::query()
            ->where('company_id', $companyId)
            ->where('is_current', true)
            ->where('status', '!=', MonthlyLaborBalanceStatus::CLOSED)
            ->get();

        foreach ($balances as $balance) {
            if ($balance->period?->isClosed()) {
                continue;
            }
            $period = WorkforceLaborPeriod::query()->find($balance->labor_period_id);
            if ($period && $period->isClosed()) {
                continue;
            }

            $balance->status = MonthlyLaborBalanceStatus::OUTDATED;
            $balance->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $companyId,
                'actor_user_id' => $actor?->id,
                'action' => 'monthly_labor_balance.marked_outdated',
                'subject_type' => WorkforceMonthlyLaborBalance::class,
                'subject_id' => $balance->id,
                'before' => null,
                'after' => ['period_key' => $balance->period_key, 'reason' => $reason],
            ]);

            if (class_exists(AdditionalHourDetectionService::class)) {
                try {
                    app(AdditionalHourDetectionService::class)->markOutdatedForBalance($balance, $actor, $reason);
                } catch (\Throwable) {
                }
            }
        }
    }

    public function refreshPeriodStatus(WorkforceLaborPeriod $period): WorkforceLaborPeriod
    {
        if ($period->isClosed()) {
            return $period;
        }

        $balances = WorkforceMonthlyLaborBalance::query()
            ->where('labor_period_id', $period->id)
            ->where('is_current', true)
            ->get();

        $incidents = app(LaborPeriodBlockingIncidents::class)->forPeriod($period);
        $hasBlocking = ! app(LaborPeriodBlockingIncidents::class)->isEmpty($incidents);
        $needsReview = 0;
        $ready = 0;

        foreach ($balances as $balance) {
            if (in_array($balance->status, [
                MonthlyLaborBalanceStatus::NEEDS_REVIEW,
                MonthlyLaborBalanceStatus::OUTDATED,
                MonthlyLaborBalanceStatus::PROVISIONAL,
                MonthlyLaborBalanceStatus::OPEN,
            ], true)) {
                $needsReview++;
            }
            if ($balance->status === MonthlyLaborBalanceStatus::READY_TO_CLOSE) {
                $ready++;
            }
        }

        if ($balances->isEmpty()) {
            $period->status = $period->status === LaborPeriodStatus::REOPENED
                ? LaborPeriodStatus::REOPENED
                : LaborPeriodStatus::OPEN;
        } elseif ($hasBlocking) {
            $period->status = LaborPeriodStatus::PENDING_REVIEW;
        } elseif ($ready === $balances->count() && $needsReview === 0) {
            $period->status = LaborPeriodStatus::READY_TO_CLOSE;
        } else {
            $period->status = $period->reopened_at
                ? LaborPeriodStatus::REOPENED
                : LaborPeriodStatus::OPEN;
        }

        $period->blocking_reasons = $hasBlocking ? $incidents : null;
        $period->save();

        return $period->fresh();
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable, period_key: string, period_type: string}  $bounds
     * @return array{attributes: array<string, mixed>, fingerprint: string}
     */
    private function buildPayload(Employee $employee, array $bounds, WorkforceLaborPeriod $period): array
    {
        $companyId = (int) $employee->company_id;
        $starts = $bounds['starts_on'];
        $ends = $bounds['ends_on'];

        $hireStart = $employee->start_date
            ? CarbonImmutable::parse($employee->start_date, 'Europe/Madrid')->startOfDay()
            : null;
        $effectiveStart = $hireStart && $hireStart->gt($starts) ? $hireStart : $starts;

        $leaveEnd = $employee->end_date
            ? CarbonImmutable::parse($employee->end_date, 'Europe/Madrid')->startOfDay()
            : null;
        $effectiveEnd = $leaveEnd && $leaveEnd->lt($ends) ? $leaveEnd : $ends;

        if ($effectiveStart->gt($effectiveEnd)) {
            $reviewReasons = ['Pendiente de revisión: el empleado no tiene vigencia laboral en el período.'];
            $attributes = [
                'labor_policy_id' => null,
                'labor_policy_version' => null,
                'contractual_seconds' => 0,
                'contractual_resolved' => false,
                'planned_seconds' => 0,
                'registered_seconds' => 0,
                'validated_seconds' => 0,
                'computable_seconds' => 0,
                'absence_included_seconds' => 0,
                'absence_excluded_seconds' => 0,
                'absence_neutral_seconds' => 0,
                'absence_coverage_seconds' => 0,
                'diff_computable_vs_contractual_seconds' => null,
                'diff_planned_vs_contractual_seconds' => null,
                'diff_computable_vs_planned_seconds' => 0,
                'pending_days' => 0,
                'ambiguous_days' => 0,
                'ready_days' => 0,
                'store_ids' => [],
                'store_breakdown' => [],
                'weekly_breakdown' => [],
                'daily_result_ids' => [],
                'review_reasons' => $reviewReasons,
                'absence_snapshot' => [],
                'inputs_snapshot' => [
                    'balance_method' => 'period',
                    'period_type' => $bounds['period_type'],
                    'effective_start' => $effectiveStart->toDateString(),
                    'effective_end' => $effectiveEnd->toDateString(),
                    'policy_scope' => null,
                    'days_with_daily_results' => 0,
                    'algorithm_version' => self::ALGORITHM_VERSION,
                ],
                'status' => MonthlyLaborBalanceStatus::NEEDS_REVIEW,
            ];

            return [
                'attributes' => $attributes,
                'fingerprint' => $this->fingerprintFromAttributes($attributes),
            ];
        }

        $assignment = $this->contracts->resolveForEmployee($employee, $effectiveStart);
        $primaryStoreId = $employee->stores()->orderBy('stores.id')->value('stores.id');
        $primaryStoreId = $primaryStoreId !== null ? (int) $primaryStoreId : null;
        $policyResolved = $this->policies->resolvedRules(
            $companyId,
            $primaryStoreId,
            $assignment?->contract_profile_id ? (int) $assignment->contract_profile_id : null,
            $effectiveStart,
        );
        $rules = $policyResolved['rules'] ?? [];
        $balanceMethod = (string) data_get($rules, 'contractual_balance.method', 'period');

        $dailyRows = WorkforceDailyLaborResult::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->where('is_current', true)
            ->whereDate('work_date', '>=', $effectiveStart->toDateString())
            ->whereDate('work_date', '<=', $effectiveEnd->toDateString())
            ->orderBy('work_date')
            ->get();

        $validations = WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $effectiveStart->toDateString())
            ->whereDate('work_date', '<=', $effectiveEnd->toDateString())
            ->get()
            ->groupBy(fn ($v) => $v->work_date->toDateString().'|'.$v->store_id);

        $reviewReasons = [];
        $planned = 0;
        $registered = 0;
        $validated = 0;
        $computable = 0;
        $pendingDays = 0;
        $ambiguousDays = 0;
        $readyDays = 0;
        $dailyIds = [];
        $storeBreakdown = [];
        $daysWithActivity = [];

        foreach ($dailyRows as $row) {
            $dateKey = $row->work_date->toDateString();
            $storeId = (int) $row->store_id;
            $daysWithActivity[$dateKey] = true;
            $dailyIds[] = $row->id;

            $planned += (int) $row->planned_work_seconds;
            $registered += (int) $row->elapsed_seconds;
            $computable += (int) $row->computable_seconds;

            $valKey = $dateKey.'|'.$storeId;
            $validation = $validations->get($valKey)?->first();
            if ($validation && ValidationStatus::isTerminalReconciled((string) $validation->status)) {
                $validated += (int) ($validation->duration_seconds ?? $row->computable_seconds);
            }

            if ($row->status === DailyLaborResultStatus::READY) {
                $readyDays++;
            } elseif ($row->status === DailyLaborResultStatus::NEEDS_REVIEW || $row->has_absence_overlap) {
                $ambiguousDays++;
            } else {
                $pendingDays++;
            }

            if (! isset($storeBreakdown[$storeId])) {
                $storeBreakdown[$storeId] = [
                    'store_id' => $storeId,
                    'planned_seconds' => 0,
                    'registered_seconds' => 0,
                    'validated_seconds' => 0,
                    'computable_seconds' => 0,
                    'absence_coverage_seconds' => 0,
                    'days' => 0,
                ];
            }
            $storeBreakdown[$storeId]['planned_seconds'] += (int) $row->planned_work_seconds;
            $storeBreakdown[$storeId]['registered_seconds'] += (int) $row->elapsed_seconds;
            $storeBreakdown[$storeId]['computable_seconds'] += (int) $row->computable_seconds;
            $storeBreakdown[$storeId]['days']++;
            if ($validation && ValidationStatus::isTerminalReconciled((string) $validation->status)) {
                $storeBreakdown[$storeId]['validated_seconds'] += (int) ($validation->duration_seconds ?? $row->computable_seconds);
            }

            if ($row->has_absence_overlap) {
                $reviewReasons[] = 'Solape ausencia/fichaje el '.$dateKey.'.';
            }
            if ($row->status === DailyLaborResultStatus::NEEDS_REVIEW) {
                $reviewReasons[] = 'Jornada ambigua el '.$dateKey.'.';
            }
            if ($row->status === DailyLaborResultStatus::PROVISIONAL || ! $row->validation_reconciled) {
                $reviewReasons[] = 'Jornada no confirmada el '.$dateKey.'.';
            }
        }

        $absenceAgg = $this->aggregateAbsences(
            $employee,
            $effectiveStart,
            $effectiveEnd,
            $dailyRows,
            $storeBreakdown,
        );
        $reviewReasons = array_merge($reviewReasons, $absenceAgg['review_reasons']);

        $contractual = $this->resolveContractualObligation(
            $employee,
            $effectiveStart,
            $effectiveEnd,
            $balanceMethod,
            $reviewReasons,
        );

        $contractualSeconds = $contractual['seconds'];
        $contractualResolved = $contractual['resolved'];
        $reviewReasons = array_values(array_unique(array_merge($reviewReasons, $contractual['review_reasons'])));

        $absenceCoverage = $absenceAgg['included_seconds'];
        // Horas de bolsa consumidas por compensación planificada (no son trabajo efectivo).
        $compensatedBankSeconds = $this->compensatedBankSecondsForPeriod(
            (int) $employee->company_id,
            (int) $employee->id,
            $effectiveStart,
            $effectiveEnd,
        );
        // Cobertura informativa: no se suma a computable; se reporta aparte.
        // Diferencia contractual usa computable + cobertura included + bolsa consumida
        // (sin convertir el descanso compensatorio en horas trabajadas).
        $coveredTowardContract = $computable + $absenceCoverage + $compensatedBankSeconds;

        $diffComputableVsContractual = $contractualResolved && $contractualSeconds !== null
            ? ($coveredTowardContract - $contractualSeconds)
            : null;
        $diffPlannedVsContractual = $contractualResolved && $contractualSeconds !== null
            ? (($planned + $absenceCoverage + $compensatedBankSeconds) - $contractualSeconds)
            : null;
        $diffComputableVsPlanned = $computable - $planned;

        $weekly = $this->buildWeeklyBreakdown(
            $employee,
            $effectiveStart,
            $effectiveEnd,
            $dailyRows,
            $absenceAgg['by_date'],
            $contractual['by_date'],
        );

        $status = $this->resolveBalanceStatus(
            $contractualResolved,
            $pendingDays,
            $ambiguousDays,
            $reviewReasons,
            $dailyRows->isEmpty() && $absenceCoverage === 0,
        );

        $attributes = [
            'labor_policy_id' => $policyResolved['policy_id'] ?? null,
            'labor_policy_version' => $policyResolved['version'] ?? null,
            'contractual_seconds' => $contractualSeconds,
            'contractual_resolved' => $contractualResolved,
            'planned_seconds' => $planned,
            'registered_seconds' => $registered,
            'validated_seconds' => $validated,
            'computable_seconds' => $computable,
            'absence_included_seconds' => $absenceAgg['included_seconds'],
            'absence_excluded_seconds' => $absenceAgg['excluded_seconds'],
            'absence_neutral_seconds' => $absenceAgg['neutral_seconds'],
            'absence_coverage_seconds' => $absenceCoverage,
            'diff_computable_vs_contractual_seconds' => $diffComputableVsContractual,
            'diff_planned_vs_contractual_seconds' => $diffPlannedVsContractual,
            'diff_computable_vs_planned_seconds' => $diffComputableVsPlanned,
            'pending_days' => $pendingDays,
            'ambiguous_days' => $ambiguousDays,
            'ready_days' => $readyDays,
            'store_ids' => array_values(array_map('intval', array_keys($storeBreakdown))),
            'store_breakdown' => array_values($storeBreakdown),
            'weekly_breakdown' => $weekly,
            'daily_result_ids' => $dailyIds,
            'review_reasons' => $reviewReasons,
            'absence_snapshot' => $absenceAgg['snapshot'],
            'inputs_snapshot' => [
                'balance_method' => $balanceMethod,
                'period_type' => $bounds['period_type'],
                'effective_start' => $effectiveStart->toDateString(),
                'effective_end' => $effectiveEnd->toDateString(),
                'policy_scope' => $policyResolved['scope'] ?? null,
                'policy_id' => $policyResolved['policy_id'] ?? null,
                'policy_version' => $policyResolved['version'] ?? null,
                'contract_profile_id' => $assignment?->contract_profile_id,
                'primary_store_id' => $primaryStoreId,
                'days_with_daily_results' => count($daysWithActivity),
                'algorithm_version' => self::ALGORITHM_VERSION,
                'compensated_bank_seconds' => $compensatedBankSeconds,
            ],
            'status' => $status,
        ];

        return [
            'attributes' => $attributes,
            'fingerprint' => $this->fingerprintFromAttributes($attributes),
        ];
    }

    /**
     * Segundos de bolsa consumidos por compensaciones de planificación cuyo week_start
     * cae en el período. No se cuentan como trabajo efectivo.
     */
    private function compensatedBankSecondsForPeriod(
        int $companyId,
        int $employeeId,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
    ): int {
        return (int) WorkforceHourBankReservation::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('source', 'schedule_publish')
            ->where('status', HourBankReservationStatus::CONSUMED)
            ->whereDate('week_start', '>=', $starts->toDateString())
            ->whereDate('week_start', '<=', $ends->toDateString())
            ->sum('seconds');
    }

    /**
     * @param  list<string>  $reviewReasons
     * @return array{seconds: ?int, resolved: bool, review_reasons: list<string>, by_date: array<string, int>}
     */
    private function resolveContractualObligation(
        Employee $employee,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        string $balanceMethod,
        array $reviewReasons,
    ): array {
        $byDate = [];
        $total = 0;
        $deferredWeeks = [];
        $localReview = [];

        for ($day = $starts; $day->lte($ends); $day = $day->addDay()) {
            $dailyHours = $this->contracts->dailyHoursFor($employee, $day);
            if ($dailyHours !== null) {
                $seconds = (int) round($dailyHours * 3600);
                $byDate[$day->toDateString()] = $seconds;
                $total += $seconds;

                continue;
            }

            $weekKey = $day->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $deferredWeeks[$weekKey][] = $day->toDateString();
        }

        foreach ($deferredWeeks as $weekMonday => $daysInPeriod) {
            $weekStart = CarbonImmutable::parse($weekMonday, 'Europe/Madrid')->startOfDay();
            $weekEnd = $weekStart->addDays(6);

            $weekFullyInside = $weekStart->gte($starts) && $weekEnd->lte($ends);
            $hasFixedSomewhere = false;
            for ($d = $weekStart; $d->lte($weekEnd); $d = $d->addDay()) {
                if ($this->contracts->dailyHoursFor($employee, $d) !== null) {
                    $hasFixedSomewhere = true;
                    break;
                }
            }

            if (! $hasFixedSomewhere) {
                // Sin distribución diaria: atribuir por Mon–Vie del tramo en el mes (calendario).
                // Respetar cambios contractuales a mitad de semana día a día.
                // No usar ×4 ni inventar 8h.
                $weekdayKeys = [];
                foreach ($daysInPeriod as $dateKey) {
                    $dow = CarbonImmutable::parse($dateKey, 'Europe/Madrid')->dayOfWeekIso;
                    if ($dow <= 5) {
                        $weekdayKeys[] = $dateKey;
                    }
                }

                if ($weekdayKeys === []) {
                    foreach ($daysInPeriod as $d) {
                        $byDate[$d] = $byDate[$d] ?? 0;
                    }

                    continue;
                }

                if ($balanceMethod === 'calendar' && ! $weekFullyInside) {
                    $localReview[] = 'Pendiente de revisión: semana '.$weekMonday.' cruza meses sin distribución diaria.';
                    foreach ($daysInPeriod as $d) {
                        $byDate[$d] = $byDate[$d] ?? 0;
                    }

                    continue;
                }

                $seconds = 0;
                $missing = false;
                foreach ($daysInPeriod as $d) {
                    $byDate[$d] = 0;
                }
                foreach ($weekdayKeys as $dateKey) {
                    $day = CarbonImmutable::parse($dateKey, 'Europe/Madrid')->startOfDay();
                    $weeklyHours = $this->contracts->weeklyHoursFor($employee, $day);
                    if ($weeklyHours === null) {
                        $missing = true;
                        $byDate[$dateKey] = 0;

                        continue;
                    }
                    $daySeconds = (int) round(($weeklyHours / 5) * 3600);
                    $byDate[$dateKey] = $daySeconds;
                    $seconds += $daySeconds;
                }

                if ($missing && $seconds === 0) {
                    $localReview[] = 'Pendiente de revisión: sin jornada contractual el '.$weekMonday.'.';

                    continue;
                }

                $total += $seconds;

                continue;
            }

            $localReview[] = 'Pendiente de revisión: semana '.$weekMonday.' con distribución contractual incompleta.';
            foreach ($daysInPeriod as $d) {
                if (! array_key_exists($d, $byDate)) {
                    $byDate[$d] = 0;
                }
            }
        }

        $anyWeekly = $this->contracts->weeklyHoursFor($employee, $starts);
        if ($anyWeekly === null && $total === 0) {
            $localReview[] = 'Pendiente de revisión: no hay información contractual suficiente.';
        }

        $resolved = $localReview === [];

        return [
            // Si hay total parcial con revisión, se muestra como referencia pero no se considera resuelto.
            'seconds' => $total > 0 || $resolved ? $total : null,
            'resolved' => $resolved,
            'review_reasons' => array_values(array_unique($localReview)),
            'by_date' => $byDate,
        ];
    }

    /**
     * @param  Collection<int, WorkforceDailyLaborResult>  $dailyRows
     * @param  array<int, array<string, mixed>>  $storeBreakdown
     * @return array{
     *   included_seconds: int,
     *   excluded_seconds: int,
     *   neutral_seconds: int,
     *   by_date: array<string, array{included: int, excluded: int, neutral: int}>,
     *   snapshot: list<array<string, mixed>>,
     *   review_reasons: list<string>
     * }
     */
    private function aggregateAbsences(
        Employee $employee,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        Collection $dailyRows,
        array &$storeBreakdown,
    ): array {
        $versions = WorkforceSchedulePlanVersion::query()
            ->where('status', 'published')
            ->whereHas('plan', function ($q) use ($employee, $starts, $ends) {
                $q->where('company_id', $employee->company_id)
                    ->whereDate('period_start', '<=', $ends->toDateString())
                    ->whereDate('period_end', '>=', $starts->toDateString());
            })
            ->with('plan:id,store_id')
            ->get();

        $versionIds = $versions->pluck('id')->all();
        $storeByVersion = $versions->mapWithKeys(
            fn ($v) => [(int) $v->id => (int) ($v->plan?->store_id ?? 0)]
        );

        $absences = $versionIds === []
            ? collect()
            : WorkforceScheduleAbsence::query()
                ->with('type')
                ->where('employee_id', $employee->id)
                ->whereIn('plan_version_id', $versionIds)
                ->whereDate('starts_on', '<=', $ends->toDateString())
                ->whereDate('ends_on', '>=', $starts->toDateString())
                ->get();

        $workByDate = [];
        foreach ($dailyRows as $row) {
            $key = $row->work_date->toDateString();
            $workByDate[$key] = ($workByDate[$key] ?? 0) + (int) $row->computable_seconds + (int) $row->elapsed_seconds;
        }

        $included = 0;
        $excluded = 0;
        $neutral = 0;
        $byDate = [];
        $snapshot = [];
        $review = [];
        $seen = [];

        foreach ($absences as $absence) {
            // Evitar doble conteo si la misma ausencia aparece en varias versiones publicadas.
            $dedupe = implode(':', [
                $absence->employee_id,
                $absence->starts_on->toDateString(),
                $absence->ends_on->toDateString(),
                $absence->absence_type_id ?? '',
                $absence->coverage_mode,
                $absence->covered_minutes,
            ]);
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;

            $weeklyHours = (float) ($this->contracts->weeklyHoursFor($employee, $starts) ?? $employee->hours ?? 0);
            $dailyRef = $weeklyHours > 0 ? (int) round(($weeklyHours / 5) * 60) : 0;
            // No inventar 8h: si no hay referencia contractual, minutos = covered_minutes o 0.
            if ($dailyRef <= 0 && $absence->covered_minutes === null && $absence->coverage_mode !== 'custom') {
                $review[] = 'Ausencia sin minutos de cobertura determinables (sin jornada de referencia).';
                $minutes = 0;
            } else {
                $minutes = $this->coverage->absenceCoveredMinutes($absence, max(1, $dailyRef), $starts, $ends);
            }

            $rangeStart = CarbonImmutable::parse($absence->starts_on)->max($starts)->startOfDay();
            $rangeEnd = CarbonImmutable::parse($absence->ends_on)->min($ends)->startOfDay();
            $storeId = (int) ($storeByVersion[(int) $absence->plan_version_id] ?? 0);
            $assignmentOnStart = $this->contracts->resolveForEmployee($employee, $rangeStart);
            $flags = $absence->type?->effectiveFlags(
                (int) $employee->company_id,
                $absence->starts_on,
                $storeId > 0 ? $storeId : null,
                $assignmentOnStart?->contract_profile_id ? (int) $assignmentOnStart->contract_profile_id : null,
            ) ?? [];
            $group = $flags['counter_group'] ?? null;
            if (
                ($group === null || $group === '' || $group === 'neutral')
                && ! empty($flags['is_absence_block'])
                && empty($flags['is_justified'])
                && empty($flags['covers_scheduled_obligation'])
            ) {
                $group = 'excluded';
            } elseif (! empty($flags['covers_scheduled_obligation']) && $group !== 'excluded') {
                $group = 'included';
            } elseif ($group === null || $group === '') {
                $group = 'neutral';
            }

            $days = max(1, (int) $rangeStart->diffInDays($rangeEnd) + 1);
            $perDay = intdiv($minutes * 60, $days); // convert min→sec split
            $minutesSeconds = $minutes * 60;

            // Solape con fichaje: no contabilizar dos veces.
            $adjustedSeconds = $minutesSeconds;
            for ($d = $rangeStart; $d->lte($rangeEnd); $d = $d->addDay()) {
                $dateKey = $d->toDateString();
                $work = $workByDate[$dateKey] ?? 0;
                if ($work > 0 && $group === 'included') {
                    $dayShare = $perDay;
                    $reduce = min($dayShare, $work);
                    if ($reduce > 0) {
                        $adjustedSeconds -= $reduce;
                        $review[] = 'Cobertura de ausencia reducida el '.$dateKey.' por solape con fichaje.';
                    }
                }
            }
            $adjustedSeconds = max(0, $adjustedSeconds);

            match ($group) {
                'included' => $included += $adjustedSeconds,
                'excluded' => $excluded += $minutesSeconds,
                default => $neutral += $minutesSeconds,
            };

            for ($d = $rangeStart; $d->lte($rangeEnd); $d = $d->addDay()) {
                $dateKey = $d->toDateString();
                if (! isset($byDate[$dateKey])) {
                    $byDate[$dateKey] = ['included' => 0, 'excluded' => 0, 'neutral' => 0];
                }
                $share = intdiv($adjustedSeconds, $days);
                if ($group === 'included') {
                    $byDate[$dateKey]['included'] += $share;
                } elseif ($group === 'excluded') {
                    $byDate[$dateKey]['excluded'] += intdiv($minutesSeconds, $days);
                } else {
                    $byDate[$dateKey]['neutral'] += intdiv($minutesSeconds, $days);
                }
            }

            if ($storeId > 0) {
                if (! isset($storeBreakdown[$storeId])) {
                    $storeBreakdown[$storeId] = [
                        'store_id' => $storeId,
                        'planned_seconds' => 0,
                        'registered_seconds' => 0,
                        'validated_seconds' => 0,
                        'computable_seconds' => 0,
                        'absence_coverage_seconds' => 0,
                        'days' => 0,
                    ];
                }
                if ($group === 'included') {
                    $storeBreakdown[$storeId]['absence_coverage_seconds'] += $adjustedSeconds;
                }
            }

            $snapshot[] = [
                'absence_id' => $absence->id,
                'type_id' => $absence->absence_type_id ?? null,
                'type_name' => $absence->type?->name,
                'counter_group' => $group,
                'starts_on' => $absence->starts_on->toDateString(),
                'ends_on' => $absence->ends_on->toDateString(),
                'minutes' => $minutes,
                'seconds_applied' => $group === 'included' ? $adjustedSeconds : $minutesSeconds,
            ];
        }

        return [
            'included_seconds' => $included,
            'excluded_seconds' => $excluded,
            'neutral_seconds' => $neutral,
            'by_date' => $byDate,
            'snapshot' => $snapshot,
            'review_reasons' => array_values(array_unique($review)),
        ];
    }

    /**
     * @param  Collection<int, WorkforceDailyLaborResult>  $dailyRows
     * @param  array<string, array{included: int, excluded: int, neutral: int}>  $absenceByDate
     * @param  array<string, int>  $contractualByDate
     * @return list<array<string, mixed>>
     */
    private function buildWeeklyBreakdown(
        Employee $employee,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        Collection $dailyRows,
        array $absenceByDate,
        array $contractualByDate,
    ): array {
        $weeks = [];
        $rowsByDate = $dailyRows->groupBy(fn ($r) => $r->work_date->toDateString());

        for ($day = $starts; $day->lte($ends); $day = $day->addDay()) {
            $weekStart = $day->startOfWeek(CarbonImmutable::MONDAY);
            $key = $weekStart->toDateString();
            if (! isset($weeks[$key])) {
                $weeks[$key] = [
                    'week_start' => $key,
                    'week_end' => $weekStart->addDays(6)->toDateString(),
                    'in_period_start' => max($weekStart->toDateString(), $starts->toDateString()),
                    'in_period_end' => min($weekStart->addDays(6)->toDateString(), $ends->toDateString()),
                    'contractual_seconds' => 0,
                    'planned_seconds' => 0,
                    'registered_seconds' => 0,
                    'validated_seconds' => 0,
                    'computable_seconds' => 0,
                    'absence_coverage_seconds' => 0,
                    'days' => [],
                ];
            }

            $dateKey = $day->toDateString();
            $dayRows = $rowsByDate->get($dateKey, collect());
            $planned = (int) $dayRows->sum('planned_work_seconds');
            $registered = (int) $dayRows->sum('elapsed_seconds');
            $computable = (int) $dayRows->sum('computable_seconds');
            $absenceCov = (int) ($absenceByDate[$dateKey]['included'] ?? 0);
            $contractual = (int) ($contractualByDate[$dateKey] ?? 0);

            $weeks[$key]['contractual_seconds'] += $contractual;
            $weeks[$key]['planned_seconds'] += $planned;
            $weeks[$key]['registered_seconds'] += $registered;
            $weeks[$key]['computable_seconds'] += $computable;
            $weeks[$key]['absence_coverage_seconds'] += $absenceCov;
            $weeks[$key]['days'][] = [
                'date' => $dateKey,
                'contractual_seconds' => $contractual,
                'planned_seconds' => $planned,
                'registered_seconds' => $registered,
                'computable_seconds' => $computable,
                'absence_coverage_seconds' => $absenceCov,
                'daily_result_ids' => $dayRows->pluck('id')->all(),
            ];
        }

        return array_values($weeks);
    }

    /**
     * @param  list<string>  $reviewReasons
     */
    private function resolveBalanceStatus(
        bool $contractualResolved,
        int $pendingDays,
        int $ambiguousDays,
        array $reviewReasons,
        bool $empty,
    ): string {
        if (! $contractualResolved) {
            return MonthlyLaborBalanceStatus::NEEDS_REVIEW;
        }
        if ($ambiguousDays > 0) {
            return MonthlyLaborBalanceStatus::NEEDS_REVIEW;
        }
        if ($pendingDays > 0 || $empty) {
            return MonthlyLaborBalanceStatus::PROVISIONAL;
        }
        foreach ($reviewReasons as $reason) {
            if (str_contains(mb_strtolower($reason), 'pendiente de revisión')
                || str_contains(mb_strtolower($reason), 'solape')
                || str_contains(mb_strtolower($reason), 'ambigua')) {
                return MonthlyLaborBalanceStatus::NEEDS_REVIEW;
            }
        }

        return MonthlyLaborBalanceStatus::READY_TO_CLOSE;
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable, period_key: string, period_type: string}  $bounds
     */
    private function refreshEmployeeMonthAfterPublish(
        Employee $employee,
        CarbonImmutable $month,
        CarbonImmutable $weekStart,
        CarbonImmutable $weekEnd,
        ?User $actor,
    ): void {
        $bounds = $this->resolvePeriodBounds($month);
        $companyId = (int) $employee->company_id;
        $period = WorkforceLaborPeriod::query()
            ->where('company_id', $companyId)
            ->where('period_type', $bounds['period_type'])
            ->where('period_key', $bounds['period_key'])
            ->first();
        $current = $this->currentFor($companyId, (int) $employee->id, $bounds['period_key'], $bounds['period_type']);

        if (($period && $period->isClosed()) || ($current && $current->status === MonthlyLaborBalanceStatus::CLOSED)) {
            $this->noteClosedScheduleChange($employee, $bounds, $period, $current, $actor);

            return;
        }

        $from = $weekStart->greaterThan($bounds['starts_on']) ? $weekStart : $bounds['starts_on'];
        $until = $weekEnd->lessThan($bounds['ends_on']) ? $weekEnd : $bounds['ends_on'];
        $blocked = false;
        if ($from->lte($until)) {
            for ($day = $from; $day->lte($until); $day = $day->addDay()) {
                foreach ($this->storesToRefreshAfterPublish($companyId, (int) $employee->id, $day) as $storeId) {
                    try {
                        $this->daily->calculate($employee, $storeId, $day, $actor, false);
                    } catch (ValidationException) {
                        $blocked = true;
                    }
                }
            }
        }

        if ($blocked) {
            $this->markOutdatedForEmployeePeriod(
                $companyId,
                (int) $employee->id,
                $bounds['starts_on'],
                $actor,
                'schedule_publish_daily_locked',
            );

            return;
        }

        try {
            $this->calculate($employee, $bounds['starts_on'], $actor, false, false);
        } catch (ValidationException) {
            $this->noteClosedScheduleChange($employee, $bounds, $period, $current, $actor);
        }
    }

    /**
     * Días con resultado diario vigente o con un turno publicado que empieza ese día.
     * El turno nocturno se atribuye solo a su fecha de inicio.
     *
     * @return list<int>
     */
    private function storesToRefreshAfterPublish(int $companyId, int $employeeId, CarbonImmutable $day): array
    {
        $stores = [];
        $existing = WorkforceDailyLaborResult::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('is_current', true)
            ->whereDate('work_date', $day->toDateString())
            ->pluck('store_id');
        foreach ($existing as $storeId) {
            $stores[(int) $storeId] = true;
        }

        $publishedStores = DB::table('workforce_schedule_shift_slots as slots')
            ->join('workforce_schedule_shifts as shifts', 'shifts.id', '=', 'slots.schedule_shift_id')
            ->join('workforce_schedule_plan_versions as versions', 'versions.id', '=', 'shifts.plan_version_id')
            ->join('workforce_schedule_plans as plans', 'plans.id', '=', 'versions.plan_id')
            ->where('versions.status', 'published')
            ->where('plans.company_id', $companyId)
            ->where('shifts.employee_id', $employeeId)
            ->whereNull('shifts.deleted_at')
            ->where('slots.starts_at', '>=', $day->toDateString().' 00:00:00')
            ->where('slots.starts_at', '<', $day->addDay()->toDateString().' 00:00:00')
            ->pluck('shifts.store_id');
        foreach ($publishedStores as $storeId) {
            if ((int) $storeId > 0) {
                $stores[(int) $storeId] = true;
            }
        }

        return array_map('intval', array_keys($stores));
    }

    /**
     * @param  array{starts_on: CarbonImmutable, ends_on: CarbonImmutable, period_key: string, period_type: string}  $bounds
     */
    private function noteClosedScheduleChange(
        Employee $employee,
        array $bounds,
        ?WorkforceLaborPeriod $period,
        ?WorkforceMonthlyLaborBalance $current,
        ?User $actor,
    ): void {
        $subject = $current ?? $period;
        if (! $subject) {
            return;
        }

        WorkforceAuditLog::query()->create([
            'company_id' => (int) $employee->company_id,
            'actor_user_id' => $actor?->id,
            'action' => 'monthly_labor_balance.closed_schedule_unchanged',
            'subject_type' => $subject::class,
            'subject_id' => $subject->id,
            'before' => $current ? [
                'planned_seconds' => (int) $current->planned_seconds,
                'computable_seconds' => (int) $current->computable_seconds,
                'validated_seconds' => (int) $current->validated_seconds,
                'status' => $current->status,
            ] : null,
            'after' => [
                'period_key' => $bounds['period_key'],
                'reason' => 'schedule_published_on_closed_period',
            ],
        ]);
    }

    private function ensureDailyResults(
        Employee $employee,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        ?User $actor,
    ): void {
        $companyId = (int) $employee->company_id;
        $employeeId = (int) $employee->id;

        $hireStart = $employee->start_date
            ? CarbonImmutable::parse($employee->start_date, 'Europe/Madrid')->startOfDay()
            : null;
        $effectiveStart = $hireStart && $hireStart->gt($starts) ? $hireStart : $starts;
        $leaveEnd = $employee->end_date
            ? CarbonImmutable::parse($employee->end_date, 'Europe/Madrid')->startOfDay()
            : null;
        $effectiveEnd = $leaveEnd && $leaveEnd->lt($ends) ? $leaveEnd : $ends;
        if ($effectiveStart->gt($effectiveEnd)) {
            return;
        }

        for ($day = $effectiveStart; $day->lte($effectiveEnd); $day = $day->addDay()) {
            $storeIds = $this->storeIdsWithActivity($companyId, $employeeId, $day);
            foreach ($storeIds as $storeId) {
                $existing = $this->daily->currentFor($companyId, $storeId, $employeeId, $day);
                if ($existing) {
                    continue;
                }
                $this->daily->calculate($employee, $storeId, $day, $actor, false);
            }
        }
    }

    /**
     * @return list<int>
     */
    private function storeIdsWithActivity(int $companyId, int $employeeId, CarbonImmutable $day): array
    {
        $date = $day->toDateString();
        $ids = [];

        $fromWorkdays = DB::table('workforce_workdays')
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('opened_at', $date)
            ->pluck('store_id');
        foreach ($fromWorkdays as $id) {
            $ids[(int) $id] = true;
        }

        $fromValidations = WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date)
            ->pluck('store_id');
        foreach ($fromValidations as $id) {
            $ids[(int) $id] = true;
        }

        $fromExisting = WorkforceDailyLaborResult::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('is_current', true)
            ->whereDate('work_date', $date)
            ->pluck('store_id');
        foreach ($fromExisting as $id) {
            $ids[(int) $id] = true;
        }

        $versionIds = WorkforceSchedulePlanVersion::query()
            ->where('status', 'published')
            ->whereHas('plan', function ($q) use ($companyId, $date) {
                $q->where('company_id', $companyId)
                    ->whereDate('period_start', '<=', $date)
                    ->whereDate('period_end', '>=', $date);
            })
            ->with('plan:id,store_id')
            ->get();

        $dayStart = $day->startOfDay();
        $dayEnd = $day->endOfDay();
        foreach ($versionIds as $version) {
            $storeId = (int) ($version->plan?->store_id ?? 0);
            if ($storeId <= 0) {
                continue;
            }
            $shiftIds = DB::table('workforce_schedule_shifts')
                ->where('plan_version_id', $version->id)
                ->where('employee_id', $employeeId)
                ->pluck('id');
            $hasShift = $shiftIds->isNotEmpty() && DB::table('workforce_schedule_shift_slots')
                ->whereIn('schedule_shift_id', $shiftIds)
                ->where('starts_at', '<=', $dayEnd->toDateTimeString())
                ->where('ends_at', '>=', $dayStart->toDateTimeString())
                ->exists();
            $hasAbsence = WorkforceScheduleAbsence::query()
                ->where('plan_version_id', $version->id)
                ->where('employee_id', $employeeId)
                ->whereDate('starts_on', '<=', $date)
                ->whereDate('ends_on', '>=', $date)
                ->exists();
            if ($hasShift || $hasAbsence) {
                $ids[$storeId] = true;
            }
        }

        return array_values(array_map('intval', array_keys($ids)));
    }

    private function fingerprint(WorkforceMonthlyLaborBalance $row): string
    {
        $inputs = is_array($row->inputs_snapshot) ? $row->inputs_snapshot : [];
        $absenceSnap = is_array($row->absence_snapshot) ? $row->absence_snapshot : [];

        return $this->fingerprintFromAttributes([
            'contractual_seconds' => $row->contractual_seconds,
            'contractual_resolved' => (bool) $row->contractual_resolved,
            'planned_seconds' => (int) $row->planned_seconds,
            'registered_seconds' => (int) $row->registered_seconds,
            'validated_seconds' => (int) $row->validated_seconds,
            'computable_seconds' => (int) $row->computable_seconds,
            'absence_included_seconds' => (int) $row->absence_included_seconds,
            'absence_excluded_seconds' => (int) $row->absence_excluded_seconds,
            'absence_neutral_seconds' => (int) $row->absence_neutral_seconds,
            'absence_coverage_seconds' => (int) $row->absence_coverage_seconds,
            'diff_computable_vs_contractual_seconds' => $row->diff_computable_vs_contractual_seconds,
            'diff_planned_vs_contractual_seconds' => $row->diff_planned_vs_contractual_seconds,
            'diff_computable_vs_planned_seconds' => $row->diff_computable_vs_planned_seconds,
            'pending_days' => (int) $row->pending_days,
            'ambiguous_days' => (int) $row->ambiguous_days,
            'ready_days' => (int) $row->ready_days,
            'daily_result_ids' => array_values(array_map('intval', $row->daily_result_ids ?? [])),
            'review_reasons' => array_values($row->review_reasons ?? []),
            'status' => $row->status === MonthlyLaborBalanceStatus::OUTDATED
                ? null
                : $row->status,
            'store_ids' => array_values(array_map('intval', $row->store_ids ?? [])),
            'labor_policy_id' => $row->labor_policy_id,
            'labor_policy_version' => $row->labor_policy_version,
            'algorithm_version' => (int) ($row->algorithm_version ?? self::ALGORITHM_VERSION),
            'inputs_snapshot' => $inputs,
            'absence_snapshot' => $absenceSnap,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fingerprintFromAttributes(array $attributes): string
    {
        $inputs = is_array($attributes['inputs_snapshot'] ?? null) ? $attributes['inputs_snapshot'] : [];
        $absenceSnap = is_array($attributes['absence_snapshot'] ?? null) ? $attributes['absence_snapshot'] : [];
        $stable = [
            'contractual_seconds' => $attributes['contractual_seconds'] ?? null,
            'contractual_resolved' => (bool) ($attributes['contractual_resolved'] ?? false),
            'planned_seconds' => (int) ($attributes['planned_seconds'] ?? 0),
            'registered_seconds' => (int) ($attributes['registered_seconds'] ?? 0),
            'validated_seconds' => (int) ($attributes['validated_seconds'] ?? 0),
            'computable_seconds' => (int) ($attributes['computable_seconds'] ?? 0),
            'absence_included_seconds' => (int) ($attributes['absence_included_seconds'] ?? 0),
            'absence_excluded_seconds' => (int) ($attributes['absence_excluded_seconds'] ?? 0),
            'absence_neutral_seconds' => (int) ($attributes['absence_neutral_seconds'] ?? 0),
            'absence_coverage_seconds' => (int) ($attributes['absence_coverage_seconds'] ?? 0),
            'diff_computable_vs_contractual_seconds' => $attributes['diff_computable_vs_contractual_seconds'] ?? null,
            'diff_planned_vs_contractual_seconds' => $attributes['diff_planned_vs_contractual_seconds'] ?? null,
            'diff_computable_vs_planned_seconds' => $attributes['diff_computable_vs_planned_seconds'] ?? null,
            'pending_days' => (int) ($attributes['pending_days'] ?? 0),
            'ambiguous_days' => (int) ($attributes['ambiguous_days'] ?? 0),
            'ready_days' => (int) ($attributes['ready_days'] ?? 0),
            'daily_result_ids' => array_values(array_map('intval', $attributes['daily_result_ids'] ?? [])),
            'review_reasons' => array_values($attributes['review_reasons'] ?? []),
            'status' => $attributes['status'] ?? null,
            'store_ids' => array_values(array_map('intval', $attributes['store_ids'] ?? [])),
            'labor_policy_id' => $attributes['labor_policy_id'] ?? null,
            'labor_policy_version' => $attributes['labor_policy_version'] ?? null,
            'algorithm_version' => (int) ($attributes['algorithm_version']
                ?? data_get($inputs, 'algorithm_version', self::ALGORITHM_VERSION)),
            'balance_method' => (string) ($inputs['balance_method'] ?? ''),
            'effective_start' => (string) ($inputs['effective_start'] ?? ''),
            'effective_end' => (string) ($inputs['effective_end'] ?? ''),
            'policy_scope' => (string) ($inputs['policy_scope'] ?? ''),
            'contract_profile_id' => $inputs['contract_profile_id'] ?? null,
            'absence_fingerprint' => hash('sha256', json_encode($absenceSnap, JSON_THROW_ON_ERROR)),
        ];
        ksort($stable);

        return hash('sha256', json_encode($stable, JSON_THROW_ON_ERROR));
    }
}
