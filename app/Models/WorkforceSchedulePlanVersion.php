<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceSchedulePlanVersion extends Model
{
    protected $fillable = [
        'uuid',
        'plan_id',
        'status',
        'version',
        'created_by',
        'published_by',
        'published_at',
        'notes',
        'publish_batch_id',
    ];

    protected $casts = [
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $version) {
            if (empty($version->uuid)) {
                $version->uuid = (string) Str::uuid();
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(WorkforceSchedulePlan::class, 'plan_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(WorkforceScheduleShift::class, 'plan_version_id');
    }

    public function absences(): HasMany
    {
        return $this->hasMany(WorkforceScheduleAbsence::class, 'plan_version_id');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
