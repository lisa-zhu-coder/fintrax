<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceWorkdayValidationEvent extends Model
{
    protected $fillable = [
        'validation_id',
        'actor_user_id',
        'action',
        'before',
        'after',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
    ];

    public function validation(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkdayValidation::class, 'validation_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
