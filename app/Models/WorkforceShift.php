<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceShift extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'employee_id',
        'schedule_role_id',
        'plan_version_id',
        'schedule_shift_id',
        'starts_at',
        'ends_at',
        'timezone',
        'status',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $shift) {
            if (empty($shift->uuid)) {
                $shift->uuid = (string) Str::uuid();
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
}
