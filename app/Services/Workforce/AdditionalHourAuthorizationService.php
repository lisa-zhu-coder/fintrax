<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAdditionalHourCase;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAdditionalHourProposal;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceLaborPeriod;
use App\Models\WorkforceMonthlyLaborBalance;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\MonthlyLaborBalanceStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Decisiones humanas sobre horas adicionales (Fase 4.4.4).
 * No genera bolsa, overtime_records, gastos ni liquidaciones.
 */
final class AdditionalHourAuthorizationService
{
    public function startReview(
        WorkforceAdditionalHourCase $case,
        User $actor,
        string $reason,
        ?int $expectedLockVersion = null,
        ?string $idempotencyKey = null,
    ): WorkforceAdditionalHourDecision {
        return $this->decide(
            $case,
            $actor,
            AdditionalHourDecisionType::START_REVIEW,
            0,
            $reason,
            $expectedLockVersion,
            $idempotencyKey,
        );
    }

    public function authorize(
        WorkforceAdditionalHourCase $case,
        User $actor,
        int $authorizedSeconds,
        string $reason,
        bool $partial = false,
        ?int $expectedLockVersion = null,
        ?string $idempotencyKey = null,
    ): WorkforceAdditionalHourDecision {
        return $this->decide(
            $case,
            $actor,
            $partial
                ? AdditionalHourDecisionType::AUTHORIZE_PARTIAL
                : AdditionalHourDecisionType::AUTHORIZE,
            $authorizedSeconds,
            $reason,
            $expectedLockVersion,
            $idempotencyKey,
        );
    }

    public function reject(
        WorkforceAdditionalHourCase $case,
        User $actor,
        string $reason,
        ?int $expectedLockVersion = null,
        ?string $idempotencyKey = null,
    ): WorkforceAdditionalHourDecision {
        return $this->decide(
            $case,
            $actor,
            AdditionalHourDecisionType::REJECT,
            0,
            $reason,
            $expectedLockVersion,
            $idempotencyKey,
        );
    }

    private function decide(
        WorkforceAdditionalHourCase $case,
        User $actor,
        string $decisionType,
        int $authorizedSeconds,
        string $reason,
        ?int $expectedLockVersion,
        ?string $idempotencyKey,
    ): WorkforceAdditionalHourDecision {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'El motivo es obligatorio.',
            ]);
        }

        $requestHash = hash('sha256', json_encode([
            'case_id' => $case->id,
            'decision_type' => $decisionType,
            'authorized_seconds' => $authorizedSeconds,
            'reason' => $reason,
            'lock_version' => $expectedLockVersion,
        ], JSON_THROW_ON_ERROR));

        if ($idempotencyKey) {
            $existing = WorkforceAdditionalHourDecision::query()
                ->where('company_id', $case->company_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                if ($existing->request_hash !== $requestHash) {
                    throw new HttpException(409, 'La clave de idempotencia ya se usó con otra petición.');
                }

                return $existing;
            }
        }

        return DB::transaction(function () use (
            $case,
            $actor,
            $decisionType,
            $authorizedSeconds,
            $reason,
            $expectedLockVersion,
            $idempotencyKey,
            $requestHash,
        ) {
            $locked = WorkforceAdditionalHourCase::query()
                ->whereKey($case->id)
                ->lockForUpdate()
                ->firstOrFail();

            $period = WorkforceLaborPeriod::query()
                ->whereKey($locked->labor_period_id)
                ->lockForUpdate()
                ->first();

            if ($period && $period->isClosed()) {
                throw ValidationException::withMessages([
                    'period' => 'El período está cerrado. No se pueden autorizar ni rechazar horas adicionales.',
                ]);
            }

            if ($expectedLockVersion !== null && (int) $locked->lock_version !== (int) $expectedLockVersion) {
                throw new HttpException(409, 'El caso cambió desde que lo abrió. Recargue e inténtelo de nuevo.');
            }

            if (in_array($locked->status, [
                AdditionalHourCaseStatus::OUTDATED,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'La propuesta está desactualizada. Recalcule el balance y revise de nuevo.',
                ]);
            }

            $proposal = $locked->current_proposal_id
                ? WorkforceAdditionalHourProposal::query()
                    ->whereKey($locked->current_proposal_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if (! $proposal || ! $proposal->is_current) {
                throw ValidationException::withMessages([
                    'proposal' => 'No hay una propuesta vigente para decidir.',
                ]);
            }

            if ($proposal->status === AdditionalHourCaseStatus::OUTDATED) {
                throw ValidationException::withMessages([
                    'proposal' => 'La propuesta vigente está desactualizada.',
                ]);
            }

            $balance = WorkforceMonthlyLaborBalance::query()
                ->whereKey($proposal->monthly_labor_balance_id)
                ->lockForUpdate()
                ->first();

            if (! $balance || ! $balance->is_current) {
                throw ValidationException::withMessages([
                    'balance' => 'El balance de origen ya no es el actual.',
                ]);
            }

            if ($balance->status === MonthlyLaborBalanceStatus::OUTDATED) {
                throw ValidationException::withMessages([
                    'balance' => 'El balance está desactualizado. Recalcule antes de decidir.',
                ]);
            }

            $this->assertActorStoreScope($actor, array_map('intval', $proposal->store_ids ?? []));

            $candidate = (int) $proposal->candidate_seconds;
            $resultingStatus = $locked->status;
            $authorized = 0;

            if ($decisionType === AdditionalHourDecisionType::START_REVIEW) {
                if (! AdditionalHourCaseStatus::isDecisionable((string) $locked->status)
                    && $locked->status !== AdditionalHourCaseStatus::NONE) {
                    throw ValidationException::withMessages([
                        'status' => 'Este caso no admite iniciar revisión en su estado actual.',
                    ]);
                }
                $resultingStatus = AdditionalHourCaseStatus::IN_REVIEW;
                $authorized = (int) $locked->authorized_seconds;
            } elseif ($decisionType === AdditionalHourDecisionType::REJECT) {
                if ($candidate <= 0 && $locked->status === AdditionalHourCaseStatus::NONE) {
                    throw ValidationException::withMessages([
                        'status' => 'No hay diferencia candidata que rechazar.',
                    ]);
                }
                $resultingStatus = AdditionalHourCaseStatus::REJECTED;
                $authorized = 0;
            } elseif ($decisionType === AdditionalHourDecisionType::AUTHORIZE) {
                if ($candidate <= 0) {
                    throw ValidationException::withMessages([
                        'authorized_seconds' => 'No hay minutos candidatos disponibles.',
                    ]);
                }
                if ($authorizedSeconds !== $candidate) {
                    throw ValidationException::withMessages([
                        'authorized_seconds' => 'La autorización completa debe coincidir con los minutos candidatos ('.$candidate.' s).',
                    ]);
                }
                $authorized = $authorizedSeconds;
                $resultingStatus = AdditionalHourCaseStatus::AUTHORIZED;
            } elseif ($decisionType === AdditionalHourDecisionType::AUTHORIZE_PARTIAL) {
                if ($authorizedSeconds <= 0 || $authorizedSeconds >= $candidate) {
                    throw ValidationException::withMessages([
                        'authorized_seconds' => 'La autorización parcial debe ser mayor que 0 y menor que los minutos candidatos.',
                    ]);
                }
                $authorized = $authorizedSeconds;
                $resultingStatus = AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED;
            } else {
                throw ValidationException::withMessages([
                    'decision_type' => 'Tipo de decisión no soportado.',
                ]);
            }

            if (in_array($decisionType, [
                AdditionalHourDecisionType::AUTHORIZE,
                AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
                AdditionalHourDecisionType::REJECT,
            ], true) && in_array($locked->status, [
                AdditionalHourCaseStatus::AUTHORIZED,
                AdditionalHourCaseStatus::PARTIALLY_AUTHORIZED,
                AdditionalHourCaseStatus::REJECTED,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Este caso ya tiene una decisión. Recalcule si necesita una corrección auditada.',
                ]);
            }

            $decision = WorkforceAdditionalHourDecision::query()->create([
                'company_id' => $locked->company_id,
                'employee_id' => $locked->employee_id,
                'case_id' => $locked->id,
                'proposal_id' => $proposal->id,
                'labor_period_id' => $locked->labor_period_id,
                'decision_type' => $decisionType,
                'resulting_status' => $resultingStatus,
                'proposed_seconds' => $candidate,
                'authorized_seconds' => $authorized,
                'classification' => AdditionalHourClassification::PENDING,
                'reason' => $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'case_lock_version' => $locked->lock_version,
                'proposal_version' => $proposal->proposal_version,
                'source_fingerprint' => $proposal->source_fingerprint,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'snapshot' => [
                    'balance_id' => $balance->id,
                    'balance_version' => $balance->calculation_version,
                    'candidate_seconds' => $candidate,
                    'authorized_seconds' => $authorized,
                    'residual_seconds' => max(0, $candidate - $authorized),
                    'diff_seconds' => $proposal->diff_seconds,
                    'store_ids' => $proposal->store_ids,
                ],
            ]);

            if ($decisionType !== AdditionalHourDecisionType::START_REVIEW) {
                $proposal->status = $resultingStatus;
                $proposal->save();
            } else {
                $proposal->status = AdditionalHourCaseStatus::IN_REVIEW;
                $proposal->save();
            }

            $locked->status = $resultingStatus;
            $locked->authorized_seconds = $authorized;
            $locked->current_decision_id = $decision->id;
            $locked->decided_at = now();
            $locked->lock_version = ((int) $locked->lock_version) + 1;
            $locked->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $locked->company_id,
                'actor_user_id' => $actor->id,
                'action' => 'additional_hours.decision.'.$decisionType,
                'subject_type' => WorkforceAdditionalHourDecision::class,
                'subject_id' => $decision->id,
                'before' => [
                    'case_status' => $case->status,
                    'authorized_seconds' => $case->authorized_seconds,
                ],
                'after' => [
                    'decision_type' => $decisionType,
                    'resulting_status' => $resultingStatus,
                    'authorized_seconds' => $authorized,
                    'proposed_seconds' => $candidate,
                    'reason' => $reason,
                ],
            ]);

            return $decision->fresh(['decidedByUser', 'proposal']);
        });
    }

    /**
     * @param  list<int>  $storeIds
     */
    private function assertActorStoreScope(User $actor, array $storeIds): void
    {
        if (method_exists($actor, 'isSuperAdmin') && $actor->isSuperAdmin()) {
            return;
        }
        if (method_exists($actor, 'isAdmin') && $actor->isAdmin()) {
            return;
        }

        $required = collect($storeIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($required->isEmpty()) {
            return;
        }

        $allowed = collect(method_exists($actor, 'getAllowedStoreIds') ? $actor->getAllowedStoreIds() : [])
            ->map(fn ($id) => (int) $id);

        if (! $required->every(fn ($id) => $allowed->contains($id))) {
            throw new HttpException(403, 'No tiene acceso a todos los establecimientos implicados en este caso.');
        }
    }

    public function freezeCasesForClosedPeriod(WorkforceLaborPeriod $period): array
    {
        $cases = WorkforceAdditionalHourCase::query()
            ->where('labor_period_id', $period->id)
            ->with('currentProposal')
            ->get();

        $snapshot = [];
        foreach ($cases as $case) {
            $snapshot[] = [
                'case_id' => $case->id,
                'employee_id' => $case->employee_id,
                'status' => $case->status,
                'candidate_seconds' => $case->candidate_seconds,
                'authorized_seconds' => $case->authorized_seconds,
                'proposal_id' => $case->current_proposal_id,
                'decision_id' => $case->current_decision_id,
                'lock_version' => $case->lock_version,
            ];
        }

        return $snapshot;
    }
}
