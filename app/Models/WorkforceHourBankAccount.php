<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Workforce\HourBankAccountStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceHourBankAccount extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_hour_bank_accounts';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'currency_unit',
        'status',
        'lock_version',
    ];

    protected $casts = [
        'lock_version' => 'integer',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
            if (empty($row->status)) {
                $row->status = HourBankAccountStatus::OPEN;
            }
            if (empty($row->currency_unit)) {
                $row->currency_unit = 'seconds';
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(WorkforceHourBankMovement::class, 'account_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(WorkforceHourBankReservation::class, 'account_id');
    }

    public function statusLabel(): string
    {
        return HourBankAccountStatus::label((string) $this->status);
    }

    public function isOpen(): bool
    {
        return $this->status === HourBankAccountStatus::OPEN;
    }
}
