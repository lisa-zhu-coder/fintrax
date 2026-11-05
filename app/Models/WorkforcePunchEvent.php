<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforcePunchEvent extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'employee_id',
        'device_id',
        'workday_id',
        'type',
        'source',
        'sync_status',
        'idempotency_key',
        'device_sequence',
        'origin_recorded_at',
        'origin_timezone',
        'origin_utc_offset_minutes',
        'server_received_at',
        'server_accepted_at',
        'trusted_server_anchor_at',
        'clock_skew_seconds',
        'clock_anomaly',
        'rejection_code',
        'rejection_message',
        'meta',
    ];

    protected $casts = [
        'device_sequence' => 'integer',
        'origin_recorded_at' => 'datetime',
        'server_received_at' => 'datetime',
        'server_accepted_at' => 'datetime',
        'trusted_server_anchor_at' => 'datetime',
        'clock_skew_seconds' => 'integer',
        'clock_anomaly' => 'boolean',
        'origin_utc_offset_minutes' => 'integer',
        'meta' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $event) {
            if (empty($event->uuid)) {
                $event->uuid = (string) Str::uuid();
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

    public function workday(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkday::class, 'workday_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(WorkforcePunchCorrection::class, 'punch_event_id');
    }
}
