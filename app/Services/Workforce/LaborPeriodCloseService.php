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

        $this->balances->refreshPeriodStatus($period);
        $period->refresh();

        $blocking = $this->blockingIncidents($period);
        if (! $this->incidents->isEmpty($blocking)) {
            $period->status = LaborPeriodStatus::PENDING_REVIEW;
            $period->blocking_reasons = $blocking;
            $period->save();

            throw ValidationException::withMessages([
                'period' => 'No se puede cerrar el período por incidencias pendientes.',
            ]);
        }

        return DB::transaction(function () use ($period, $actor) {
            $balances = WorkforceMonthlyLaborBalance::query()
                ->where('labor_period_id', $period->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->get();

            $snapshot = [
                'closed_at' => now()->toIso8601String(),
                'closed_by' => $actor->id,
                'closure_version' => ((int) $period->closure_version) + 1,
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
            ];

            foreach ($balances as $balance) {
                $balance->status = MonthlyLaborBalanceStatus::CLOSED;
                $balance->save();
            }

            // Bloquear diarios del período (solo current).
            WorkforceDailyLaborResult::query()
                ->where('company_id', $period->company_id)
                ->where('is_current', true)
                ->whereDate('work_date', '>=', $period->starts_on->toDateString())
                ->whereDate('work_date', '<=', $period->ends_on->toDateString())
                ->update(['status' => DailyLaborResultStatus::LOCKED]);

            $before = $period->only(['status', 'closure_version', 'closed_at', 'closed_by']);

            $period->status = LaborPeriodStatus::CLOSED;
            $period->closure_version = ((int) $period->closure_version) + 1;
            $period->closed_at = now();
            $period->closed_by = $actor->id;
            $period->blocking_reasons = null;
            $period->snapshot = $snapshot;
            $period->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $period->company_id,
                'actor_user_id' => $actor->id,
                'action' => 'labor_period.closed',
                'subject_type' => WorkforceLaborPeriod::class,
                'subject_id' => $period->id,
                'before' => $before,
                'after' => [
                    'status' => $period->status,
                    'closure_version' => $period->closure_version,
                    'balances' => count($snapshot['balances']),
                ],
            ]);

            return $period->fresh();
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
