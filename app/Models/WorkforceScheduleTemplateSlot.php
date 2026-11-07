<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceScheduleTemplateSlot extends Model
{
    protected $fillable = [
        'template_id',
        'starts_at',
        'ends_at',
        'ends_next_day',
        'sort_order',
    ];

    protected $casts = [
        'ends_next_day' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleTemplate::class, 'template_id');
    }
}
