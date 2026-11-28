<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceContractProfile extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    public const TYPE_WEEKLY_HOURS = 'weekly_hours';

    public const TYPE_DISTRIBUTED = 'distributed';

    public const TYPE_IRREGULAR = 'irregular';

    protected $table = 'workforce_contract_profiles';

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'name',
        'code',
        'schedule_type',
        'weekly_hours',
        'weekly_distribution',
        'collective_agreement_ref',
        'notes',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'weekly_hours' => 'float',
        'weekly_distribution' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (! $model->uuid) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(WorkforceEmployeeContractAssignment::class, 'contract_profile_id');
    }

    public function laborPolicies(): HasMany
    {
        return $this->hasMany(WorkforceLaborPolicy::class, 'contract_profile_id');
    }

    public function isFixedDistribution(): bool
    {
        return $this->schedule_type === self::TYPE_DISTRIBUTED;
    }

    public function distributionModeLabel(): string
    {
        return $this->isFixedDistribution() ? 'Fija' : 'Variable';
    }

    public function scheduleTypeLabel(): string
    {
        return match ($this->schedule_type) {
            self::TYPE_DISTRIBUTED => 'Distribución fija',
            self::TYPE_IRREGULAR => 'Variable (irregular)',
            default => 'Variable',
        };
    }

    /**
     * Resumen legible de la distribución semanal (sin jerga técnica).
     */
    public function distributionSummary(): string
    {
        if (! $this->isFixedDistribution()) {
            return 'Sin horario fijo por día';
        }

        $dist = is_array($this->weekly_distribution) ? $this->weekly_distribution : [];
        $labels = [
            'mon' => 'L',
            'tue' => 'M',
            'wed' => 'X',
            'thu' => 'J',
            'fri' => 'V',
            'sat' => 'S',
            'sun' => 'D',
        ];
        $parts = [];
        foreach ($labels as $key => $lab) {
            $hours = $dist[$key] ?? null;
            if ($hours === null || $hours === '' || (float) $hours <= 0) {
                continue;
            }
            $parts[] = $lab.' '.(fmod((float) $hours, 1.0) === 0.0
                ? (string) (int) $hours
                : rtrim(rtrim(number_format((float) $hours, 2, '.', ''), '0'), '.'));
        }

        return $parts === [] ? 'Sin horas por día' : implode(' · ', $parts);
    }

    public function distributionTotalHours(): ?float
    {
        if (! is_array($this->weekly_distribution)) {
            return null;
        }
        $sum = 0.0;
        $any = false;
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $key) {
            if (isset($this->weekly_distribution[$key]) && $this->weekly_distribution[$key] !== null && $this->weekly_distribution[$key] !== '') {
                $sum += (float) $this->weekly_distribution[$key];
                $any = true;
            }
        }

        return $any ? round($sum, 2) : null;
    }
}
