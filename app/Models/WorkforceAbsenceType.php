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
        'is_active' => 'boolean',
        'sort_order' => 'integer',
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
     * Flags efectivos aplicando la regla vigente más reciente.
     *
     * @return array<string, mixed>
     */
    public function effectiveFlags(?int $companyId = null, ?\DateTimeInterface $on = null): array
    {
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
        ];

        $onDate = $on ? $on->format('Y-m-d') : now()->toDateString();

        $rule = $this->rules()
            ->when($companyId, fn ($q) => $q->where(function ($inner) use ($companyId) {
                $inner->whereNull('company_id')->orWhere('company_id', $companyId);
            }))
            ->where(function ($q) use ($onDate) {
                $q->whereNull('valid_from')->orWhere('valid_from', '<=', $onDate);
            })
            ->where(function ($q) use ($onDate) {
                $q->whereNull('valid_to')->orWhere('valid_to', '>=', $onDate);
            })
            ->orderByDesc('company_id')
            ->orderByDesc('valid_from')
            ->first();

        if ($rule && is_array($rule->flag_overrides)) {
            return array_merge($base, $rule->flag_overrides);
        }

        return $base;
    }
}
