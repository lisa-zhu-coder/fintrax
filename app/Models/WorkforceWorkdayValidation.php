<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\ValidationMatchStatus;
use App\Workforce\ValidationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceWorkdayValidation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'employee_id',
        'work_date',
        'workday_id',
        'plan_version_id',
        'time_control_config_id',
        'status',
        'match_status',
        'matched_schedule_shift_ids',
        'confirmed_schedule_shift_ids',
        'proposal_intervals',
        'proposal_breaks',
        'proposal_rule_meta',
        'planned_snapshot',
        'duration_seconds',
        'incident_flags',
        'notes',
        'proposed_by',
        'proposed_at',
        'reconciled_by',
        'reconciled_at',
        'reopened_by',
        'reopened_at',
        'reopen_reason',
        'lock_version',
    ];

    protected $casts = [
        'work_date' => 'date',
        'matched_schedule_shift_ids' => 'array',
        'confirmed_schedule_shift_ids' => 'array',
        'proposal_intervals' => 'array',
        'proposal_breaks' => 'array',
        'proposal_rule_meta' => 'array',
        'planned_snapshot' => 'array',
        'incident_flags' => 'array',
        'proposed_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'reopened_at' => 'datetime',
        'lock_version' => 'integer',
        'duration_seconds' => 'integer',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = ValidationStatus::PENDING;
            }
            if (empty($row->match_status)) {
                $row->match_status = ValidationMatchStatus::UNMATCHED;
            }
        });
    }

    public function workday(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkday::class, 'workday_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(WorkforceSchedulePlanVersion::class, 'plan_version_id');
    }

    public function timeControlConfig(): BelongsTo
    {
        return $this->belongsTo(WorkforceTimeControlConfig::class, 'time_control_config_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkforceWorkdayValidationEvent::class, 'validation_id')->orderBy('id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function statusLabel(): string
    {
        return ValidationStatus::label((string) $this->status);
    }

    public function matchStatusLabel(): string
    {
        return ValidationMatchStatus::label((string) $this->match_status);
    }
}
