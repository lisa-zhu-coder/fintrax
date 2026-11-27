<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\HourBankReservationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceHourBankReservation extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_hour_bank_reservations';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'account_id',
        'store_id',
        'seconds',
        'status',
        'source',
        'planned_on',
        'week_start',
        'schedule_absence_id',
        'plan_version_id',
        'publish_batch_id',
        'reserve_movement_id',
        'release_movement_id',
        'consume_movement_id',
        'lock_version',
        'reason',
        'created_by',
        'enjoyment_evidence',
        'proposal_snapshot',
    ];

    protected $casts = [
        'seconds' => 'integer',
        'planned_on' => 'date',
        'week_start' => 'date',
        'lock_version' => 'integer',
        'enjoyment_evidence' => 'array',
        'proposal_snapshot' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = HourBankReservationStatus::RESERVED;
            }
        });
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WorkforceHourBankAccount::class, 'account_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reserveMovement(): BelongsTo
    {
        return $this->belongsTo(WorkforceHourBankMovement::class, 'reserve_movement_id');
    }

    public function statusLabel(): string
    {
        return HourBankReservationStatus::label((string) $this->status);
    }

    public function isOpen(): bool
    {
        return HourBankReservationStatus::isOpen((string) $this->status);
    }
}
