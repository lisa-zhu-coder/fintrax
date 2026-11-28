<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\AdditionalHourCaseStatus;
use App\Workforce\AdditionalHourDecisionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceAdditionalHourDecision extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_additional_hour_decisions';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'case_id',
        'proposal_id',
        'labor_period_id',
        'decision_type',
        'resulting_status',
        'proposed_seconds',
        'authorized_seconds',
        'classification',
        'compensation_eligible',
        'classified_by',
        'classified_at',
        'classification_reason',
        'reason',
        'decided_by',
        'decided_at',
        'case_lock_version',
        'proposal_version',
        'source_fingerprint',
        'idempotency_key',
        'request_hash',
        'snapshot',
    ];

    protected $casts = [
        'proposed_seconds' => 'integer',
        'authorized_seconds' => 'integer',
        'compensation_eligible' => 'boolean',
        'classified_at' => 'datetime',
        'decided_at' => 'datetime',
        'case_lock_version' => 'integer',
        'proposal_version' => 'integer',
        'snapshot' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourCase::class, 'case_id');
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourProposal::class, 'proposal_id');
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function decisionLabel(): string
    {
        return AdditionalHourDecisionType::label((string) $this->decision_type);
    }

    public function resultingStatusLabel(): string
    {
        return AdditionalHourCaseStatus::label((string) $this->resulting_status);
    }
}
