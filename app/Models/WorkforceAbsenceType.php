<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkforceAbsenceType extends Model
{
    use SoftDeletes;

    public const COUNTER_INCLUDED = 'included';

    public const COUNTER_EXCLUDED = 'excluded';

    public const COUNTER_NEUTRAL = 'neutral';

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'icon',
        'legal_category',
        'is_justified',
        'counts_as_effective_work',
        'covers_scheduled_obligation',
        'is_paid_by_employer',
        'affects_contractual_obligation',
        'requires_approval',
        'requires_documentation',
        'requires_labor_review',
        'is_absence_block',
        'copy_allowed',
        'default_coverage_mode',
        'counter_group',
        'coverage_hours_method',
        'remuneration_treatment',
        'accrues_vacation_rights',
        'employee_requestable',
        'review_status',
        'locked_flags',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_justified' => 'boolean',
        'counts_as_effective_work' => 'boolean',
        'covers_scheduled_obligation' => 'boolean',
        'is_paid_by_employer' => 'boolean',
        'affects_contractual_obligation' => 'boolean',
        'requires_approval' => 'boolean',
        'requires_documentation' => 'boolean',
        'requires_labor_review' => 'boolean',
        'is_absence_block' => 'boolean',
        'copy_allowed' => 'boolean',
        'accrues_vacation_rights' => 'boolean',
        'employee_requestable' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'locked_flags' => 'array',
    ];

    public function rules(): HasMany
    {
        return $this->hasMany(WorkforceAbsenceTypeRule::class, 'absence_type_id');
    }

    public function absences(): HasMany
    {
        return $this->hasMany(WorkforceScheduleAbsence::class, 'absence_type_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForCompany(Builder $query, ?int $companyId): Builder
    {
        return $query->where(function (Builder $q) use ($companyId) {
            $q->whereNull('company_id');
            if ($companyId) {
                $q->orWhere('company_id', $companyId);
            }
        });
    }

    /**
     * Flags efectivos aplicando la regla vigente más específica.
     * Precedencia: store+profile → profile → store → company → global.
     *
     * @return array<string, mixed>
     */
    public function effectiveFlags(
        ?int $companyId = null,
        ?\DateTimeInterface $on = null,
        ?int $storeId = null,
        ?int $contractProfileId = null,
    ): array {
        $base = [
            'is_justified' => $this->is_justified,
            'counts_as_effective_work' => $this->counts_as_effective_work,
            'covers_scheduled_obligation' => $this->covers_scheduled_obligation,
            'is_paid_by_employer' => $this->is_paid_by_employer,
            'affects_contractual_obligation' => $this->affects_contractual_obligation,
            'requires_approval' => $this->requires_approval,
            'requires_documentation' => $this->requires_documentation,
            'requires_labor_review' => $this->requires_labor_review,
            'is_absence_block' => $this->is_absence_block,
            'copy_allowed' => $this->copy_allowed,
            'counter_group' => $this->counter_group ?: self::COUNTER_NEUTRAL,
            'coverage_hours_method' => $this->coverage_hours_method ?: 'day',
            'remuneration_treatment' => $this->remuneration_treatment ?: 'unknown',
            'accrues_vacation_rights' => (bool) $this->accrues_vacation_rights,
            'employee_requestable' => (bool) $this->employee_requestable,
            'review_status' => $this->review_status ?: 'ok',
            'locked_flags' => $this->locked_flags ?? [],
        ];

        $onDate = $on ? $on->format('Y-m-d') : now()->toDateString();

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

        $rule = null;
        foreach ($scopes as $scope) {
            $q = $this->rules()
                ->when($companyId, fn ($inner) => $inner->where(function ($w) use ($companyId) {
                    $w->whereNull('company_id')->orWhere('company_id', $companyId);
                }))
                ->where(function ($w) use ($onDate) {
                    $w->whereNull('valid_from')->orWhere('valid_from', '<=', $onDate);
                })
                ->where(function ($w) use ($onDate) {
                    $w->whereNull('valid_to')->orWhere('valid_to', '>=', $onDate);
                });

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

            $found = $q->orderByDesc('company_id')->orderByDesc('valid_from')->first();
            if ($found) {
                $rule = $found;
                break;
            }
        }

        if ($rule && is_array($rule->flag_overrides)) {
            $merged = array_merge($base, $rule->flag_overrides);
            // Compatibilidad: counter_group manda sobre covers_scheduled_obligation.
            if (isset($merged['counter_group'])) {
                $merged['covers_scheduled_obligation'] = $merged['counter_group'] === self::COUNTER_INCLUDED;
            } elseif (! isset($merged['counter_group']) && array_key_exists('covers_scheduled_obligation', $rule->flag_overrides)) {
                $merged['counter_group'] = $merged['covers_scheduled_obligation']
                    ? self::COUNTER_INCLUDED
                    : ($base['counter_group'] === self::COUNTER_NEUTRAL ? self::COUNTER_NEUTRAL : self::COUNTER_EXCLUDED);
            }

            return $merged;
        }

        return $base;
    }

    public function counterGroupLabel(): string
    {
        return match ($this->counter_group) {
            self::COUNTER_INCLUDED => 'Incluida en el contador',
            self::COUNTER_EXCLUDED => 'No incluida en el contador',
            default => 'Neutra en el contador',
        };
    }

    public function isFlagLocked(string $flag): bool
    {
        $locked = is_array($this->locked_flags) ? $this->locked_flags : [];

        return in_array($flag, $locked, true);
    }

    /**
     * Decisión cotidiana: yes | no | pending.
     * Pendiente = sin definición validada (no confundir con booleanos por defecto).
     */
    public function propertyDecision(string $property, int $companyId): string
    {
        $onDate = now()->toDateString();
        $rule = $this->rules()
            ->where(function ($q) use ($companyId) {
                $q->whereNull('company_id')->orWhere('company_id', $companyId);
            })
            ->where(function ($q) use ($onDate) {
                $q->whereNull('valid_from')->orWhere('valid_from', '<=', $onDate);
            })
            ->where(function ($q) use ($onDate) {
                $q->whereNull('valid_to')->orWhere('valid_to', '>=', $onDate);
            })
            ->orderByDesc('contract_profile_id')
            ->orderByDesc('store_id')
            ->orderByDesc('company_id')
            ->orderByDesc('valid_from')
            ->first();

        $definedInRule = $rule && is_array($rule->flag_overrides) && array_key_exists($property, $rule->flag_overrides);

        // Catálogo global sin regla de empresa: no asumir decisión jurídica.
        if ($this->company_id === null && ! $definedInRule) {
            return 'pending';
        }

        if (($this->review_status ?? 'ok') === 'needs_review' && ! $definedInRule) {
            return 'pending';
        }

        $effective = $this->effectiveFlags($companyId);

        return ! empty($effective[$property]) ? 'yes' : 'no';
    }

    public function propertyDecisionLabel(string $property, int $companyId): string
    {
        return match ($this->propertyDecision($property, $companyId)) {
            'yes' => 'Sí',
            'no' => 'No',
            default => 'Por configurar',
        };
    }

    public function propertyDecisionHint(string $property, int $companyId): ?string
    {
        if ($this->propertyDecision($property, $companyId) !== 'pending') {
            return null;
        }

        if ($this->company_id === null) {
            return 'Sin definición validada para esta empresa. Configúralo en Avanzado.';
        }

        return 'Pendiente de configuración o validación jurídica. No se aplica como Sí/No definitivo.';
    }

    public function counterGroupShortLabel(): string
    {
        return match ($this->counter_group) {
            self::COUNTER_INCLUDED => 'Incluida',
            self::COUNTER_EXCLUDED => 'No incluida',
            default => 'Neutra',
        };
    }
}
