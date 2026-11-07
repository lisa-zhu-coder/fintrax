<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceScheduleAbsence extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'plan_version_id',
        'employee_id',
        'absence_type_id',
        'starts_on',
        'ends_on',
        'starts_at',
        'ends_at',
        'coverage_mode',
        'covered_minutes',
        'approval_status',
        'vacation_day_id',
        'notes',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'covered_minutes' => 'integer',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $absence) {
            if (empty($absence->uuid)) {
                $absence->uuid = (string) Str::uuid();
            }
        });
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(WorkforceSchedulePlanVersion::class, 'plan_version_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(WorkforceAbsenceType::class, 'absence_type_id');
    }

    public function vacationDay(): BelongsTo
    {
        return $this->belongsTo(EmployeeVacationDay::class, 'vacation_day_id');
    }
}
