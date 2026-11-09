<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceLaborPolicy extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_labor_policies';

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'contract_profile_id',
        'version',
        'effective_from',
        'effective_to',
        'is_active',
        'rules',
        'created_by',
        'change_notes',
    ];

    protected $casts = [
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
        'is_active' => 'boolean',
        'rules' => 'array',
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

    public function contractProfile(): BelongsTo
    {
        return $this->belongsTo(WorkforceContractProfile::class, 'contract_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
