<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceStoreOperatingHours extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_store_operating_hours';

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'version',
        'effective_from',
        'effective_to',
        'is_active',
        'opening_time',
        'closing_time',
        'closes_next_day',
        'operational_day_start',
        'timezone',
        'created_by',
        'change_notes',
    ];

    protected $casts = [
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
        'is_active' => 'boolean',
        'closes_next_day' => 'boolean',
        'version' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (! $model->uuid) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function openingTimeHm(): ?string
    {
        return $this->formatHm($this->opening_time);
    }

    public function closingTimeHm(): ?string
    {
        return $this->formatHm($this->closing_time);
    }

    public function operationalDayStartHm(): ?string
    {
        return $this->formatHm($this->operational_day_start);
    }

    private function formatHm(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $raw = (string) $value;
        if (preg_match('/^(\d{2}:\d{2})/', $raw, $m)) {
            return $m[1];
        }

        return null;
    }
}
