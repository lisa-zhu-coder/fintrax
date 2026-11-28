<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WorkforceScheduleTemplate extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'uuid',
        'company_id',
        'store_id',
        'name',
        'schedule_role_id',
        'planned_break_minutes',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'planned_break_minutes' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booting(): void
    {
        static::creating(function (self $template) {
            if (empty($template->uuid)) {
                $template->uuid = (string) Str::uuid();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(WorkforceScheduleRole::class, 'schedule_role_id');
    }

    public function slots(): HasMany
    {
        return $this->hasMany(WorkforceScheduleTemplateSlot::class, 'template_id')->orderBy('sort_order');
    }
}
