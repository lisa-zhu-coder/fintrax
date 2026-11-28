<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortalAccessToken extends Model
{
    public const PURPOSE_INVITE = 'invite';

    public const PURPOSE_RECOVERY = 'recovery';

    protected $fillable = [
        'user_id',
        'employee_id',
        'company_id',
        'purpose',
        'token_hash',
        'expires_at',
        'consumed_at',
        'created_by',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
