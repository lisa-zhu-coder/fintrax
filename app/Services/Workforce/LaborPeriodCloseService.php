<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\LaborPeriodStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cierre / reapertura de períodos laborales (Fase 4.4.3).
 * No autoriza horas extras ni genera liquidaciones.
 */
final class LaborPeriodCloseService
{
    public function __construct(
        private readonly MonthlyLaborBalanceService $balances,
        private readonly LaborPeriodBlockingIncidents $incidents,
    ) {
    }

    /**
     * @return array{
     *   format: string,
     *   title: string,
     *   employees: list<array{employee_id: int, name: string, url: ?string, balance_id: ?int, issues: list<string>}>,
     *   general: list<string>
     * }
     */
    public function blockingIncidents(WorkforceLaborPeriod $period): array
    {
        return $this->incidents->forPeriod($period);
    }

    /**
     * Lista plana legible (sin IDs) para compatibilidad / auditoría textual.
     *
     * @return list<string>
     */
    public function blockingReasons(WorkforceLaborPeriod $period): array
    {
        $grouped = $this->blockingIncidents($period);
        $flat = [];

        foreach ($grouped['employees'] as $emp) {
            foreach ($emp['issues'] as $issue) {
                $flat[] = $emp['name'].': '.$issue;
            }
        }
        foreach ($grouped['general'] as $g) {
            $flat[] = $g;
        }

        return array_values(array_unique($flat));
    }

    public function close(WorkforceLaborPeriod $period, User $actor): WorkforceLaborPeriod
    {
        if ($period->isClosed()) {
            throw ValidationException::withMessages([
                'period' => 'El período ya está cerrado.',
            ]);
        }

        return DB::transaction(function () use ($period, $actor) {
            $lockedPeriod = WorkforceLaborPeriod::query()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPeriod->isClosed()) {
                throw ValidationException::withMessages([
                    'period' => 'El período ya está cerrado.',
                ]);
            }

            $this->balances->refreshPeriodStatus($lockedPeriod);
            $lockedPeriod->refresh();

            $blocking = $this->blockingIncidents($lockedPeriod);
            if (! $this->incidents->isEmpty($blocking)) {
                $lockedPeriod->status = LaborPeriodStatus::PENDING_REVIEW;
                $lockedPeriod->blocking_reasons = $blocking;
                $lockedPeriod->save();

                throw ValidationException::withMessages([
                    'period' => 'No se puede cerrar el período por incidencias pendientes.',
                ]);
            }

            $balances = WorkforceMonthlyLaborBalance::query()
                ->where('labor_period_id', $lockedPeriod->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->get();

            $additionalHours = [];
            if (class_exists(AdditionalHourAuthorizationService::class)) {
                $additionalHours = app(AdditionalHourAuthorizationService::class)
                    ->freezeCasesForClosedPeriod($lockedPeriod);
            }

            $snapshot = [
                'closed_at' => now()->toIso8601String(),
                'closed_by' => $actor->id,
                'closure_version' => ((int) $lockedPeriod->closure_version) + 1,
                'balances' => $balances->map(fn ($b) => [
                    'id' => $b->id,
                    'uuid' => $b->uuid,
                    'employee_id' => $b->employee_id,
                    'calculation_version' => $b->calculation_version,
                    'contractual_seconds' => $b->contractual_seconds,
                    'computable_seconds' => $b->computable_seconds,
                    'absence_coverage_seconds' => $b->absence_coverage_seconds,
                    'diff_computable_vs_contractual_seconds' => $b->diff_computable_vs_contractual_seconds,
                    'status' => $b->status,
                ])->all(),
                'additional_hours' => $additionalHours,
            ];

            foreach ($balances as $balance) {
                $balance->status = MonthlyLaborBalanceStatus::CLOSED;
                $balance->save();
            }

            // Bloquear diarios del período (solo current).
            WorkforceDailyLaborResult::query()
                ->where('company_id', $lockedPeriod->company_id)
                ->where('is_current', true)
                ->whereDate('work_date', '>=', $lockedPeriod->starts_on->toDateString())
                ->whereDate('work_date', '<=', $lockedPeriod->ends_on->toDateString())
                ->update(['status' => DailyLaborResultStatus::LOCKED]);

            $before = $lockedPeriod->only(['status', 'closure_version', 'closed_at', 'closed_by']);

            $lockedPeriod->status = LaborPeriodStatus::CLOSED;
            $lockedPeriod->closure_version = ((int) $lockedPeriod->closure_version) + 1;
            $lockedPeriod->closed_at = now();
            $lockedPeriod->closed_by = $actor->id;
            $lockedPeriod->blocking_reasons = null;
            $lockedPeriod->snapshot = $snapshot;
            $lockedPeriod->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $lockedPeriod->company_id,
                'actor_user_id' => $actor->id,
                'action' => 'labor_period.closed',
                'subject_type' => WorkforceLaborPeriod::class,
                'subject_id' => $lockedPeriod->id,
                'before' => $before,
                'after' => [
                    'status' => $lockedPeriod->status,
                    'closure_version' => $lockedPeriod->closure_version,
                    'balances' => count($snapshot['balances']),
                    'additional_hours' => count($additionalHours),
                ],
            ]);

            return $lockedPeriod->fresh();
        });
    }

    public function reopen(WorkforceLaborPeriod $period, User $actor, string $reason): WorkforceLaborPeriod
    {
        if (! $period->isClosed()) {
            throw ValidationException::withMessages([
                'period' => 'Solo se pueden reabrir períodos cerrados.',
            ]);
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reopen_reason' => 'Indique el motivo de la reapertura.',
            ]);
        }

        return DB::transaction(function () use ($period, $actor, $reason) {
            $before = $period->only([
                'status', 'closure_version', 'closed_at', 'closed_by', 'snapshot',
            ]);

            WorkforceMonthlyLaborBalance::query()
                ->where('labor_period_id', $period->id)
                ->where('is_current', true)
                ->where('status', MonthlyLaborBalanceStatus::CLOSED)
                ->update(['status' => MonthlyLaborBalanceStatus::OUTDATED]);

            // Desbloquear diarios locked → outdated para forzar recálculo consciente.
            WorkforceDailyLaborResult::query()
                ->where('company_id', $period->company_id)
                ->where('is_current', true)
                ->whereDate('work_date', '>=', $period->starts_on->toDateString())
                ->whereDate('work_date', '<=', $period->ends_on->toDateString())
                ->where('status', DailyLaborResultStatus::LOCKED)
                ->update(['status' => DailyLaborResultStatus::OUTDATED]);

            if (class_exists(AdditionalHourDetectionService::class)) {
                app(AdditionalHourDetectionService::class)
                    ->markOutdatedForPeriod((int) $period->id, $actor, 'period_reopened');
            }

            $period->status = LaborPeriodStatus::REOPENED;
            $period->reopened_at = now();
            $period->reopened_by = $actor->id;
            $period->reopen_reason = $reason;
            $period->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $period->company_id,
                'actor_user_id' => $actor->id,
                'action' => 'labor_period.reopened',
                'subject_type' => WorkforceLaborPeriod::class,
                'subject_id' => $period->id,
                'before' => $before,
                'after' => [
                    'status' => $period->status,
                    'reopen_reason' => $reason,
                ],
            ]);

            return $period->fresh();
        });
    }

    public function ensureForMonth(int $companyId, CarbonImmutable|string $month): WorkforceLaborPeriod
    {
        return $this->balances->ensurePeriod($companyId, $month);
    }
}
