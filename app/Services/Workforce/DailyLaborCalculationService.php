<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceWorkday;
use App\Models\WorkforceWorkdayValidation;
use App\Support\Workforce\WorkforceDateTime;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Motor de cálculo diario (Fase 4.4.2).
 *
 * - Fuente prioritaria: jornada efectiva + validación reconciliada (contexto).
 * - No convierte diferencias en extras/deudas.
 * - No descuenta pausas planificadas no acreditadas como no computables (D1).
 * - Comparaciones vs planificado y vs contractual son independientes (D2).
 * - Sin ÷5 silencioso: sin distribución diaria se difiere al período.
 */
final class DailyLaborCalculationService
{
    public const ALGORITHM_VERSION = 1;

    public function __construct(
        private readonly EffectiveWorkdayService $effective,
        private readonly ContractProfileService $contracts,
        private readonly LaborPolicyService $policies,
        private readonly WorkdayShiftMatchingService $matching,
    ) {
    }

    public function currentFor(
        int $companyId,
        int $storeId,
        int $employeeId,
        CarbonImmutable|string $workDate,
    ): ?WorkforceDailyLaborResult {
        $date = $this->normalizeDate($workDate);

        return WorkforceDailyLaborResult::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date->toDateString())
            ->where('is_current', true)
            ->first();
    }

    /**
     * Calcula o recalcula el resultado diario de forma idempotente.
     * Si el payload conceptual no cambia y ya hay current ready/provisional/needs_review,
     * se puede reutilizar; ante cambio de fuentes se marca outdated y se crea nueva fila.
     */
    public function calculate(
        Employee $employee,
        int $storeId,
        CarbonImmutable|string $workDate,
        ?User $actor = null,
        bool $force = false,
    ): WorkforceDailyLaborResult {
        $date = $this->normalizeDate($workDate);
        $companyId = (int) $employee->company_id;

        return DB::transaction(function () use ($employee, $storeId, $date, $actor, $force, $companyId) {
            $existing = WorkforceDailyLaborResult::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $date->toDateString())
                ->where('is_current', true)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status === DailyLaborResultStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'status' => 'El resultado está bloqueado por cierre de período.',
                ]);
            }

            $payload = $this->buildPayload($employee, $storeId, $date);

            if ($existing && ! $force && $this->payloadFingerprint($existing) === $this->fingerprintFromPayload($payload)) {
                return $existing;
            }

            // Si el current se marcó outdated (is_current=false) sin crear fila nueva,
            // no reiniciar en v1: hay que continuar desde el máximo existente.
            $maxVersion = (int) WorkforceDailyLaborResult::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $date->toDateString())
                ->max('calculation_version');
            $nextVersion = $maxVersion + 1;

            if ($existing) {
                $existing->is_current = false;
                $existing->status = DailyLaborResultStatus::OUTDATED;
                $existing->save();
            }

            $row = WorkforceDailyLaborResult::create(array_merge($payload['attributes'], [
                'company_id' => $companyId,
                'store_id' => $storeId,
                'employee_id' => (int) $employee->id,
                'work_date' => $date->toDateString(),
                'is_current' => true,
                'calculation_version' => $nextVersion,
                'algorithm_version' => self::ALGORITHM_VERSION,
                'calculated_at' => now(),
                'calculated_by' => $actor?->id,
                'supersedes_id' => $existing?->id,
            ]));

            WorkforceAuditLog::query()->create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'actor_user_id' => $actor?->id,
                'action' => 'daily_labor.calculated',
                'subject_type' => WorkforceDailyLaborResult::class,
                'subject_id' => $row->id,
                'before' => $existing?->only(['id', 'status', 'calculation_version', 'computable_seconds']),
                'after' => $row->only(['id', 'status', 'calculation_version', 'computable_seconds', 'review_reasons']),
            ]);

            // 4.4.3: invalidar balance mensual afectado (sin tocar períodos cerrados).
            app(MonthlyLaborBalanceService::class)->markOutdatedForEmployeePeriod(
                $companyId,
                (int) $employee->id,
                $date,
                $actor,
            );

            return $row->fresh();
        });
    }

    /**
     * Marca el resultado actual como desactualizado (p. ej. validación reabierta).
     */
    public function markOutdated(
        int $companyId,
        int $storeId,
        int $employeeId,
        CarbonImmutable|string $workDate,
        ?User $actor = null,
        ?string $reason = null,
    ): ?WorkforceDailyLaborResult {
        $date = $this->normalizeDate($workDate);

        return DB::transaction(function () use ($companyId, $storeId, $employeeId, $date, $actor, $reason) {
            $existing = WorkforceDailyLaborResult::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $date->toDateString())
                ->where('is_current', true)
                ->lockForUpdate()
                ->first();

            if (! $existing || $existing->status === DailyLaborResultStatus::LOCKED) {
                return $existing;
            }

            $before = $existing->only(['id', 'status', 'calculation_version']);
            $existing->is_current = false;
            $existing->status = DailyLaborResultStatus::OUTDATED;
            $reasons = is_array($existing->review_reasons) ? $existing->review_reasons : [];
            if ($reason) {
                $reasons[] = $reason;
                $existing->review_reasons = array_values(array_unique($reasons));
            }
            $existing->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'actor_user_id' => $actor?->id,
                'action' => 'daily_labor.outdated',
                'subject_type' => WorkforceDailyLaborResult::class,
                'subject_id' => $existing->id,
                'before' => $before,
                'after' => $existing->only(['id', 'status', 'calculation_version', 'review_reasons']),
            ]);

            app(MonthlyLaborBalanceService::class)->markOutdatedForEmployeePeriod(
                $companyId,
                $employeeId,
                $date,
                $actor,
            );

            return $existing;
        });
    }

    /**
     * @return array{attributes: array<string, mixed>, fingerprint: string}
     */
    private function buildPayload(Employee $employee, int $storeId, CarbonImmutable $date): array
    {
        $companyId = (int) $employee->company_id;
        $reviewReasons = [];
        $tz = WorkforceDateTime::DEFAULT_TZ;

        $assignment = $this->contracts->resolveForEmployee($employee, $date);
        $profileId = $assignment?->contract_profile_id;
        $weeklyHours = $this->contracts->weeklyHoursFor($employee, $date);
        $dailyHours = $this->contracts->dailyHoursFor($employee, $date);
        $contractualDailyDeferred = $dailyHours === null;
        $contractualWeeklySeconds = $weeklyHours !== null ? (int) round($weeklyHours * 3600) : null;
        $contractualDailySeconds = $dailyHours !== null ? (int) round($dailyHours * 3600) : null;

        $policyResolved = $this->policies->resolvedRules(
            $companyId,
            $storeId,
            $profileId ? (int) $profileId : null,
            $date->setTimezone('UTC')->startOfDay(),
        );
        $rules = $policyResolved['rules'];
        $policyPresent = $policyResolved['policy'] !== null;
        if (! $policyPresent) {
            $reviewReasons[] = 'Sin política laboral versionada aplicable; se usan valores por defecto.';
        }

        $planVersion = $this->matching->resolvePlanVersionForDate($companyId, $storeId, $date);
        $plannedSnapshot = $planVersion
            ? $this->matching->buildPlannedSnapshot($planVersion, (int) $employee->id, $storeId, $date->setTimezone($tz)->startOfDay())
            : [
                'plan_version_id' => null,
                'plan_version' => null,
                'plan_status' => 'none',
                'intervals' => [],
                'breaks' => [],
                'absences' => [],
            ];

        [$plannedWorkSeconds, $plannedBreakSeconds] = $this->plannedSecondsFromSnapshot($plannedSnapshot);

        $validation = WorkforceWorkdayValidation::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date->toDateString())
            ->first();

        $validationReconciled = $validation
            && ValidationStatus::isTerminalReconciled((string) $validation->status);

        if ($validation && (string) $validation->status === ValidationStatus::REOPENED) {
            $reviewReasons[] = 'La validación de la jornada está reabierta.';
        } elseif ($validation && ! $validationReconciled) {
            $reviewReasons[] = 'La jornada aún no está reconciliada; el cálculo es orientativo.';
        } elseif (! $validation) {
            $reviewReasons[] = 'Sin validación de jornada; se calcula desde fichajes efectivos y plan publicado.';
        }

        // Preferir workday enlazado a la validación; si no, buscar por fecha civil.
        $workday = null;
        if ($validation?->workday_id) {
            $workday = WorkforceWorkday::query()->with(['punchEvents', 'corrections'])->find($validation->workday_id);
        }
        if (! $workday) {
            $workday = $this->findWorkdayForDate($companyId, $storeId, (int) $employee->id, $date);
        }

        $elapsed = 0;
        $workIntervalSeconds = 0;
        $breakRegistered = 0;
        $hoursConsolidated = false;
        $intervalsSnapshot = [];
        $breaksSnapshot = [];
        $effectiveMeta = null;
        $manualWithoutPunches = $validationReconciled && $this->validationUsesManualHours($validation);

        if ($manualWithoutPunches) {
            // Horas validadas por el responsable; no se inventan fichajes.
            [$workIntervalSeconds, $breakRegistered, $intervalsSnapshot, $breaksSnapshot] = $this->secondsFromValidatedProposal($validation);
            $elapsed = $workIntervalSeconds + $breakRegistered;
            $hoursConsolidated = true;
            $effectiveMeta = [
                'hours_consolidated' => true,
                'source' => 'validated_manual',
                'manual_confirmation_without_punches' => true,
            ];
            $reviewReasons = array_values(array_filter(
                $reviewReasons,
                fn ($r) => ! str_contains((string) $r, 'aún no está reconciliada')
                    && ! str_contains((string) $r, 'Sin validación')
            ));
            $reviewReasons[] = 'Confirmación manual sin fichajes; cómputo desde horas validadas.';
            if ($workday) {
                $reviewReasons[] = 'Existen fichajes originales incompletos; no se usan para el cómputo (se conservan sin alterar).';
            }
        } elseif ($workday) {
            $resolved = $this->effective->resolve($workday);
            $effectiveMeta = [
                'hours_consolidated' => (bool) $resolved['hours_consolidated'],
                'sequence_valid' => (bool) $resolved['sequence_valid'],
                'sequence_error' => $resolved['sequence_error'],
                'pending_incidents' => $resolved['pending_incidents'],
            ];
            $summary = $resolved['effective_summary'];
            $elapsed = (int) ($summary['elapsed_seconds'] ?? 0);
            $workIntervalSeconds = (int) ($summary['worked_seconds'] ?? 0);
            $breakRegistered = (int) ($summary['break_seconds'] ?? 0);
            $hoursConsolidated = (bool) $resolved['hours_consolidated'];

            if (! $resolved['sequence_valid']) {
                $reviewReasons[] = 'Secuencia de fichajes efectiva inválida o ambigua.';
            }
            if (! empty($summary['is_incomplete'])) {
                $reviewReasons[] = 'Fichajes incompletos (jornada o descanso abierto).';
            }
            if (! empty($summary['has_pending_review'])) {
                $reviewReasons[] = 'Hay fichajes pendientes de revisión.';
            }
            if (! empty($summary['has_anomaly'])) {
                $reviewReasons[] = 'Hay anomalías de reloj en los fichajes.';
            }
            if (! empty($resolved['pending_corrections']) && $resolved['pending_corrections']->isNotEmpty()) {
                $reviewReasons[] = 'Hay correcciones pendientes de aprobación.';
            }

            $intervalsSnapshot = array_map(function (array $iv) {
                return [
                    'start' => $iv['start']?->toIso8601String(),
                    'end' => $iv['end']?->toIso8601String(),
                    'incomplete' => (bool) ($iv['incomplete'] ?? false),
                ];
            }, $summary['work_intervals'] ?? []);

            $breaksSnapshot = array_map(function (array $br) {
                return [
                    'start' => $br['start']?->toIso8601String(),
                    'end' => $br['end']?->toIso8601String(),
                    'classification' => 'unclassified',
                ];
            }, $summary['breaks'] ?? []);
        } else {
            $absencesOnly = ($plannedSnapshot['absences'] ?? []) !== []
                && ($plannedSnapshot['intervals'] ?? []) === [];
            if ($validationReconciled && $absencesOnly) {
                $hoursConsolidated = true;
                $reviewReasons[] = 'Día no laboral confirmado (ausencia/descanso); cómputo de trabajo = 0.';
            } else {
                $reviewReasons[] = 'Sin jornada de fichaje para esta fecha.';
            }
        }

        // D1 — descansos
        $autoDeduct = (bool) data_get($rules, 'breaks.auto_deduct_uncredited', false);
        $breakMode = (string) data_get($rules, 'breaks.mode', 'prepare_only');

        $breakNonComputable = 0;
        $breakComputable = 0;
        $breakUnclassified = $breakRegistered;

        if ($breakRegistered > 0 && $autoDeduct) {
            // Solo si la política lo exige explícitamente: tratar no clasificados como no computables.
            $breakNonComputable = $breakRegistered;
            $breakUnclassified = 0;
            foreach ($breaksSnapshot as &$br) {
                $br['classification'] = 'non_computable_by_policy';
            }
            unset($br);
        } elseif ($breakRegistered > 0 && $breakMode === 'prepare_only') {
            $reviewReasons[] = 'Descansos registrados sin clasificación verificada; no se descuentan del tiempo computable.';
        }

        // Tiempo computable: intervalos de trabajo + descansos no restados (computables/sin clasificar).
        // No se inventan descuentos de pausas planificadas no fichadas.
        $computable = $workIntervalSeconds + $breakComputable + $breakUnclassified;
        // Equivalente: elapsed − break_non_computable cuando elapsed ≈ work+breaks.
        if ($elapsed > 0 && $breakNonComputable > 0) {
            $computable = max(0, $elapsed - $breakNonComputable);
        } elseif ($elapsed > 0 && $breakRegistered === 0) {
            $computable = $workIntervalSeconds > 0 ? $workIntervalSeconds : $elapsed;
        }

        $plannedBreakNotClocked = max(0, $plannedBreakSeconds - $breakRegistered);
        if ($plannedBreakNotClocked > 0 && ! $autoDeduct) {
            // D1 explícito: no descontar.
            $reviewReasons[] = 'Hay descanso planificado no acreditado como no computable; no se descuenta automáticamente.';
        }

        $absences = $plannedSnapshot['absences'] ?? [];
        $hasAbsenceOverlap = $absences !== [] && ($elapsed > 0 || $workIntervalSeconds > 0);
        if ($hasAbsenceOverlap) {
            $reviewReasons[] = 'Coincide ausencia planificada con trabajo registrado; requiere revisión (cobertura 4.4.3).';
        } elseif ($absences !== [] && $workIntervalSeconds === 0 && $elapsed === 0) {
            // Solo ausencia: computable 0, sin inventar.
            $reviewReasons[] = 'Jornada cubierta por ausencia planificada; cómputo de trabajo = 0.';
        }

        $comparisons = [
            'vs_planned' => (bool) data_get($rules, 'comparisons.vs_planned', true),
            'vs_contractual' => (bool) data_get($rules, 'comparisons.vs_contractual', true),
        ];

        $diffVsPlanned = $comparisons['vs_planned']
            ? ($computable - $plannedWorkSeconds)
            : null;

        $diffVsContractual = null;
        $diffPlannedVsContractual = null;
        if ($comparisons['vs_contractual'] && ! $contractualDailyDeferred && $contractualDailySeconds !== null) {
            $diffVsContractual = $computable - $contractualDailySeconds;
            $diffPlannedVsContractual = $plannedWorkSeconds - $contractualDailySeconds;
        } elseif ($comparisons['vs_contractual'] && $contractualDailyDeferred) {
            $reviewReasons[] = 'Sin distribución contractual diaria; la comparación contractual se consolidará por período.';
        }

        $status = $this->resolveStatus(
            $reviewReasons,
            $hoursConsolidated,
            $validationReconciled,
            $workday !== null || $manualWithoutPunches,
            $hasAbsenceOverlap,
        );

        // Quitar duplicados manteniendo orden.
        $reviewReasons = array_values(array_unique($reviewReasons));

        $attributes = [
            'workday_id' => $workday?->id,
            'validation_id' => $validation?->id,
            'plan_version_id' => $plannedSnapshot['plan_version_id'] ?? $planVersion?->id,
            'labor_policy_id' => $policyResolved['policy_id'],
            'labor_policy_version' => $policyResolved['version'],
            'contract_assignment_id' => $assignment?->id,
            'contract_profile_id' => $profileId,
            'elapsed_seconds' => $elapsed,
            'work_interval_seconds' => $workIntervalSeconds,
            'break_registered_seconds' => $breakRegistered,
            'break_non_computable_seconds' => $breakNonComputable,
            'break_computable_seconds' => $breakComputable,
            'break_unclassified_seconds' => $breakUnclassified,
            'computable_seconds' => $computable,
            'planned_work_seconds' => $plannedWorkSeconds,
            'planned_break_seconds' => $plannedBreakSeconds,
            'contractual_daily_seconds' => $contractualDailySeconds,
            'contractual_weekly_seconds' => $contractualWeeklySeconds,
            'contractual_daily_deferred' => $contractualDailyDeferred,
            'diff_computable_vs_planned_seconds' => $diffVsPlanned,
            'diff_computable_vs_contractual_seconds' => $diffVsContractual,
            'diff_planned_vs_contractual_seconds' => $diffPlannedVsContractual,
            'status' => $status,
            'hours_consolidated' => $hoursConsolidated,
            'labor_policy_applied' => $policyPresent,
            'validation_reconciled' => $validationReconciled,
            'has_absence_overlap' => $hasAbsenceOverlap,
            'review_reasons' => $reviewReasons,
            'intervals_snapshot' => $intervalsSnapshot,
            'breaks_snapshot' => $breaksSnapshot,
            'absences_snapshot' => $absences,
            'inputs_snapshot' => [
                'policy_scope' => $policyResolved['scope'],
                'breaks_mode' => $breakMode,
                'auto_deduct_uncredited' => $autoDeduct,
                'plan_status' => $plannedSnapshot['plan_status'] ?? null,
                'effective' => $effectiveMeta,
                'weekly_hours' => $weeklyHours,
                'daily_hours' => $dailyHours,
            ],
            'comparison_flags' => $comparisons,
        ];

        return [
            'attributes' => $attributes,
            'fingerprint' => $this->fingerprintFromPayload(['attributes' => $attributes]),
        ];
    }

    /**
     * @param  list<string>  $reviewReasons
     */
    private function resolveStatus(
        array $reviewReasons,
        bool $hoursConsolidated,
        bool $validationReconciled,
        bool $hasWorkday,
        bool $hasAbsenceOverlap,
    ): string {
        $blocking = [
            'Secuencia de fichajes efectiva inválida o ambigua.',
            'Fichajes incompletos (jornada o descanso abierto).',
            'Hay fichajes pendientes de revisión.',
            'Hay anomalías de reloj en los fichajes.',
            'Hay correcciones pendientes de aprobación.',
            'Coincide ausencia planificada con trabajo registrado; requiere revisión (cobertura 4.4.3).',
            'La validación de la jornada está reabierta.',
        ];

        foreach ($blocking as $needle) {
            if (in_array($needle, $reviewReasons, true)) {
                return DailyLaborResultStatus::NEEDS_REVIEW;
            }
        }

        if ($hasAbsenceOverlap) {
            return DailyLaborResultStatus::NEEDS_REVIEW;
        }

        if (! $hasWorkday) {
            // Solo plan/ausencia/contrato: provisional informativo,
            // salvo confirmación manual reconciliada con horas validadas.
            if ($validationReconciled && $hoursConsolidated) {
                return DailyLaborResultStatus::READY;
            }

            return DailyLaborResultStatus::PROVISIONAL;
        }

        if (! $hoursConsolidated || ! $validationReconciled) {
            return DailyLaborResultStatus::PROVISIONAL;
        }

        // Motivos informativos (política por defecto, descanso no descontado, diferimiento contractual) → ready.
        return DailyLaborResultStatus::READY;
    }

    private function validationUsesManualHours(?WorkforceWorkdayValidation $validation): bool
    {
        if (! $validation) {
            return false;
        }
        $flags = $validation->incident_flags ?? [];

        return in_array('manual_confirmation_without_punches', $flags, true)
            || in_array('confirmed_non_working_day', $flags, true);
    }

    /**
     * @return array{0: int, 1: int, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>}
     */
    private function secondsFromValidatedProposal(WorkforceWorkdayValidation $validation): array
    {
        $tz = WorkforceDateTime::DEFAULT_TZ;
        $workSeconds = 0;
        $intervalsSnapshot = [];
        foreach ($validation->proposal_intervals ?? [] as $interval) {
            $start = WorkforceDateTime::proposalToUtc($interval['start'] ?? $interval['starts_at'] ?? null, $tz);
            $end = WorkforceDateTime::proposalToUtc($interval['end'] ?? $interval['ends_at'] ?? null, $tz);
            if (! $start || ! $end) {
                continue;
            }
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            $workSeconds += max(0, $end->getTimestamp() - $start->getTimestamp());
            $intervalsSnapshot[] = [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'incomplete' => false,
                'source' => 'validated_manual',
            ];
        }

        $breakSeconds = 0;
        $breaksSnapshot = [];
        foreach ($validation->proposal_breaks ?? [] as $break) {
            if (isset($break['minutes'])) {
                $mins = (int) $break['minutes'];
                $breakSeconds += $mins * 60;
                $breaksSnapshot[] = [
                    'start' => null,
                    'end' => null,
                    'minutes' => $mins,
                    'classification' => 'unclassified',
                    'source' => 'validated_manual',
                ];
                continue;
            }
            $bStart = WorkforceDateTime::proposalToUtc($break['start'] ?? null, $tz);
            $bEnd = WorkforceDateTime::proposalToUtc($break['end'] ?? null, $tz);
            if ($bStart && $bEnd && $bEnd->greaterThan($bStart)) {
                $breakSeconds += $bEnd->getTimestamp() - $bStart->getTimestamp();
                $breaksSnapshot[] = [
                    'start' => $bStart->toIso8601String(),
                    'end' => $bEnd->toIso8601String(),
                    'classification' => 'unclassified',
                    'source' => 'validated_manual',
                ];
            }
        }

        if ($workSeconds === 0 && (int) ($validation->duration_seconds ?? 0) > 0) {
            $workSeconds = (int) $validation->duration_seconds;
        }

        return [$workSeconds, $breakSeconds, $intervalsSnapshot, $breaksSnapshot];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{0: int, 1: int} planned work seconds, planned break seconds
     */
    private function plannedSecondsFromSnapshot(array $snapshot): array
    {
        $work = 0;
        foreach ($snapshot['intervals'] ?? [] as $interval) {
            $start = WorkforceDateTime::civil($interval['starts_at'] ?? null);
            $end = WorkforceDateTime::civil($interval['ends_at'] ?? null);
            if ($start && $end && $end->greaterThan($start)) {
                $work += $end->getTimestamp() - $start->getTimestamp();
            }
        }

        $breakMinutes = 0;
        foreach ($snapshot['breaks'] ?? [] as $break) {
            $breakMinutes += (int) ($break['planned_break_minutes'] ?? 0);
        }
        $breakSeconds = $breakMinutes * 60;
        // plannedMinutes() = slots − break; reflejar trabajo planificado neto.
        $plannedWork = max(0, $work - $breakSeconds);

        return [$plannedWork, $breakSeconds];
    }

    private function findWorkdayForDate(
        int $companyId,
        int $storeId,
        int $employeeId,
        CarbonImmutable $date,
    ): ?WorkforceWorkday {
        $tz = WorkforceDateTime::DEFAULT_TZ;
        $dayStart = $date->setTimezone($tz)->startOfDay();
        $dayEnd = $dayStart->addDay()->addHours(12); // margen nocturno

        return WorkforceWorkday::query()
            ->with(['punchEvents', 'corrections'])
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('employee_id', $employeeId)
            ->where('opened_at', '>=', $dayStart->setTimezone('UTC'))
            ->where('opened_at', '<', $dayEnd->setTimezone('UTC'))
            ->orderBy('opened_at')
            ->first();
    }

    private function normalizeDate(CarbonImmutable|string $workDate): CarbonImmutable
    {
        if ($workDate instanceof CarbonImmutable) {
            return $workDate->setTimezone(WorkforceDateTime::DEFAULT_TZ)->startOfDay();
        }

        return CarbonImmutable::parse($workDate, WorkforceDateTime::DEFAULT_TZ)->startOfDay();
    }

    private function payloadFingerprint(WorkforceDailyLaborResult $row): string
    {
        return $this->fingerprintFromPayload([
            'attributes' => [
                'workday_id' => $row->workday_id,
                'validation_id' => $row->validation_id,
                'plan_version_id' => $row->plan_version_id,
                'labor_policy_id' => $row->labor_policy_id,
                'labor_policy_version' => $row->labor_policy_version,
                'contract_assignment_id' => $row->contract_assignment_id,
                'elapsed_seconds' => $row->elapsed_seconds,
                'work_interval_seconds' => $row->work_interval_seconds,
                'break_registered_seconds' => $row->break_registered_seconds,
                'break_non_computable_seconds' => $row->break_non_computable_seconds,
                'computable_seconds' => $row->computable_seconds,
                'planned_work_seconds' => $row->planned_work_seconds,
                'contractual_daily_seconds' => $row->contractual_daily_seconds,
                'contractual_weekly_seconds' => $row->contractual_weekly_seconds,
                'status' => $row->status === DailyLaborResultStatus::OUTDATED ? null : $row->status,
                'hours_consolidated' => $row->hours_consolidated,
                'validation_reconciled' => $row->validation_reconciled,
                'review_reasons' => $row->review_reasons,
            ],
        ]);
    }

    /**
     * @param  array{attributes: array<string, mixed>}  $payload
     */
    private function fingerprintFromPayload(array $payload): string
    {
        $attrs = $payload['attributes'];
        $slice = [
            'workday_id' => $attrs['workday_id'] ?? null,
            'validation_id' => $attrs['validation_id'] ?? null,
            'plan_version_id' => $attrs['plan_version_id'] ?? null,
            'labor_policy_id' => $attrs['labor_policy_id'] ?? null,
            'labor_policy_version' => $attrs['labor_policy_version'] ?? null,
            'contract_assignment_id' => $attrs['contract_assignment_id'] ?? null,
            'elapsed_seconds' => $attrs['elapsed_seconds'] ?? 0,
            'work_interval_seconds' => $attrs['work_interval_seconds'] ?? 0,
            'break_registered_seconds' => $attrs['break_registered_seconds'] ?? 0,
            'break_non_computable_seconds' => $attrs['break_non_computable_seconds'] ?? 0,
            'computable_seconds' => $attrs['computable_seconds'] ?? 0,
            'planned_work_seconds' => $attrs['planned_work_seconds'] ?? 0,
            'contractual_daily_seconds' => $attrs['contractual_daily_seconds'] ?? null,
            'contractual_weekly_seconds' => $attrs['contractual_weekly_seconds'] ?? null,
            'hours_consolidated' => (bool) ($attrs['hours_consolidated'] ?? false),
            'validation_reconciled' => (bool) ($attrs['validation_reconciled'] ?? false),
            'review_reasons' => $attrs['review_reasons'] ?? [],
        ];

        return hash('sha256', json_encode($slice, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
