<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceScheduleShift extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'plan_version_id',
        'store_id',
        'employee_id',
        'schedule_role_id',
        'source_template_id',
        'planned_break_minutes',
        'notes',
    ];

    protected $casts = [
        'planned_break_minutes' => 'integer',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $shift) {
            if (empty($shift->uuid)) {
                $shift->uuid = (string) Str::uuid();
            }
        });
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(WorkforceSchedulePlanVersion::class, 'plan_version_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleRole::class, 'schedule_role_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleTemplate::class, 'source_template_id');
    }

    public function slots(): HasMany
    {
        return $this->hasMany(WorkforceScheduleShiftSlot::class, 'schedule_shift_id')->orderBy('sort_order')->orderBy('starts_at');
    }

    public function isUnassigned(): bool
    {
        return $this->employee_id === null;
    }

    public function plannedMinutes(): int
    {
        $total = 0;
        foreach ($this->slots as $slot) {
            if ($slot->starts_at && $slot->ends_at) {
                $total += max(0, (int) $slot->starts_at->diffInMinutes($slot->ends_at, true));
            }
        }

        return max(0, $total - (int) $this->planned_break_minutes);
    }
}
