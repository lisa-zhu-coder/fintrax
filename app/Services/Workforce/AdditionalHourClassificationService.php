<?php

namespace App\Services\Workforce;

use App\Models\Employee;
use App\Models\User;
use App\Models\WorkforceAdditionalHourDecision;
use App\Models\WorkforceAuditLog;
use App\Workforce\AdditionalHourClassification;
use App\Workforce\AdditionalHourDecisionType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clasificación posterior a la autorización 4.4.4 y previa a la acreditación en bolsa (4.5.1).
 */
final class AdditionalHourClassificationService
{
    public function __construct(
        private readonly LaborPolicyService $policies,
        private readonly ContractProfileService $contracts,
    ) {}

    /**
     * @return array{
     *   eligible_classifications: list<string>,
     *   conversion_factor: float,
     *   allow_credit_after_period_close: bool,
     *   auto_credit: bool,
     *   allow_negative_available: bool,
     *   has_active_policy: bool,
     *   ordinary_full_time_weekly_hours: float
     * }
     */
    public function hourBankRules(int $companyId, ?int $storeId = null): array
    {
        $resolved = $this->policies->resolvedRules($companyId, $storeId);
        $hasPolicy = ($resolved['policy'] ?? null) !== null;
        $rules = is_array($resolved['rules'] ?? null) ? $resolved['rules'] : $this->policies->defaults();
        $hb = is_array($rules['hour_bank'] ?? null) ? $rules['hour_bank'] : [];

        $configured = array_values(array_filter(
            (array) ($hb['eligible_classifications'] ?? []),
            fn ($v) => is_string($v) && $v !== '' && $v !== AdditionalHourClassification::PENDING
        ));

        return [
            'eligible_classifications' => $hasPolicy ? $configured : [],
            'conversion_factor' => max(0.0001, (float) ($hb['conversion_factor'] ?? 1.0)),
            'allow_credit_after_period_close' => (bool) ($hb['allow_credit_after_period_close'] ?? true),
            'auto_credit' => false,
            'allow_negative_available' => (bool) ($hb['allow_negative_available'] ?? false),
            'has_active_policy' => $hasPolicy,
            'ordinary_full_time_weekly_hours' => max(1, (float) ($hb['ordinary_full_time_weekly_hours'] ?? 40)),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function classificationOptions(Employee $employee, int $companyId, ?int $storeId = null): array
    {
        $options = [
            AdditionalHourClassification::IRREGULAR_DISTRIBUTION => 'Distribución irregular de jornada',
            AdditionalHourClassification::OVERTIME => 'Horas extraordinarias',
            AdditionalHourClassification::OTHER => 'Otra situación',
        ];
        if ($this->isPartTime($employee, $companyId, $storeId)) {
            $options = [
                AdditionalHourClassification::COMPLEMENTARY => 'Horas complementarias',
            ] + $options;
        }

        return $options;
    }

    public function isPartTime(Employee $employee, int $companyId, ?int $storeId = null, ?CarbonImmutable $on = null): bool
    {
        $weekly = $this->contracts->weeklyHoursFor($employee, $on);
        if ($weekly === null) {
            return false;
        }

        $ordinary = (float) $this->hourBankRules($companyId, $storeId)['ordinary_full_time_weekly_hours'];

        return $weekly + 0.001 < $ordinary;
    }

    public function assertContractAllowsClassification(
        Employee $employee,
        string $classification,
        int $companyId,
        ?int $storeId = null,
        ?CarbonImmutable $on = null,
    ): void {
        if ($classification !== AdditionalHourClassification::COMPLEMENTARY) {
            return;
        }
        if ($this->isPartTime($employee, $companyId, $storeId, $on)) {
            return;
        }

        throw ValidationException::withMessages([
            'classification' => 'Las horas complementarias solo son válidas en un contrato a tiempo parcial, por debajo de la jornada completa de referencia. No se acreditan en una jornada completa.',
        ]);
    }

    public function isEligibleClassification(int $companyId, string $classification, ?int $storeId = null): bool
    {
        $rules = $this->hourBankRules($companyId, $storeId);

        return in_array($classification, $rules['eligible_classifications'], true);
    }

    public function classify(
        WorkforceAdditionalHourDecision $decision,
        User $actor,
        string $classification,
        bool $compensationEligible,
        string $reason,
    ): WorkforceAdditionalHourDecision {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'El motivo de clasificación es obligatorio.']);
        }

        $allowed = [
            AdditionalHourClassification::OVERTIME,
            AdditionalHourClassification::COMPLEMENTARY,
            AdditionalHourClassification::IRREGULAR_DISTRIBUTION,
            AdditionalHourClassification::OTHER,
        ];
        if (! in_array($classification, $allowed, true)) {
            throw ValidationException::withMessages([
                'classification' => 'Clasificación no válida para bolsa de horas.',
            ]);
        }

        if (! in_array($decision->decision_type, [
            AdditionalHourDecisionType::AUTHORIZE,
            AdditionalHourDecisionType::AUTHORIZE_PARTIAL,
        ], true)) {
            throw ValidationException::withMessages([
                'decision' => 'Solo se clasifican autorizaciones (completas o parciales).',
            ]);
        }

        if ((int) $decision->authorized_seconds <= 0) {
            throw ValidationException::withMessages([
                'decision' => 'La autorización no tiene minutos acreditables.',
            ]);
        }

        $storeId = collect($decision->snapshot['store_ids'] ?? [])->map(fn ($id) => (int) $id)->first();
        $storeId = $storeId ?: null;
        $employee = Employee::query()->findOrFail($decision->employee_id);
        $on = $decision->decided_at
            ? CarbonImmutable::parse($decision->decided_at)->timezone('Europe/Madrid')
            : null;
        $this->assertContractAllowsClassification($employee, $classification, (int) $decision->company_id, $storeId, $on);

        $rules = $this->hourBankRules((int) $decision->company_id, $storeId);

        if ($compensationEligible && ! $rules['has_active_policy']) {
            throw ValidationException::withMessages([
                'compensation_eligible' => 'No hay una política laboral vigente que permita acreditar estas horas.',
            ]);
        }

        if ($compensationEligible && ! in_array($classification, $rules['eligible_classifications'], true)) {
            throw ValidationException::withMessages([
                'compensation_eligible' => 'Según la política laboral vigente, esta clasificación no es apta para compensación con descanso.',
            ]);
        }

        if (! $compensationEligible && in_array($classification, $rules['eligible_classifications'], true)) {
            // Permitido marcar no apta explícitamente aunque la policy la admita.
        }

        return DB::transaction(function () use ($decision, $actor, $classification, $compensationEligible, $reason) {
            /** @var WorkforceAdditionalHourDecision $locked */
            $locked = WorkforceAdditionalHourDecision::query()
                ->whereKey($decision->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $locked->only([
                'classification',
                'compensation_eligible',
                'classified_by',
                'classified_at',
                'classification_reason',
            ]);

            $locked->classification = $classification;
            $locked->compensation_eligible = $compensationEligible;
            $locked->classified_by = $actor->id;
            $locked->classified_at = now();
            $locked->classification_reason = $reason;
            $locked->save();

            WorkforceAuditLog::query()->create([
                'company_id' => $locked->company_id,
                'actor_user_id' => $actor->id,
                'action' => 'additional_hours.classified',
                'subject_type' => WorkforceAdditionalHourDecision::class,
                'subject_id' => $locked->id,
                'before' => $before,
                'after' => [
                    'classification' => $classification,
                    'compensation_eligible' => $compensationEligible,
                    'reason' => $reason,
                ],
            ]);

            return $locked->fresh();
        });
    }
}
