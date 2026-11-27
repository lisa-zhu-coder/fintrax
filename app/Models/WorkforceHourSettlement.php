<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WorkforceHourSettlement extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_hour_settlements';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'store_id',
        'seconds',
        'hourly_rate',
        'amount',
        'payment_method',
        'paid_on',
        'financial_entry_id',
        'cash_wallet_id',
        'bank_account_id',
        'idempotency_key',
        'request_hash',
        'notes',
        'actor_user_id',
    ];

    protected $casts = [
        'seconds' => 'integer',
        'hourly_rate' => 'decimal:2',
        'amount' => 'decimal:2',
        'paid_on' => 'date',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $row) {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WorkforceHourSettlementLine::class, 'settlement_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function financialEntry(): BelongsTo
    {
        return $this->belongsTo(FinancialEntry::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function paymentMethodLabel(): string
    {
        return match ($this->payment_method) {
            'cash' => 'Efectivo',
            'bank' => 'Banco',
            default => (string) $this->payment_method,
        };
    }
}
