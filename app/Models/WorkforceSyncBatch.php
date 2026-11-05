<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceSyncBatch extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'device_id',
        'events_count',
        'accepted_count',
        'rejected_count',
        'pending_review_count',
        'status',
        'started_at',
        'finished_at',
        'meta',
    ];

    protected $casts = [
        'events_count' => 'integer',
        'accepted_count' => 'integer',
        'rejected_count' => 'integer',
        'pending_review_count' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'meta' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $batch) {
            if (empty($batch->uuid)) {
                $batch->uuid = (string) Str::uuid();
            }
        });
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WorkforceDevice::class, 'device_id');
    }
}
