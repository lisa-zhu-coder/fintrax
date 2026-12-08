<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\Scopes\BelongsToCompanyScope;
use App\Models\User;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceHourBankAccount;
use App\Models\WorkforceHourBankMovement;
use App\Models\WorkforceHourBankReservation;
use App\Models\WorkforceHourSettlement;
use App\Models\WorkforceLaborPeriod;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use App\Workforce\HourBankAccountStatus;
use App\Workforce\HourBankDirection;
use App\Workforce\HourBankMovementType;
use App\Workforce\HourBankReservationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Bolsa de horas — ledger inmutable.
 * El pago económico lo registra HourSettlementService; aquí solo se anota el débito.
 */
final class HourBankService
{
    public function __construct(
        private readonly AdditionalHourClassificationService $classification,
    ) {}

    public function ensureAccount(int $companyId, int $employeeId): WorkforceHourBankAccount
    {
        $existing = WorkforceHourBankAccount::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->first();
        if ($existing) {
            return $existing;
        }

        return WorkforceHourBankAccount::query()->create([
            'company_id' => $companyId,
            'employee_id' => $employeeId,
            'currency_unit' => 'seconds',
            'status' => HourBankAccountStatus::OPEN,
            'lock_version' => 1,
        ]);
    }

    /**
     * @return array{
     *   credited_seconds: int,
     *   available_seconds: int,
     *   reserved_seconds: int,
     *   consumed_seconds: int,
     *   total_seconds: int
     * }
     */
    public function balanceFor(int $companyId, int $employeeId): array
    {
        $account = WorkforceHourBankAccount::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->first();

        if (! $account) {
            return [
                'credited_seconds' => 0,
                'available_seconds' => 0,
                'reserved_seconds' => 0,
                'consumed_seconds' => 0,
                'total_seconds' => 0,
            ];
        }

        return $this->balanceForAccount($account);
    }

    /**
     * @return array{
     *   credited_seconds: int,
     *   available_seconds: int,
     *   reserved_seconds: int,
     *   consumed_seconds: int,
     *   total_seconds: int
     * }
     */
    public function balanceForAccount(WorkforceHourBankAccount $account): array
    {
        // La cuenta ya está autorizada. El saldo no depende de la empresa abierta en la sesión.
        $rows = WorkforceHourBankMovement::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('account_id', $account->id)
            ->where('company_id', $account->company_id)
            ->selectRaw(
                'COALESCE(SUM(available_delta_seconds),0) as available_sum,
                 COALESCE(SUM(reserved_delta_seconds),0) as reserved_sum,
                 COALESCE(SUM(CASE WHEN movement_type = ? THEN seconds ELSE 0 END),0) as credited_sum,
                 COALESCE(SUM(CASE WHEN movement_type = ? THEN seconds ELSE 0 END),0) as consumed_sum,
                 COALESCE(SUM(CASE WHEN movement_type = ? THEN seconds ELSE 0 END),0) as adjust_credit_sum',
                [
                    HourBankMovementType::CREDIT_FROM_AUTHORIZATION,
                    HourBankMovementType::CONSUME_COMPENSATION,
                    HourBankMovementType::ADJUST_CREDIT,
                ]
            )
            ->first();

        $available = (int) ($rows->available_sum ?? 0);
        $reserved = (int) ($rows->reserved_sum ?? 0);
        $credited = (int) ($rows->credited_sum ?? 0) + (int) ($rows->adjust_credit_sum ?? 0);
        $consumed = (int) ($rows->consumed_sum ?? 0);

        return [
            'credited_seconds' => $credited,
            'available_seconds' => $available,
            'reserved_seconds' => $reserved,
            'consumed_seconds' => $consumed,
            'total_seconds' => $available + $reserved,
        ];
    }

    /**
     * Horas ya liquidadas por pago de una cuenta ya autorizada.
     * El filtro es la cuenta, no la empresa abierta en la sesión.
     */
    public function settledPaymentSecondsForAccount(WorkforceHourBankAccount $account): int
    {
        return (int) WorkforceHourBankMovement::withoutGlobalScope(BelongsToCompanyScope::class)
            ->where('account_id', $account->id)
            ->where('company_id', $account->company_id)
            ->where('movement_type', HourBankMovementType::SETTLE_PAYMENT)
            ->sum('seconds');
    }

    public function creditedSecondsForDecision(int $decisionId): int
    {
        return (int) WorkforceHourBankMovement::query()
            ->where('source_type', WorkforceAdditionalHourDecision::class)
            ->where('source_id', $decisionId)
            ->where('movement_type', HourBankMovementType::CREDIT_FROM_AUTHORIZATION)
            ->sum('seconds');
    }

    public function creditFromDecision(
        WorkforceAdditionalHourDecision $decision,
        User $actor,
        int $seconds,
        string $reason,
        ?string $idempotencyKey = null,
        ?int $expectedAccountLock = null,
    ): WorkforceHourBankMovement {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio.']);
        }
        if ($seconds <= 0) {
            throw ValidationException::withMessages(['seconds' => 'Los segundos a acreditar deben ser mayores que 0.']);
        }

        if (! in_array($decision->decision_type, [
            AdditionalHourDecisionType::AUTHORIZE,
            AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
        ], true)) {
            throw ValidationException::withMessages(['decision' => 'La decisión no es una autorización.']);
        }

        if ((string) $decision->classification === AdditionalHourClassification::PENDING
            || $decision->compensation_eligible === null
            || $decision->classified_at === null) {
            throw ValidationException::withMessages([
                'classification' => 'La autorización está pendiente de clasificación.',
            ]);
        }

        if (! $decision->compensation_eligible) {
            throw ValidationException::withMessages([
                'compensation_eligible' => 'La autorización no es apta para compensación.',
            ]);
        }

        $storeIds = collect($decision->snapshot['store_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->values();
        $storeId = $storeIds->first();
        $rules = $this->classification->hourBankRules((int) $decision->company_id, $storeId);

        if (! $rules['has_active_policy']) {
            throw ValidationException::withMessages([
                'policy' => 'No hay una política laboral vigente que permita acreditar estas horas.',
            ]);
        }

        $employee = Employee::query()->findOrFail($decision->employee_id);
        $on = $decision->decided_at
            ? CarbonImmutable::parse($decision->decided_at)->timezone('Europe/Madrid')
            : null;
        $this->classification->assertContractAllowsClassification(
            $employee,
            (string) $decision->classification,
            (int) $decision->company_id,
            $storeId,
            $on,
        );

        if (! in_array((string) $decision->classification, $rules['eligible_classifications'], true)) {
            throw ValidationException::withMessages([
                'classification' => 'La clasificación no es apta según la política laboral vigente.',
            ]);
        }

        if (! $rules['allow_credit_after_period_close'] && $decision->labor_period_id) {
            $period = WorkforceLaborPeriod::query()->find($decision->labor_period_id);
            if ($period && $period->isClosed()) {
                throw ValidationException::withMessages([
                    'period' => 'La política no permite acreditar tras el cierre del período.',
                ]);
            }
        }

        $idempotencyKey = $idempotencyKey ?: ('credit:decision:'.$decision->id.':'.$seconds);
        $this->assertActorStoreScope($actor, $storeIds->all());

        return $this->withIdempotency((int) $decision->company_id, $idempotencyKey, function () use (
            $decision,
            $actor,
            $seconds,
            $reason,
            $idempotencyKey,
            $expectedAccountLock,
            $storeId,
            $rules,
        ) {
            $already = $this->creditedSecondsForDecision((int) $decision->id);
            $remaining = (int) $decision->authorized_seconds - $already;
            if ($remaining <= 0) {
                throw ValidationException::withMessages([
                    'decision' => 'Esta autorización ya fue acreditada por completo.',
                ]);
            }
            if ($seconds > $remaining) {
                throw ValidationException::withMessages([
                    'seconds' => 'No se pueden acreditar más de '.$remaining.' s restantes de la autorización.',
                ]);
            }

            $account = $this->lockAccount((int) $decision->company_id, (int) $decision->employee_id, $expectedAccountLock);
            $factor = (float) $rules['conversion_factor'];
            $bankSeconds = (int) round($seconds * $factor);
            if ($bankSeconds <= 0) {
                throw ValidationException::withMessages(['seconds' => 'El factor de conversión no produce segundos acreditables.']);
            }

            $movement = $this->appendMovement($account, [
                'direction' => HourBankDirection::CREDIT,
                'movement_type' => HourBankMovementType::CREDIT_FROM_AUTHORIZATION,
                'seconds' => $bankSeconds,
                'available_delta_seconds' => $bankSeconds,
                'reserved_delta_seconds' => 0,
                'effective_on' => optional($decision->decided_at)->toDateString() ?? now()->toDateString(),
                'source_type' => WorkforceAdditionalHourDecision::class,
                'source_id' => $decision->id,
                'source_fingerprint' => $decision->source_fingerprint,
                'idempotency_key' => $idempotencyKey,
                'labor_period_id' => $decision->labor_period_id,
                'store_id' => $storeId,
                'conversion_factor' => $factor,
                'reason' => $reason,
                'actor_user_id' => $actor->id,
                'snapshot' => [
                    'decision_id' => $decision->id,
                    'case_id' => $decision->case_id,
                    'authorized_seconds' => $decision->authorized_seconds,
                    'credited_authorized_seconds' => $seconds,
                    'classification' => $decision->classification,
                    'compensation_eligible' => true,
                    'remaining_after' => $remaining - $seconds,
                ],
            ]);

            $this->audit($actor, 'hour_bank.credit', $movement, [
                'decision_id' => $decision->id,
                'seconds' => $bankSeconds,
            ]);

            return $movement;
        });
    }

    /**
     * @param  array{
     *   source?: string,
     *   plan_version_id?: int|null,
     *   week_start?: string|null,
     *   publish_batch_id?: string|null,
     *   schedule_absence_id?: int|null,
     *   proposal_snapshot?: array<string, mixed>|null
     * }  $meta
     */
    public function reserve(
        Employee $employee,
        User $actor,
        int $seconds,
        string $reason,
        ?CarbonImmutable $plannedOn = null,
        ?int $storeId = null,
        ?string $idempotencyKey = null,
        ?int $expectedAccountLock = null,
        array $meta = [],
    ): WorkforceHourBankReservation {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio.']);
        }
        if ($seconds <= 0) {
            throw ValidationException::withMessages(['seconds' => 'La reserva debe ser mayor que 0.']);
        }

        $this->assertActorStoreScope($actor, $storeId ? [$storeId] : $employee->stores()->pluck('stores.id')->map(fn ($id) => (int) $id)->all());
        $idempotencyKey = $idempotencyKey ?: ('reserve:'.$employee->id.':'.$seconds.':'.($plannedOn?->toDateString() ?? 'none').':'.uniqid('', true));

        return $this->withIdempotency((int) $employee->company_id, $idempotencyKey, function () use (
            $employee,
            $actor,
            $seconds,
            $reason,
            $plannedOn,
            $storeId,
            $idempotencyKey,
            $expectedAccountLock,
            $meta,
        ) {
            $account = $this->lockAccount((int) $employee->company_id, (int) $employee->id, $expectedAccountLock);
            $balance = $this->balanceForAccount($account);
            if ($seconds > $balance['available_seconds']) {
                throw ValidationException::withMessages([
                    'seconds' => 'Saldo disponible insuficiente ('.$balance['available_seconds'].' s).',
                ]);
            }

            $reservation = WorkforceHourBankReservation::query()->create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'account_id' => $account->id,
                'store_id' => $storeId,
                'seconds' => $seconds,
                'status' => HourBankReservationStatus::RESERVED,
                'source' => (string) ($meta['source'] ?? 'manual'),
                'planned_on' => $plannedOn?->toDateString(),
                'week_start' => $meta['week_start'] ?? $plannedOn?->toDateString(),
                'plan_version_id' => $meta['plan_version_id'] ?? null,
                'publish_batch_id' => $meta['publish_batch_id'] ?? null,
                'schedule_absence_id' => $meta['schedule_absence_id'] ?? null,
                'proposal_snapshot' => $meta['proposal_snapshot'] ?? null,
                'reason' => $reason,
                'created_by' => $actor->id,
                'lock_version' => 1,
            ]);

            $movement = $this->appendMovement($account, [
                'direction' => HourBankDirection::RESERVE,
                'movement_type' => HourBankMovementType::RESERVE_FOR_COMPENSATION,
                'seconds' => $seconds,
                'available_delta_seconds' => -$seconds,
                'reserved_delta_seconds' => $seconds,
                'effective_on' => $plannedOn?->toDateString() ?? now()->toDateString(),
                'source_type' => WorkforceHourBankReservation::class,
                'source_id' => $reservation->id,
                'idempotency_key' => $idempotencyKey,
                'reservation_id' => $reservation->id,
                'store_id' => $storeId,
                'reason' => $reason,
                'actor_user_id' => $actor->id,
                'snapshot' => [
                    'reservation_id' => $reservation->id,
                    'available_before' => $balance['available_seconds'],
                    'source' => $reservation->source,
                    'week_start' => $reservation->week_start?->toDateString(),
                ],
            ]);

            $reservation->reserve_movement_id = $movement->id;
            $reservation->save();

            $this->assertNonNegativeAvailable($account);
            $this->audit($actor, 'hour_bank.reserve', $movement, ['reservation_id' => $reservation->id]);

            return $reservation->fresh(['reserveMovement']);
        });
    }

    public function release(
        WorkforceHourBankReservation $reservation,
        User $actor,
        string $reason,
        ?string $idempotencyKey = null,
        ?int $expectedReservationLock = null,
    ): WorkforceHourBankMovement {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio.']);
        }

        $idempotencyKey = $idempotencyKey ?: ('release:reservation:'.$reservation->id);

        return $this->withIdempotency((int) $reservation->company_id, $idempotencyKey, function () use (
            $reservation,
            $actor,
            $reason,
            $idempotencyKey,
            $expectedReservationLock,
        ) {
            /** @var WorkforceHourBankReservation $locked */
            $locked = WorkforceHourBankReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($expectedReservationLock !== null && (int) $locked->lock_version !== (int) $expectedReservationLock) {
                throw new HttpException(409, 'La reserva cambió. Recargue e inténtelo de nuevo.');
            }
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['status' => 'La reserva ya no está abierta.']);
            }

            $account = $this->lockAccountById((int) $locked->account_id);
            $seconds = (int) $locked->seconds;

            $movement = $this->appendMovement($account, [
                'direction' => HourBankDirection::RELEASE,
                'movement_type' => HourBankMovementType::RELEASE_RESERVATION,
                'seconds' => $seconds,
                'available_delta_seconds' => $seconds,
                'reserved_delta_seconds' => -$seconds,
                'effective_on' => now()->toDateString(),
                'source_type' => WorkforceHourBankReservation::class,
                'source_id' => $locked->id,
                'idempotency_key' => $idempotencyKey,
                'reservation_id' => $locked->id,
                'related_movement_id' => $locked->reserve_movement_id,
                'store_id' => $locked->store_id,
                'reason' => $reason,
                'actor_user_id' => $actor->id,
                'snapshot' => ['reservation_id' => $locked->id],
            ]);

            $locked->status = HourBankReservationStatus::RELEASED;
            $locked->release_movement_id = $movement->id;
            $locked->lock_version = ((int) $locked->lock_version) + 1;
            $locked->save();

            $this->audit($actor, 'hour_bank.release', $movement, ['reservation_id' => $locked->id]);

            return $movement;
        });
    }

    /**
     * Consumo manual con evidencia de disfrute (preparado para 4.5.2; sin automatizar Horarios).
     *
     * @param  array<string, mixed>  $evidence
     */
    public function consume(
        WorkforceHourBankReservation $reservation,
        User $actor,
        string $reason,
        array $evidence,
        ?string $idempotencyKey = null,
        ?int $expectedReservationLock = null,
    ): WorkforceHourBankMovement {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo es obligatorio.']);
        }
        if (trim((string) ($evidence['summary'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'evidence' => 'Se requiere evidencia de disfrute (resumen) para consumir la reserva.',
            ]);
        }

        $idempotencyKey = $idempotencyKey ?: ('consume:reservation:'.$reservation->id);

        return $this->withIdempotency((int) $reservation->company_id, $idempotencyKey, function () use (
            $reservation,
            $actor,
            $reason,
            $evidence,
            $idempotencyKey,
            $expectedReservationLock,
        ) {
            /** @var WorkforceHourBankReservation $locked */
            $locked = WorkforceHourBankReservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($expectedReservationLock !== null && (int) $locked->lock_version !== (int) $expectedReservationLock) {
                throw new HttpException(409, 'La reserva cambió. Recargue e inténtelo de nuevo.');
            }
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['status' => 'La reserva no está abierta para consumo.']);
            }
            if ($locked->consume_movement_id) {
                throw ValidationException::withMessages(['status' => 'Esta reserva ya fue consumida.']);
            }

            $account = $this->lockAccountById((int) $locked->account_id);
            $seconds = (int) $locked->seconds;
            $balance = $this->balanceForAccount($account);
            if ($seconds > $balance['reserved_seconds']) {
                throw ValidationException::withMessages([
                    'seconds' => 'Saldo reservado insuficiente para consumir.',
                ]);
            }

            $movement = $this->appendMovement($account, [
                'direction' => HourBankDirection::DEBIT,
                'movement_type' => HourBankMovementType::CONSUME_COMPENSATION,
                'seconds' => $seconds,
                'available_delta_seconds' => 0,
                'reserved_delta_seconds' => -$seconds,
                'effective_on' => $locked->planned_on?->toDateString() ?? now()->toDateString(),
                'source_type' => WorkforceHourBankReservation::class,
                'source_id' => $locked->id,
                'idempotency_key' => $idempotencyKey,
                'reservation_id' => $locked->id,
                'related_movement_id' => $locked->reserve_movement_id,
                'store_id' => $locked->store_id,
                'reason' => $reason,
                'actor_user_id' => $actor->id,
                'snapshot' => [
                    'reservation_id' => $locked->id,
                    'enjoyment_evidence' => $evidence,
                ],
            ]);

            $locked->status = HourBankReservationStatus::CONSUMED;
            $locked->consume_movement_id = $movement->id;
            $locked->enjoyment_evidence = $evidence;
            $locked->lock_version = ((int) $locked->lock_version) + 1;
            $locked->save();

            $this->audit($actor, 'hour_bank.consume', $movement, ['reservation_id' => $locked->id]);

            return $movement;
        });
    }

    public function adjust(
        Employee $employee,
        User $actor,
        int $availableDeltaSeconds,
        string $reason,
        ?string $idempotencyKey = null,
        ?int $expectedAccountLock = null,
    ): WorkforceHourBankMovement {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo de rectificación es obligatorio.']);
        }
        if ($availableDeltaSeconds === 0) {
            throw ValidationException::withMessages(['seconds' => 'El ajuste no puede ser 0.']);
        }

        $idempotencyKey = $idempotencyKey ?: ('adjust:'.$employee->id.':'.$availableDeltaSeconds.':'.uniqid('', true));

        return $this->withIdempotency((int) $employee->company_id, $idempotencyKey, function () use (
            $employee,
            $actor,
            $availableDeltaSeconds,
            $reason,
            $idempotencyKey,
            $expectedAccountLock,
        ) {
            $account = $this->lockAccount((int) $employee->company_id, (int) $employee->id, $expectedAccountLock);
            $type = $availableDeltaSeconds > 0
                ? HourBankMovementType::ADJUST_CREDIT
                : HourBankMovementType::ADJUST_DEBIT;
            $seconds = abs($availableDeltaSeconds);

            $movement = $this->appendMovement($account, [
                'direction' => HourBankDirection::ADJUST,
                'movement_type' => $type,
                'seconds' => $seconds,
                'available_delta_seconds' => $availableDeltaSeconds,
                'reserved_delta_seconds' => 0,
                'effective_on' => now()->toDateString(),
                'source_type' => Employee::class,
                'source_id' => $employee->id,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'actor_user_id' => $actor->id,
                'snapshot' => ['kind' => 'manual_adjustment'],
            ]);

            $this->assertNonNegativeAvailable($account);
            $this->audit($actor, 'hour_bank.adjust', $movement, ['delta' => $availableDeltaSeconds]);

            return $movement;
        });
    }

    public function lockOpenAccount(int $companyId, int $employeeId, ?int $expectedLock): WorkforceHourBankAccount
    {
        return $this->lockAccount($companyId, $employeeId, $expectedLock);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function appendSettlementDebit(
        WorkforceHourBankAccount $account,
        User $actor,
        int $seconds,
        string $idempotencyKey,
        string $effectiveOn,
        ?int $storeId,
        string $reason,
        array $snapshot,
        int $settlementId,
    ): WorkforceHourBankMovement {
        $existing = WorkforceHourBankMovement::query()
            ->where('company_id', $account->company_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            return $existing;
        }

        $movement = $this->appendMovement($account, [
            'store_id' => $storeId,
            'direction' => HourBankDirection::DEBIT,
            'movement_type' => HourBankMovementType::SETTLE_PAYMENT,
            'seconds' => $seconds,
            'available_delta_seconds' => -$seconds,
            'reserved_delta_seconds' => 0,
            'effective_on' => $effectiveOn,
            'source_type' => WorkforceHourSettlement::class,
            'source_id' => $settlementId,
            'idempotency_key' => $idempotencyKey,
            'reason' => $reason,
            'actor_user_id' => $actor->id,
            'snapshot' => $snapshot,
        ]);

        $this->assertNonNegativeAvailable($account);
        $this->audit($actor, 'hour_bank.settle', $movement, [
            'settlement_id' => $settlementId,
        ]);

        return $movement;
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function withIdempotency(int $companyId, string $idempotencyKey, callable $callback): mixed
    {
        $existing = WorkforceHourBankMovement::query()
            ->where('company_id', $companyId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            if ($existing->movement_type === HourBankMovementType::RESERVE_FOR_COMPENSATION && $existing->reservation_id) {
                return WorkforceHourBankReservation::query()->findOrFail($existing->reservation_id);
            }

            return $existing;
        }

        return DB::transaction($callback);
    }

    private function lockAccount(int $companyId, int $employeeId, ?int $expectedLock): WorkforceHourBankAccount
    {
        $this->ensureAccount($companyId, $employeeId);

        /** @var WorkforceHourBankAccount $account */
        $account = WorkforceHourBankAccount::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $account->isOpen()) {
            throw ValidationException::withMessages(['account' => 'La cuenta de bolsa no admite movimientos.']);
        }
        if ($expectedLock !== null && (int) $account->lock_version !== (int) $expectedLock) {
            throw new HttpException(409, 'La cuenta cambió. Recargue e inténtelo de nuevo.');
        }

        $account->lock_version = ((int) $account->lock_version) + 1;
        $account->save();

        return $account;
    }

    private function lockAccountById(int $accountId): WorkforceHourBankAccount
    {
        /** @var WorkforceHourBankAccount $account */
        $account = WorkforceHourBankAccount::query()
            ->whereKey($accountId)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $account->isOpen()) {
            throw ValidationException::withMessages(['account' => 'La cuenta de bolsa no admite movimientos.']);
        }

        $account->lock_version = ((int) $account->lock_version) + 1;
        $account->save();

        return $account;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function appendMovement(WorkforceHourBankAccount $account, array $attrs): WorkforceHourBankMovement
    {
        return WorkforceHourBankMovement::query()->create(array_merge([
            'company_id' => $account->company_id,
            'employee_id' => $account->employee_id,
            'account_id' => $account->id,
            'recorded_at' => now(),
            'conversion_factor' => 1,
        ], $attrs));
    }

    private function assertNonNegativeAvailable(WorkforceHourBankAccount $account): void
    {
        $balance = $this->balanceForAccount($account);
        if ($balance['available_seconds'] < 0 || $balance['reserved_seconds'] < 0) {
            throw ValidationException::withMessages([
                'balance' => 'La operación generaría saldo negativo, lo cual no está permitido.',
            ]);
        }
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
            throw new HttpException(403, 'No tiene acceso a todos los establecimientos implicados.');
        }
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(User $actor, string $action, WorkforceHourBankMovement $movement, array $after = []): void
    {
        WorkforceAuditLog::query()->create([
            'company_id' => $movement->company_id,
            'store_id' => $movement->store_id,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => WorkforceHourBankMovement::class,
            'subject_id' => $movement->id,
            'before' => null,
            'after' => array_merge([
                'movement_type' => $movement->movement_type,
                'seconds' => $movement->seconds,
                'available_delta_seconds' => $movement->available_delta_seconds,
                'reserved_delta_seconds' => $movement->reserved_delta_seconds,
            ], $after),
        ]);
    }

    public function assertNoEconomicSideEffects(): void
    {
        // Helper for tests/docs — no-op in production services.
        if (! Schema::hasTable('overtime_records')) {
            return;
        }
    }
}
