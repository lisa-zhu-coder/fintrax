<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkforceHourSettlementLine extends Model
{
    protected $table = 'workforce_hour_settlement_lines';

    protected $fillable = [
        'settlement_id',
        'decision_id',
        'seconds',
        'origin',
        'labor_period_id',
        'period_key',
    ];

    protected $casts = [
        'seconds' => 'integer',
    ];

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(WorkforceHourSettlement::class, 'settlement_id');
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(WorkforceAdditionalHourDecision::class, 'decision_id');
    }
}
