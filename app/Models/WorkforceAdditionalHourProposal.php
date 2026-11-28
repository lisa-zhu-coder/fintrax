<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourClassification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceAdditionalHourProposal extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_additional_hour_proposals';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'case_id',
        'labor_period_id',
        'monthly_labor_balance_id',
        'balance_calculation_version',
        'period_type',
        'period_key',
        'proposal_version',
        'is_current',
        'contractual_seconds',
        'computable_seconds',
        'absence_coverage_seconds',
        'diff_seconds',
        'candidate_seconds',
        'status',
        'classification',
        'basis',
        'source_fingerprint',
        'store_ids',
        'store_breakdown',
        'inputs_snapshot',
        'absence_snapshot',
        'review_reasons',
        'attribution_reliable',
        'supersedes_id',
        'detected_by',
        'detected_at',
    ];

    protected $casts = [
        'balance_calculation_version' => 'integer',
        'proposal_version' => 'integer',
        'is_current' => 'boolean',
        'contractual_seconds' => 'integer',
        'computable_seconds' => 'integer',
        'absence_coverage_seconds' => 'integer',
        'diff_seconds' => 'integer',
        'candidate_seconds' => 'integer',
        'store_ids' => 'array',
        'store_breakdown' => 'array',
        'inputs_snapshot' => 'array',
        'absence_snapshot' => 'array',
        'review_reasons' => 'array',
        'attribution_reliable' => 'boolean',
        'detected_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = AdditionalHourCaseStatus::PENDING_REVIEW;
            }
            if (empty($row->classification)) {
                $row->classification = AdditionalHourClassification::PENDING;
            }
        });
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourCase::class, 'case_id');
    }

    public function balance(): BelongsTo
    {
        return $this->belongsTo(WorkforceMonthlyLaborBalance::class, 'monthly_labor_balance_id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(WorkforceAdditionalHourSource::class, 'proposal_id');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(WorkforceAdditionalHourDecision::class, 'proposal_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function statusLabel(): string
    {
        return AdditionalHourCaseStatus::label((string) $this->status);
    }

    public function classificationLabel(): string
    {
        return AdditionalHourClassification::label((string) $this->classification);
    }
}
