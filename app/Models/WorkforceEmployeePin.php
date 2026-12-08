<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceEmployeePin extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'employee_id',
        'store_id',
        'pin_hash',
        'pin_encrypted',
        'pin_lookup',
        'pin_key_version',
        'is_active',
        'failed_attempts',
        'locked_until',
        'rotated_at',
        'revoked_at',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'pin_key_version' => 'integer',
        'failed_attempts' => 'integer',
        'locked_until' => 'datetime',
        'rotated_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = [
        'pin_hash',
        'pin_encrypted',
        'pin_lookup',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function isUsable(): bool
    {
        return $this->is_active
            && $this->revoked_at === null
            && ! $this->isLocked();
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
