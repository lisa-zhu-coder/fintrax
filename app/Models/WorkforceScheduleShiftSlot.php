<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceScheduleShiftSlot extends Model
{
    protected $fillable = [
        'schedule_shift_id',
        'starts_at',
        'ends_at',
        'sort_order',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'sort_order' => 'integer',
    ];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleShift::class, 'schedule_shift_id');
    }
}
