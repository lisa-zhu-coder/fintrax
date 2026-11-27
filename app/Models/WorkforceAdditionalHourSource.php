<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceAdditionalHourSource extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_additional_hour_sources';

    protected $fillable = [
        'proposal_id',
        'company_id',
        'employee_id',
        'store_id',
        'daily_labor_result_id',
        'work_date',
        'computable_seconds',
        'planned_seconds',
        'contractual_seconds',
        'absence_coverage_seconds',
        'contribution_seconds',
        'daily_status',
        'evidence_snapshot',
    ];

    protected $casts = [
        'work_date' => 'date',
        'computable_seconds' => 'integer',
        'planned_seconds' => 'integer',
        'contractual_seconds' => 'integer',
        'absence_coverage_seconds' => 'integer',
        'contribution_seconds' => 'integer',
        'evidence_snapshot' => 'array',
    ];

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourProposal::class, 'proposal_id');
    }

    public function dailyResult(): BelongsTo
    {
        return $this->belongsTo(WorkforceDailyLaborResult::class, 'daily_labor_result_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
