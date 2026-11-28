<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceWorkday extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'employee_id',
        'device_id',
        'shift_id',
        'status',
        'opened_at',
        'closed_at',
        'timezone',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $workday) {
            if (empty($workday->uuid)) {
                $workday->uuid = (string) Str::uuid();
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

    public function device(): BelongsTo
    {
        return $this->belongsTo(WorkforceDevice::class, 'device_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(WorkforceShift::class, 'shift_id');
    }

    public function punchEvents(): HasMany
    {
        return $this->hasMany(WorkforcePunchEvent::class, 'workday_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(WorkforcePunchCorrection::class, 'workday_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['working', 'on_break'], true);
    }
}
