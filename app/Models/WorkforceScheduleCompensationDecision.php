<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceScheduleCompensationDecision extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_schedule_compensation_decisions';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'store_id',
        'week_start',
        'plan_version_id',
        'decision',
        'proposed_seconds',
        'accepted_seconds',
        'proposal_status',
        'ambiguity_reasons',
        'publish_batch_id',
        'reservation_id',
        'decided_by',
        'decided_at',
        'snapshot',
    ];

    protected $casts = [
        'week_start' => 'date',
        'proposed_seconds' => 'integer',
        'accepted_seconds' => 'integer',
        'ambiguity_reasons' => 'array',
        'decided_at' => 'datetime',
        'snapshot' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(WorkforceHourBankReservation::class, 'reservation_id');
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
