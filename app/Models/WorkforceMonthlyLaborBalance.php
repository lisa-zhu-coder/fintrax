<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\MonthlyLaborBalanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceMonthlyLaborBalance extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_monthly_labor_balances';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'labor_period_id',
        'period_type',
        'period_key',
        'starts_on',
        'ends_on',
        'labor_policy_id',
        'labor_policy_version',
        'contractual_seconds',
        'contractual_resolved',
        'planned_seconds',
        'registered_seconds',
        'validated_seconds',
        'computable_seconds',
        'absence_included_seconds',
        'absence_excluded_seconds',
        'absence_neutral_seconds',
        'absence_coverage_seconds',
        'diff_computable_vs_contractual_seconds',
        'diff_planned_vs_contractual_seconds',
        'diff_computable_vs_planned_seconds',
        'pending_days',
        'ambiguous_days',
        'ready_days',
        'store_ids',
        'store_breakdown',
        'weekly_breakdown',
        'daily_result_ids',
        'review_reasons',
        'absence_snapshot',
        'inputs_snapshot',
        'status',
        'is_current',
        'calculation_version',
        'algorithm_version',
        'calculated_at',
        'calculated_by',
        'supersedes_id',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'labor_policy_version' => 'integer',
        'contractual_seconds' => 'integer',
        'contractual_resolved' => 'boolean',
        'planned_seconds' => 'integer',
        'registered_seconds' => 'integer',
        'validated_seconds' => 'integer',
        'computable_seconds' => 'integer',
        'absence_included_seconds' => 'integer',
        'absence_excluded_seconds' => 'integer',
        'absence_neutral_seconds' => 'integer',
        'absence_coverage_seconds' => 'integer',
        'diff_computable_vs_contractual_seconds' => 'integer',
        'diff_planned_vs_contractual_seconds' => 'integer',
        'diff_computable_vs_planned_seconds' => 'integer',
        'pending_days' => 'integer',
        'ambiguous_days' => 'integer',
        'ready_days' => 'integer',
        'store_ids' => 'array',
        'store_breakdown' => 'array',
        'weekly_breakdown' => 'array',
        'daily_result_ids' => 'array',
        'review_reasons' => 'array',
        'absence_snapshot' => 'array',
        'inputs_snapshot' => 'array',
        'is_current' => 'boolean',
        'calculation_version' => 'integer',
        'algorithm_version' => 'integer',
        'calculated_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = MonthlyLaborBalanceStatus::OPEN;
            }
            if (empty($row->period_type)) {
                $row->period_type = 'calendar_month';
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

    public function calculatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }

    public function statusLabel(): string
    {
        return MonthlyLaborBalanceStatus::label((string) $this->status);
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
