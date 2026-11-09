<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WorkforceEmployeeContractAssignment extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_employee_contract_assignments';

    public const KIND_STANDARD = 'standard';

    public const KIND_TEMPORARY = 'temporary';

    public const KIND_RETURN = 'return';

    protected $fillable = [
        'uuid',
        'company_id',
        'employee_id',
        'contract_profile_id',
        'assignment_kind',
        'change_group',
        'valid_from',
        'valid_to',
        'weekly_hours_override',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to' => 'date',
        'weekly_hours_override' => 'float',
    ];

    public function isTemporary(): bool
    {
        return $this->assignment_kind === self::KIND_TEMPORARY;
    }

    public function isReturn(): bool
    {
        return $this->assignment_kind === self::KIND_RETURN;
    }

    public function effectiveWeeklyHours(): ?float
    {
        if ($this->weekly_hours_override !== null) {
            return (float) $this->weekly_hours_override;
        }

        $this->loadMissing('profile');

        return $this->profile?->weekly_hours !== null
            ? (float) $this->profile->weekly_hours
            : null;
    }

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (! $model->uuid) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(WorkforceContractProfile::class, 'contract_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
