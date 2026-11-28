<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceAbsenceTypeRule extends Model
{
    protected $fillable = [
        'absence_type_id',
        'company_id',
        'store_id',
        'contract_profile_id',
        'valid_from',
        'valid_to',
        'flag_overrides',
        'source_note',
        'created_by',
        'change_notes',
    ];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to' => 'date',
        'flag_overrides' => 'array',
    ];

    public function absenceType(): BelongsTo
    {
        return $this->belongsTo(WorkforceAbsenceType::class, 'absence_type_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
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
