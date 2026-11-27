<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\LaborPeriodStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceLaborPeriod extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_labor_periods';

    protected $fillable = [
        'uuid',
        'company_id',
        'period_type',
        'period_key',
        'starts_on',
        'ends_on',
        'status',
        'closure_version',
        'blocking_reasons',
        'closed_at',
        'closed_by',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
        'snapshot',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'closure_version' => 'integer',
        'blocking_reasons' => 'array',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
        'snapshot' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = LaborPeriodStatus::OPEN;
            }
            if (empty($row->period_type)) {
                $row->period_type = 'calendar_month';
            }
        });
    }

    public function balances(): HasMany
    {
        return $this->hasMany(WorkforceMonthlyLaborBalance::class, 'labor_period_id');
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function statusLabel(): string
    {
        return LaborPeriodStatus::label((string) $this->status);
    }

    public function isClosed(): bool
    {
        return LaborPeriodStatus::isClosed((string) $this->status);
    }
}
