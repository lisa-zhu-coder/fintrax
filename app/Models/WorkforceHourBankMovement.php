<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\HourBankDirection;
use App\Workforce\HourBankMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceHourBankMovement extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_hour_bank_movements';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'account_id',
        'store_id',
        'direction',
        'movement_type',
        'seconds',
        'available_delta_seconds',
        'reserved_delta_seconds',
        'effective_on',
        'source_type',
        'source_id',
        'source_fingerprint',
        'idempotency_key',
        'reservation_id',
        'related_movement_id',
        'labor_period_id',
        'conversion_factor',
        'reason',
        'actor_user_id',
        'recorded_at',
        'snapshot',
    ];

    protected $casts = [
        'seconds' => 'integer',
        'available_delta_seconds' => 'integer',
        'reserved_delta_seconds' => 'integer',
        'effective_on' => 'date',
        'conversion_factor' => 'float',
        'recorded_at' => 'datetime',
        'snapshot' => 'array',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });

        // Ledger inmutable: bloquear updates/deletes de negocio.
        static::updating(function () {
            throw new \RuntimeException('Los movimientos de bolsa son inmutables.');
        });
        static::deleting(function () {
            throw new \RuntimeException('Los movimientos de bolsa no se pueden eliminar.');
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

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(WorkforceHourBankReservation::class, 'reservation_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function typeLabel(): string
    {
        return HourBankMovementType::label((string) $this->movement_type);
    }

    public function directionLabel(): string
    {
        return HourBankDirection::label((string) $this->direction);
    }
}
