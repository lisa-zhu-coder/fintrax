<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\CorrectionAction;
use App\Workforce\CorrectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforcePunchCorrection extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'uuid',
        'company_id',
        'workday_id',
        'store_id',
        'employee_id',
        'punch_event_id',
        'original_type',
        'original_origin_recorded_at',
        'corrected_type',
        'corrected_origin_recorded_at',
        'action',
        'status',
        'reason',
        'notes',
        'resolution_notes',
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
            if (empty($correction->status)) {
                $correction->status = CorrectionStatus::PENDING;
            }
        });
    }

    public function punchEvent(): BelongsTo
    {
        return $this->belongsTo(WorkforcePunchEvent::class, 'punch_event_id');
    }

    public function workday(): BelongsTo
    {
        return $this->belongsTo(WorkforceWorkday::class, 'workday_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === CorrectionStatus::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === CorrectionStatus::APPROVED;
    }

    public function actionLabel(): string
    {
        return CorrectionAction::label((string) $this->action);
    }

    public function statusLabel(): string
    {
        return CorrectionStatus::label((string) $this->status);
    }
}
