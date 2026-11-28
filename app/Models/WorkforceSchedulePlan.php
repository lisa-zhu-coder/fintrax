<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceSchedulePlan extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'period_start',
        'period_end',
        'timezone',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $plan) {
            if (empty($plan->uuid)) {
                $plan->uuid = (string) Str::uuid();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(WorkforceSchedulePlanVersion::class, 'plan_id');
    }

    public function draftVersion(): ?WorkforceSchedulePlanVersion
    {
        return $this->versions()->where('status', 'draft')->orderByDesc('version')->first();
    }

    public function publishedVersion(): ?WorkforceSchedulePlanVersion
    {
        return $this->versions()->where('status', 'published')->orderByDesc('version')->first();
    }
}
