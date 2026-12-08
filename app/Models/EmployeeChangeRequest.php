<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeChangeRequest extends Model
{
    use BelongsToCompany;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id',
        'employee_id',
        'requested_by_user_id',
        'field_key',
        'proposed_encrypted',
        'baseline_encrypted',
        'key_version',
        'baseline_key_version',
        'baseline_hmac',
        'status',
        'decided_by_user_id',
        'decided_at',
        'decision_reason_encrypted',
        'cancelled_at',
        'employee_notified_at',
    ];

    protected $hidden = [
        'proposed_encrypted',
        'baseline_encrypted',
        'baseline_hmac',
        'decision_reason_encrypted',
    ];

    protected $casts = [
        'key_version' => 'integer',
        'baseline_key_version' => 'integer',
        'decided_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'employee_notified_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
