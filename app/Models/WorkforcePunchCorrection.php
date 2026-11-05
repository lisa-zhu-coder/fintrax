<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforcePunchCorrection extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'punch_event_id',
        'original_type',
        'original_origin_recorded_at',
        'corrected_type',
        'corrected_origin_recorded_at',
        'action',
        'status',
        'reason',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'original_origin_recorded_at' => 'datetime',
        'corrected_origin_recorded_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $correction) {
            if (empty($correction->uuid)) {
                $correction->uuid = (string) Str::uuid();
            }
        });
    }

    public function punchEvent(): BelongsTo
    {
        return $this->belongsTo(WorkforcePunchEvent::class, 'punch_event_id');
    }
}
