<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceAdditionalHourSource;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceDailyLaborResult;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\DailyLaborResultStatus;
use App\Workforce\MonthlyLaborBalanceStatus;
use Illuminate\Support\Facades\DB;

/**
 * Detección automática de diferencias candidatas (Fase 4.4.4).
 * No autoriza, no escribe overtime/bolsa/nóminas/gastos.
 */
final class AdditionalHourDetectionService
{
    public const ALGORITHM_VERSION = 1;

    public const BASIS = 'computable_after_absence_coverage';

    /**
     * Detecta o actualiza la propuesta actual a partir de un balance mensual.
     */
    public function syncFromBalance(
        WorkforceMonthlyLaborBalance $balance,
        ?User $actor = null,
        bool $force = false,
    ): WorkforceAdditionalHourCase {
        if (! $balance->is_current) {
            $current = WorkforceMonthlyLaborBalance::query()
                ->where('company_id', $balance->company_id)
                ->where('employee_id', $balance->employee_id)
                ->where('period_type', $balance->period_type)
                ->where('period_key', $balance->period_key)
                ->where('is_current', true)
                ->first();
            if ($current) {
                $balance = $current;
            }
        }

        return DB::transaction(function () use ($balance, $actor, $force) {
            $case = WorkforceAdditionalHourCase::query()
                ->where('company_id', $balance->company_id)
                ->where('employee_id', $balance->employee_id)
                ->where('period_type', $balance->period_type)
                ->where('period_key', $balance->period_key)
                ->lockForUpdate()
                ->first();

            if (! $case) {
                $case = new WorkforceAdditionalHourCase([
                    'company_id' => $balance->company_id,
                    'employee_id' => $balance->employee_id,
                    'labor_period_id' => $balance->labor_period_id,
                    'period_type' => $balance->period_type,
                    'period_key' => $balance->period_key,
                    'status' => AdditionalHourCaseStatus::NONE,
                    'lock_version' => 1,
                ]);
                $case->save();
            }

            $payload = $this->buildProposalPayload($balance);
            $existing = $case->current_proposal_id
                ? WorkforceAdditionalHourProposal::query()
                    ->where('id', $case->current_proposal_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if (
                $existing
                && $existing->is_current
                && ! $force
                && $existing->source_fingerprint === $payload['fingerprint']
                && ! in_array($case->status, [
                    AdditionalHourCaseStatus::AUTHORIZED,
                    AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                    AdditionalHourCaseStatus::REJECTED,
                ], true)
            ) {
                return $case->fresh(['currentProposal', 'employee']);
            }

            // No mutar decisiones humanas: versionar propuesta y marcar caso.
            if ($existing && $existing->is_current) {
                $existing->is_current = false;
                if (! in_array($existing->status, [
                    AdditionalHourCaseStatus::AUTHORIZED,
                    AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                    AdditionalHourCaseStatus::REJECTED,
                ], true)) {
                    $existing->status = AdditionalHourCaseStatus::OUTDATED;
                }
                $existing->save();
            }

            $nextVersion = $existing ? ((int) $existing->proposal_version + 1) : 1;
            $status = $payload['status'];

            $proposal = new WorkforceAdditionalHourProposal(array_merge($payload['attributes'], [
                'company_id' => $balance->company_id,
                'employee_id' => $balance->employee_id,
                'case_id' => $case->id,
                'labor_period_id' => $balance->labor_period_id,
                'monthly_labor_balance_id' => $balance->id,
                'balance_calculation_version' => $balance->calculation_version,
                'period_type' => $balance->period_type,
                'period_key' => $balance->period_key,
                'proposal_version' => $nextVersion,
                'is_current' => true,
                'status' => $status,
                'classification' => AdditionalHourClassification::PENDING,
                'basis' => self::BASIS,
                'source_fingerprint' => $payload['fingerprint'],
                'supersedes_id' => $existing?->id,
                'detected_by' => $actor?->id,
                'detected_at' => now(),
            ]));
            $proposal->save();

            foreach ($payload['sources'] as $source) {
                WorkforceAdditionalHourSource::query()->create(array_merge($source, [
                    'proposal_id' => $proposal->id,
                    'company_id' => $balance->company_id,
                    'employee_id' => $balance->employee_id,
                ]));
            }

            $hadDecision = in_array($case->status, [
                AdditionalHourCaseStatus::AUTHORIZED,
                AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                AdditionalHourCaseStatus::REJECTED,
            ], true);

            $case->current_proposal_id = $proposal->id;
            $case->labor_period_id = $balance->labor_period_id;
            $case->candidate_seconds = (int) $proposal->candidate_seconds;
            $case->diff_seconds = $proposal->diff_seconds;
            $case->store_ids = $proposal->store_ids;
            $case->detected_at = now();
            $case->status = $hadDecision && $status !== AdditionalHourCaseStatus::NONE
                ? AdditionalHourCaseStatus::OUTDATED
                : $status;
            if ($hadDecision && $status !== AdditionalHourCaseStatus::NONE) {
                // La decisión histórica permanece; hay que revisar de nuevo.
                $case->current_decision_id = $case->current_decision_id;
            } elseif ($status === AdditionalHourCaseStatus::NONE) {
                $case->authorized_seconds = 0;
                $case->current_decision_id = null;
                $case->decided_at = null;
            }
            $case->lock_version = ((int) $case->lock_version) + 1;
            $case->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $balance->company_id,
                'actor_user_id' => $actor?->id,
                'action' => $existing ? 'additional_hours.proposal_refreshed' : 'additional_hours.proposal_detected',
                'subject_type' => WorkforceAdditionalHourProposal::class,
                'subject_id' => $proposal->id,
                'before' => $existing ? [
                    'id' => $existing->id,
                    'proposal_version' => $existing->proposal_version,
                    'candidate_seconds' => $existing->candidate_seconds,
                    'status' => $existing->status,
                ] : null,
                'after' => [
                    'id' => $proposal->id,
                    'case_id' => $case->id,
                    'candidate_seconds' => $proposal->candidate_seconds,
                    'diff_seconds' => $proposal->diff_seconds,
                    'status' => $proposal->status,
                ],
            ]);

            return $case->fresh(['currentProposal.sources', 'employee', 'currentDecision']);
        });
    }

    public function markOutdatedForBalance(
        WorkforceMonthlyLaborBalance $balance,
        ?User $actor = null,
        string $reason = 'balance_outdated',
    ): void {
        $case = WorkforceAdditionalHourCase::query()
            ->where('company_id', $balance->company_id)
            ->where('employee_id', $balance->employee_id)
            ->where('period_type', $balance->period_type)
            ->where('period_key', $balance->period_key)
            ->first();

        if (! $case) {
            return;
        }

        $period = $case->period;
        if ($period && $period->isClosed()) {
            return;
        }

        DB::transaction(function () use ($case, $actor, $reason) {
            $locked = WorkforceAdditionalHourCase::query()->whereKey($case->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $proposal = $locked->current_proposal_id
                ? WorkforceAdditionalHourProposal::query()
                    ->whereKey($locked->current_proposal_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if ($proposal && $proposal->is_current
                && ! in_array($proposal->status, [
                    AdditionalHourCaseStatus::AUTHORIZED,
                    AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                    AdditionalHourCaseStatus::REJECTED,
                ], true)
            ) {
                $proposal->status = AdditionalHourCaseStatus::OUTDATED;
                $proposal->save();
            }

            if ($locked->status !== AdditionalHourCaseStatus::NONE) {
                $before = $locked->status;
                $locked->status = AdditionalHourCaseStatus::OUTDATED;
                $locked->lock_version = ((int) $locked->lock_version) + 1;
                $locked->save();

                WorkforceAuditLog::query()->create([
                    'company_id' => $locked->company_id,
                    'actor_user_id' => $actor?->id,
                    'action' => 'additional_hours.marked_outdated',
                    'subject_type' => WorkforceAdditionalHourCase::class,
                    'subject_id' => $locked->id,
                    'before' => ['status' => $before],
                    'after' => ['status' => $locked->status, 'reason' => $reason],
                ]);
            }
        });
    }

    public function markOutdatedForPeriod(int $laborPeriodId, ?User $actor = null, string $reason = 'period_reopened'): void
    {
        $cases = WorkforceAdditionalHourCase::query()
            ->where('labor_period_id', $laborPeriodId)
            ->get();

        foreach ($cases as $case) {
            DB::transaction(function () use ($case, $actor, $reason) {
                $locked = WorkforceAdditionalHourCase::query()->whereKey($case->id)->lockForUpdate()->first();
                if (! $locked) {
                    return;
                }

                $proposal = $locked->current_proposal_id
                    ? WorkforceAdditionalHourProposal::query()->whereKey($locked->current_proposal_id)->lockForUpdate()->first()
                    : null;
                if ($proposal && $proposal->is_current) {
                    $proposal->is_current = false;
                    $proposal->status = AdditionalHourCaseStatus::OUTDATED;
                    $proposal->save();
                }

                $before = $locked->only(['status', 'current_proposal_id', 'lock_version']);
                $locked->status = AdditionalHourCaseStatus::OUTDATED;
                $locked->current_proposal_id = null;
                $locked->lock_version = ((int) $locked->lock_version) + 1;
                $locked->save();

                WorkforceAuditLog::query()->create([
                    'company_id' => $locked->company_id,
                    'actor_user_id' => $actor?->id,
                    'action' => 'additional_hours.period_invalidated',
                    'subject_type' => WorkforceAdditionalHourCase::class,
                    'subject_id' => $locked->id,
                    'before' => $before,
                    'after' => ['status' => $locked->status, 'reason' => $reason],
                ]);
            });
        }
    }

    /**
     * @return array{
     *   attributes: array<string, mixed>,
     *   sources: list<array<string, mixed>>,
     *   fingerprint: string,
     *   status: string
     * }
     */
    private function buildProposalPayload(WorkforceMonthlyLaborBalance $balance): array
    {
        $contractual = (int) ($balance->contractual_seconds ?? 0);
        $computable = (int) $balance->computable_seconds;
        $absence = (int) $balance->absence_coverage_seconds;
        $diff = $balance->diff_computable_vs_contractual_seconds;
        if ($diff === null && $balance->contractual_resolved) {
            $diff = ($computable + $absence) - $contractual;
        }

        $candidate = 0;
        if ($balance->contractual_resolved && $diff !== null) {
            // candidate = min(W, max(0, W + A - C))
            $candidate = min($computable, max(0, (int) $diff));
        }

        $ambiguous = (int) $balance->ambiguous_days > 0
            || (int) $balance->pending_days > 0
            || in_array($balance->status, [
                MonthlyLaborBalanceStatus::PROVISIONAL,
                MonthlyLaborBalanceStatus::NEEDS_REVIEW,
                MonthlyLaborBalanceStatus::OUTDATED,
                MonthlyLaborBalanceStatus::OPEN,
            ], true)
            || ! $balance->contractual_resolved;

        $attributionReliable = ! $ambiguous;
        $reviewReasons = array_values($balance->review_reasons ?? []);

        if ($ambiguous) {
            $candidate = 0;
            $reviewReasons[] = 'No se generan minutos autorizables: el balance no está listo o contiene jornadas provisionales/ambiguas.';
            $attributionReliable = false;
        }

        if ($diff !== null && $diff > 0 && $candidate === 0 && ! $ambiguous) {
            $reviewReasons[] = 'La diferencia positiva no se atribuyó a minutos autorizables de forma fiable.';
            $attributionReliable = false;
        }

        $status = AdditionalHourCaseStatus::NONE;
        if ($candidate > 0) {
            $status = AdditionalHourCaseStatus::PENDING_REVIEW;
        } elseif ($diff !== null && $diff != 0) {
            // Diferencia informativa (negativa o sin candidato): visible pero sin autorización.
            $status = AdditionalHourCaseStatus::NONE;
        } elseif ($ambiguous && $diff !== null && $diff > 0) {
            $status = AdditionalHourCaseStatus::PENDING_REVIEW;
        }

        $sources = $this->buildSources($balance, $candidate, $attributionReliable);

        $attributes = [
            'contractual_seconds' => $contractual,
            'computable_seconds' => $computable,
            'absence_coverage_seconds' => $absence,
            'diff_seconds' => $diff,
            'candidate_seconds' => $candidate,
            'store_ids' => array_values(array_map('intval', $balance->store_ids ?? [])),
            'store_breakdown' => array_values($balance->store_breakdown ?? []),
            'inputs_snapshot' => [
                'balance_id' => $balance->id,
                'balance_status' => $balance->status,
                'calculation_version' => $balance->calculation_version,
                'algorithm_version' => self::ALGORITHM_VERSION,
                'basis' => self::BASIS,
            ],
            'absence_snapshot' => $balance->absence_snapshot ?? [],
            'review_reasons' => array_values(array_unique($reviewReasons)),
            'attribution_reliable' => $attributionReliable,
        ];

        return [
            'attributes' => $attributes,
            'sources' => $sources,
            'fingerprint' => $this->fingerprint($attributes, $balance),
            'status' => $status,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildSources(
        WorkforceMonthlyLaborBalance $balance,
        int $candidateSeconds,
        bool $attributionReliable,
    ): array {
        $ids = array_values(array_map('intval', $balance->daily_result_ids ?? []));
        if ($ids === []) {
            return [];
        }

        $rows = WorkforceDailyLaborResult::query()
            ->whereIn('id', $ids)
            ->orderBy('work_date')
            ->orderBy('store_id')
            ->get();

        $sources = [];
        $positivePool = [];
        foreach ($rows as $row) {
            if (in_array($row->status, [
                DailyLaborResultStatus::PROVISIONAL,
                DailyLaborResultStatus::NEEDS_REVIEW,
            ], true) || ! $row->validation_reconciled) {
                // Evidencia explicativa, sin contribución autorizable.
                $sources[] = [
                    'store_id' => $row->store_id,
                    'daily_labor_result_id' => $row->id,
                    'work_date' => $row->work_date->toDateString(),
                    'computable_seconds' => (int) $row->computable_seconds,
                    'planned_seconds' => (int) $row->planned_work_seconds,
                    'contractual_seconds' => (int) ($row->contractual_daily_seconds ?? 0),
                    'absence_coverage_seconds' => 0,
                    'contribution_seconds' => null,
                    'daily_status' => $row->status,
                    'evidence_snapshot' => [
                        'note' => 'Jornada no confirmada o ambigua: solo evidencia.',
                    ],
                ];

                continue;
            }

            $dayDiff = (int) $row->computable_seconds - (int) ($row->contractual_daily_seconds ?? 0);
            $positivePool[] = [
                'row' => $row,
                'day_diff' => max(0, $dayDiff),
            ];
        }

        if (! $attributionReliable || $candidateSeconds <= 0) {
            foreach ($positivePool as $item) {
                $row = $item['row'];
                $sources[] = [
                    'store_id' => $row->store_id,
                    'daily_labor_result_id' => $row->id,
                    'work_date' => $row->work_date->toDateString(),
                    'computable_seconds' => (int) $row->computable_seconds,
                    'planned_seconds' => (int) $row->planned_work_seconds,
                    'contractual_seconds' => (int) ($row->contractual_daily_seconds ?? 0),
                    'absence_coverage_seconds' => 0,
                    'contribution_seconds' => null,
                    'daily_status' => $row->status,
                    'evidence_snapshot' => [
                        'note' => 'Evidencia diaria sin distribución autorizable.',
                    ],
                ];
            }

            return $sources;
        }

        $totalPositive = array_sum(array_column($positivePool, 'day_diff'));
        $remaining = $candidateSeconds;
        foreach ($positivePool as $index => $item) {
            $row = $item['row'];
            $share = 0;
            if ($totalPositive > 0) {
                if ($index === count($positivePool) - 1) {
                    $share = $remaining;
                } else {
                    $share = (int) floor($candidateSeconds * ($item['day_diff'] / $totalPositive));
                    $share = min($share, $remaining, $item['day_diff']);
                    $remaining -= $share;
                }
            }
            $sources[] = [
                'store_id' => $row->store_id,
                'daily_labor_result_id' => $row->id,
                'work_date' => $row->work_date->toDateString(),
                'computable_seconds' => (int) $row->computable_seconds,
                'planned_seconds' => (int) $row->planned_work_seconds,
                'contractual_seconds' => (int) ($row->contractual_daily_seconds ?? 0),
                'absence_coverage_seconds' => 0,
                'contribution_seconds' => $share,
                'daily_status' => $row->status,
                'evidence_snapshot' => [
                    'note' => 'Evidencia explicativa del total mensual; no es unidad autorizable.',
                ],
            ];
        }

        return $sources;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fingerprint(array $attributes, WorkforceMonthlyLaborBalance $balance): string
    {
        $stable = [
            'balance_id' => $balance->id,
            'balance_version' => $balance->calculation_version,
            'contractual_seconds' => (int) ($attributes['contractual_seconds'] ?? 0),
            'computable_seconds' => (int) ($attributes['computable_seconds'] ?? 0),
            'absence_coverage_seconds' => (int) ($attributes['absence_coverage_seconds'] ?? 0),
            'diff_seconds' => $attributes['diff_seconds'] ?? null,
            'candidate_seconds' => (int) ($attributes['candidate_seconds'] ?? 0),
            'store_ids' => array_values(array_map('intval', $attributes['store_ids'] ?? [])),
            'daily_result_ids' => array_values(array_map('intval', $balance->daily_result_ids ?? [])),
            'attribution_reliable' => (bool) ($attributes['attribution_reliable'] ?? false),
            'algorithm_version' => self::ALGORITHM_VERSION,
        ];
        ksort($stable);

        return hash('sha256', json_encode($stable, JSON_THROW_ON_ERROR));
    }
}
