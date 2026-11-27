<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceDevice extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'name',
        'device_uid',
        'theme',
        'status',
        'activation_code_hash',
        'activation_code_encrypted',
        'activation_expires_at',
        'activation_used_at',
        'token_hash',
        'token_hint',
        'activated_at',
        'last_seen_at',
        'last_synced_at',
        'revoked_at',
        'failed_pin_attempts',
        'pin_locked_until',
        'created_by',
        'revoked_by',
    ];

    protected $casts = [
        'activation_expires_at' => 'datetime',
        'activation_used_at' => 'datetime',
        'activated_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'revoked_at' => 'datetime',
        'pin_locked_until' => 'datetime',
        'failed_pin_attempts' => 'integer',
    ];

    protected $hidden = [
        'activation_code_hash',
        'activation_code_encrypted',
        'token_hash',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $device) {
            if (empty($device->uuid)) {
                $device->uuid = (string) Str::uuid();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function workdays(): HasMany
    {
        return $this->hasMany(WorkforceWorkday::class, 'device_id');
    }

    public function punchEvents(): HasMany
    {
        return $this->hasMany(WorkforcePunchEvent::class, 'device_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active'
            && $this->revoked_at === null
            && $this->token_hash !== null;
    }

    public function isPinLocked(): bool
    {
        return $this->pin_locked_until !== null && $this->pin_locked_until->isFuture();
    }
}
