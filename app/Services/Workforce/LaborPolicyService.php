<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAuditLog;
use App\Models\WorkforceLaborPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Políticas laborales definitivas (Fase 4.4.1).
 * Independientes de TimeControlRulesService (propuesta de validación).
 * No calcula horas productivas: solo estructura y resolución.
 */
final class LaborPolicyService
{
    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            // D1
            'breaks' => [
                'auto_deduct_uncredited' => false,
                'mode' => 'prepare_only',
            ],
            // D4 — redondeo solo informativo
            'rounding' => [
                'mode' => 'display_only',
                'minutes' => 0,
            ],
            // Tolerancias de revisión (no recortan trabajo)
            'tolerances' => [
                'early_arrival_minutes' => 5,
                'late_arrival_minutes' => 5,
                'early_departure_minutes' => 5,
                'late_departure_minutes' => 5,
            ],
            // D2 — dos ejes independientes
            'comparisons' => [
                'vs_contractual' => true,
                'vs_planned' => true,
            ],
            // D5
            'contractual_balance' => [
                'method' => 'period', // period|calendar — no hours/5 implícito
            ],
            // D7
            'additional_hours' => [
                'require_human_authorization' => true,
            ],
            // D8
            'period' => [
                'type' => 'calendar_month',
            ],
            // D10 — detección sin importes
            'bands' => [
                'detect_night' => false,
                'detect_holiday' => false,
                'compute_amounts' => false,
            ],
            // 4.5.1 — bolsa de horas (sin auto-crédito)
            'hour_bank' => [
                'enabled' => true,
                'auto_credit' => false,
                'conversion_factor' => 1.0,
                'allow_negative_available' => false,
                'allow_credit_after_period_close' => true,
                // Jornada ordinaria de referencia (art. 34 ET). Por debajo, el contrato es parcial.
                'ordinary_full_time_weekly_hours' => 40,
                'eligible_classifications' => [
                    'complementary',
                    'irregular_distribution',
                ],
            ],
        ];
    }

    public function resolveActive(
        int $companyId,
        ?int $storeId = null,
        ?int $contractProfileId = null,
        ?CarbonImmutable $at = null,
    ): ?WorkforceLaborPolicy {
        $at = $at?->utc() ?? CarbonImmutable::now('UTC');

        $scopes = [];
        if ($contractProfileId && $storeId) {
            $scopes[] = ['store_id' => $storeId, 'contract_profile_id' => $contractProfileId];
        }
        if ($contractProfileId) {
            $scopes[] = ['store_id' => null, 'contract_profile_id' => $contractProfileId];
        }
        if ($storeId) {
            $scopes[] = ['store_id' => $storeId, 'contract_profile_id' => null];
        }
        $scopes[] = ['store_id' => null, 'contract_profile_id' => null];

        foreach ($scopes as $scope) {
            $q = WorkforceLaborPolicy::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->where('effective_from', '<=', $at)
                ->where(function ($inner) use ($at) {
                    $inner->whereNull('effective_to')->orWhere('effective_to', '>', $at);
                })
                ->orderByDesc('version');

            if ($scope['store_id'] === null) {
                $q->whereNull('store_id');
            } else {
                $q->where('store_id', $scope['store_id']);
            }
            if ($scope['contract_profile_id'] === null) {
                $q->whereNull('contract_profile_id');
            } else {
                $q->where('contract_profile_id', $scope['contract_profile_id']);
            }

            $found = $q->first();
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return array{
     *   policy: ?WorkforceLaborPolicy,
     *   policy_id: ?int,
     *   version: ?int,
     *   scope: string,
     *   rules: array<string, mixed>
     * }
     */
    public function resolvedRules(
        int $companyId,
        ?int $storeId = null,
        ?int $contractProfileId = null,
        ?CarbonImmutable $at = null,
    ): array {
        $policy = $this->resolveActive($companyId, $storeId, $contractProfileId, $at);
        $rules = array_replace_recursive($this->defaults(), is_array($policy?->rules) ? $policy->rules : []);

        $scope = 'defaults';
        if ($policy) {
            if ($policy->contract_profile_id && $policy->store_id) {
                $scope = 'store+profile';
            } elseif ($policy->contract_profile_id) {
                $scope = 'profile';
            } elseif ($policy->store_id) {
                $scope = 'store';
            } else {
                $scope = 'company';
            }
        }

        return [
            'policy' => $policy,
            'policy_id' => $policy?->id,
            'version' => $policy?->version,
            'scope' => $scope,
            'rules' => $rules,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function publish(
        User $actor,
        int $companyId,
        ?int $storeId,
        ?int $contractProfileId,
        array $input,
        ?string $notes = null,
        ?CarbonImmutable $effectiveFrom = null,
    ): WorkforceLaborPolicy {
        return DB::transaction(function () use ($actor, $companyId, $storeId, $contractProfileId, $input, $notes, $effectiveFrom) {
            $from = $effectiveFrom?->utc() ?? CarbonImmutable::now('UTC');
            $this->assertNoAmbiguousOverlap($companyId, $storeId, $contractProfileId, $from);

            $last = WorkforceLaborPolicy::query()
                ->where('company_id', $companyId)
                ->when(
                    $storeId === null,
                    fn ($q) => $q->whereNull('store_id'),
                    fn ($q) => $q->where('store_id', $storeId)
                )
                ->when(
                    $contractProfileId === null,
                    fn ($q) => $q->whereNull('contract_profile_id'),
                    fn ($q) => $q->where('contract_profile_id', $contractProfileId)
                )
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($last && $last->is_active && $last->effective_to === null) {
                $last->effective_to = $from;
                $last->save();
            }

            $normalized = $this->normalizeRules($input);
            $rules = array_replace_recursive($this->defaults(), $normalized);
            $rules['hour_bank']['eligible_classifications'] = $normalized['hour_bank']['eligible_classifications'];

            $policy = WorkforceLaborPolicy::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'contract_profile_id' => $contractProfileId,
                'version' => ($last?->version ?? 0) + 1,
                'effective_from' => $from,
                'effective_to' => null,
                'is_active' => true,
                'rules' => $rules,
                'created_by' => $actor->id,
                'change_notes' => $notes,
            ]);

            WorkforceAuditLog::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'actor_user_id' => $actor->id,
                'action' => 'labor_policy.published',
                'subject_type' => WorkforceLaborPolicy::class,
                'subject_id' => $policy->id,
                'before' => $last?->toArray(),
                'after' => $policy->toArray(),
            ]);

            app(MonthlyLaborBalanceService::class)->markOutdatedForOpenCompanyPeriods(
                $companyId,
                $actor,
                'labor_policy_published',
            );

            return $policy;
        });
    }

    private function assertNoAmbiguousOverlap(
        int $companyId,
        ?int $storeId,
        ?int $contractProfileId,
        CarbonImmutable $from,
    ): void {
        $open = WorkforceLaborPolicy::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->when(
                $storeId === null,
                fn ($q) => $q->whereNull('store_id'),
                fn ($q) => $q->where('store_id', $storeId)
            )
            ->when(
                $contractProfileId === null,
                fn ($q) => $q->whereNull('contract_profile_id'),
                fn ($q) => $q->where('contract_profile_id', $contractProfileId)
            )
            ->whereNull('effective_to')
            ->where('effective_from', '>', $from)
            ->exists();

        if ($open) {
            throw ValidationException::withMessages([
                'effective_from' => 'Existe una política activa con vigencia posterior; evita solapes ambiguos.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeRules(array $input): array
    {
        return [
            'breaks' => [
                'auto_deduct_uncredited' => (bool) data_get($input, 'breaks.auto_deduct_uncredited', false),
                'mode' => (string) data_get($input, 'breaks.mode', 'prepare_only'),
            ],
            'rounding' => [
                'mode' => in_array(data_get($input, 'rounding.mode'), ['none', 'display_only'], true)
                    ? data_get($input, 'rounding.mode')
                    : 'display_only',
                'minutes' => (int) data_get($input, 'rounding.minutes', 0),
            ],
            'tolerances' => [
                'early_arrival_minutes' => max(0, (int) data_get($input, 'tolerances.early_arrival_minutes', 5)),
                'late_arrival_minutes' => max(0, (int) data_get($input, 'tolerances.late_arrival_minutes', 5)),
                'early_departure_minutes' => max(0, (int) data_get($input, 'tolerances.early_departure_minutes', 5)),
                'late_departure_minutes' => max(0, (int) data_get($input, 'tolerances.late_departure_minutes', 5)),
            ],
            'comparisons' => [
                'vs_contractual' => (bool) data_get($input, 'comparisons.vs_contractual', true),
                'vs_planned' => (bool) data_get($input, 'comparisons.vs_planned', true),
            ],
            'contractual_balance' => [
                'method' => in_array(data_get($input, 'contractual_balance.method'), ['period', 'calendar'], true)
                    ? data_get($input, 'contractual_balance.method')
                    : 'period',
            ],
            'additional_hours' => [
                'require_human_authorization' => (bool) data_get($input, 'additional_hours.require_human_authorization', true),
            ],
            'period' => [
                'type' => (string) data_get($input, 'period.type', 'calendar_month'),
            ],
            'bands' => [
                'detect_night' => (bool) data_get($input, 'bands.detect_night', false),
                'detect_holiday' => (bool) data_get($input, 'bands.detect_holiday', false),
                'compute_amounts' => false, // D10: nunca importes en 4.4.1
            ],
            'hour_bank' => [
                'enabled' => (bool) data_get($input, 'hour_bank.enabled', true),
                'auto_credit' => false, // nunca automático en 4.5.1
                'conversion_factor' => max(0.0001, (float) data_get($input, 'hour_bank.conversion_factor', 1.0)),
                'allow_negative_available' => false,
                'allow_credit_after_period_close' => (bool) data_get($input, 'hour_bank.allow_credit_after_period_close', true),
                'ordinary_full_time_weekly_hours' => max(1, (float) data_get($input, 'hour_bank.ordinary_full_time_weekly_hours', 40)),
                'eligible_classifications' => array_values(array_filter(
                    (array) data_get($input, 'hour_bank.eligible_classifications', [
                        'complementary',
                        'irregular_distribution',
                    ]),
                    fn ($v) => is_string($v) && $v !== '' && $v !== 'pending'
                )),
            ],
        ];
    }
}
