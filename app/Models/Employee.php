<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'sort_order',
        'full_name',
        'first_name',
        'last_name',
        'dni',
        'phone',
        'email',
        'street',
        'postal_code',
        'city',
        'birth_date',
        'position',
        'job_position_id',
        'hours',
        'start_date',
        'end_date',
        'social_security',
        'iban',
        'gross_salary',
        'net_salary',
        'additional_hour_rate',
        'shirt_size',
        'blazer_size',
        'pants_size',
        'user_id',
    ];

    protected $casts = [
        'hours' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'birth_date' => 'date',
        'gross_salary' => 'decimal:2',
        'net_salary' => 'decimal:2',
        'additional_hour_rate' => 'decimal:2',
    ];

    /**
     * Evitar error "Unable to cast value to a decimal" cuando hours/gross_salary/net_salary
     * vienen vacíos o no numéricos de la base de datos.
     */
    protected function castAttribute($key, $value)
    {
        if (in_array($key, ['hours', 'gross_salary', 'net_salary', 'additional_hour_rate'], true)) {
            if ($value === '' || $value === null) {
                return null;
            }
            if (is_string($value) && ! is_numeric($value)) {
                return null;
            }
        }

        return parent::castAttribute($key, $value);
    }

    /**
     * Nombre en formato título: primera letra de cada palabra en mayúscula (ej. "LISA ZHU" → "Lisa Zhu").
     */
    public static function normalizeFullName(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_convert_case($collapsed, MB_CASE_TITLE, 'UTF-8');
    }

    public static function composeFullName(string $firstName, string $lastName): string
    {
        return self::normalizeFullName(trim($firstName).' '.trim($lastName));
    }

    /**
     * Los formularios solo editan nombre y apellidos.
     * full_name se reescribe cuando los dos tienen valor; si falta uno, se conserva el anterior.
     *
     * @return array{first_name: ?string, last_name: ?string, full_name?: string}
     */
    public static function officialNameAttributes(?string $firstName, ?string $lastName): array
    {
        $first = self::normalizeNamePart($firstName);
        $last = self::normalizeNamePart($lastName);
        $attributes = [
            'first_name' => $first,
            'last_name' => $last,
        ];
        if ($first !== null && $last !== null) {
            $attributes['full_name'] = self::composeFullName($first, $last);
        }

        return $attributes;
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => self::normalizeFullName($value),
        );
    }

    protected function firstName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => self::normalizeNamePart($value),
        );
    }

    protected function lastName(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => self::normalizeNamePart($value),
        );
    }

    private static function normalizeNamePart(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return self::normalizeFullName($value);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(JobPosition::class, 'job_position_id');
    }

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'employee_store');
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class);
    }

    public function overtimeRecords(): HasMany
    {
        return $this->hasMany(OvertimeRecord::class);
    }

    public function overtimeSettings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(OvertimeSetting::class);
    }

    public function vacationPeriods(): HasMany
    {
        return $this->hasMany(EmployeeVacationPeriod::class);
    }

    public function vacationDays(): HasMany
    {
        return $this->hasMany(EmployeeVacationDay::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function workforcePins(): HasMany
    {
        return $this->hasMany(WorkforceEmployeePin::class);
    }

    public function workforceWorkdays(): HasMany
    {
        return $this->hasMany(WorkforceWorkday::class);
    }
}
