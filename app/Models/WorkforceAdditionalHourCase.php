<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\AdditionalHourCaseStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceAdditionalHourCase extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_additional_hour_cases';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'labor_period_id',
        'period_type',
        'period_key',
        'current_proposal_id',
        'current_decision_id',
        'status',
        'lock_version',
        'authorized_seconds',
        'candidate_seconds',
        'diff_seconds',
        'store_ids',
        'detected_at',
        'decided_at',
    ];

    protected $casts = [
        'lock_version' => 'integer',
        'authorized_seconds' => 'integer',
        'candidate_seconds' => 'integer',
        'diff_seconds' => 'integer',
        'store_ids' => 'array',
        'detected_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = AdditionalHourCaseStatus::NONE;
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(WorkforceLaborPeriod::class, 'labor_period_id');
    }

    public function currentProposal(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourProposal::class, 'current_proposal_id');
    }

    public function currentDecision(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourDecision::class, 'current_decision_id');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(WorkforceAdditionalHourProposal::class, 'case_id');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(WorkforceAdditionalHourDecision::class, 'case_id');
    }

    public function statusLabel(): string
    {
        return AdditionalHourCaseStatus::label((string) $this->status);
    }
}
