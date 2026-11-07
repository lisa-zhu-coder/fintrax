<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceAbsenceTypeRule extends Model
{
    protected $fillable = [
        'absence_type_id',
        'company_id',
        'valid_from',
        'valid_to',
        'flag_overrides',
        'source_note',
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
}
