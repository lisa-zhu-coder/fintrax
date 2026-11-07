<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkforceScheduleRole extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'color',
        'default_break_minutes',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'default_break_minutes' => 'integer',
    ];

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'workforce_schedule_role_store', 'schedule_role_id', 'store_id')
            ->withTimestamps();
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(WorkforceScheduleShift::class, 'schedule_role_id');
    }

    public function isAvailableForStore(?int $storeId): bool
    {
        if ($this->stores()->count() === 0) {
            return true;
        }
        if ($storeId === null) {
            return false;
        }

        return $this->stores()->where('stores.id', $storeId)->exists();
    }
}
