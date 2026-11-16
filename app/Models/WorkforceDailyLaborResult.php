<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\DailyLaborResultStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceDailyLaborResult extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_daily_labor_results';

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'employee_id',
        'work_date',
        'workday_id',
        'validation_id',
        'plan_version_id',
        'labor_policy_id',
        'labor_policy_version',
        'contract_assignment_id',
        'contract_profile_id',
        'elapsed_seconds',
        'work_interval_seconds',
        'break_registered_seconds',
        'break_non_computable_seconds',
        'break_computable_seconds',
        'break_unclassified_seconds',
        'computable_seconds',
        'planned_work_seconds',
        'planned_break_seconds',
        'contractual_daily_seconds',
        'contractual_weekly_seconds',
        'contractual_daily_deferred',
        'diff_computable_vs_planned_seconds',
        'diff_computable_vs_contractual_seconds',
        'diff_planned_vs_contractual_seconds',
        'status',
        'is_current',
        'calculation_version',
        'algorithm_version',
        'hours_consolidated',
        'labor_policy_applied',
        'validation_reconciled',
        'has_absence_overlap',
        'review_reasons',
        'intervals_snapshot',
        'breaks_snapshot',
        'absences_snapshot',
        'inputs_snapshot',
        'comparison_flags',
        'calculated_at',
        'calculated_by',
        'supersedes_id',
    ];

    protected $casts = [
        'work_date' => 'date',
        'elapsed_seconds' => 'integer',
        'work_interval_seconds' => 'integer',
        'break_registered_seconds' => 'integer',
        'break_non_computable_seconds' => 'integer',
        'break_computable_seconds' => 'integer',
        'break_unclassified_seconds' => 'integer',
        'computable_seconds' => 'integer',
        'planned_work_seconds' => 'integer',
        'planned_break_seconds' => 'integer',
        'contractual_daily_seconds' => 'integer',
        'contractual_weekly_seconds' => 'integer',
        'contractual_daily_deferred' => 'boolean',
        'diff_computable_vs_planned_seconds' => 'integer',
        'diff_computable_vs_contractual_seconds' => 'integer',
        'diff_planned_vs_contractual_seconds' => 'integer',
        'is_current' => 'boolean',
        'calculation_version' => 'integer',
        'algorithm_version' => 'integer',
        'labor_policy_version' => 'integer',
        'hours_consolidated' => 'boolean',
        'labor_policy_applied' => 'boolean',
        'validation_reconciled' => 'boolean',
        'has_absence_overlap' => 'boolean',
        'review_reasons' => 'array',
        'intervals_snapshot' => 'array',
        'breaks_snapshot' => 'array',
        'absences_snapshot' => 'array',
        'inputs_snapshot' => 'array',
        'comparison_flags' => 'array',
        'calculated_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = DailyLaborResultStatus::NEEDS_REVIEW;
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function workday(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkday::class, 'workday_id');
    }

    public function validation(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkdayValidation::class, 'validation_id');
    }

    public function laborPolicy(): BelongsTo
    {
        return $this->belongsTo(WorkforceLaborPolicy::class, 'labor_policy_id');
    }

    public function contractAssignment(): BelongsTo
    {
        return $this->belongsTo(WorkforceEmployeeContractAssignment::class, 'contract_assignment_id');
    }

    public function contractProfile(): BelongsTo
    {
        return $this->belongsTo(WorkforceContractProfile::class, 'contract_profile_id');
    }

    public function calculatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }

    public function supersededResult(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function statusLabel(): string
    {
        return DailyLaborResultStatus::label((string) $this->status);
    }

    public static function formatSeconds(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        $sign = $seconds < 0 ? '-' : '';
        $abs = abs($seconds);
        $h = intdiv($abs, 3600);
        $m = intdiv($abs % 3600, 60);

        return sprintf('%s%d:%02d', $sign, $h, $m);
    }
}
