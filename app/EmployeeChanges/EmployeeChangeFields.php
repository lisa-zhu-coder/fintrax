<?php

namespace App\EmployeeChanges;

use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * Lista cerrada de datos que una empleada puede proponer.
 * La traducción a columnas vive aquí: el cliente no elige columnas.
 */
final class EmployeeChangeFields
{
    public const FIRST_NAME = 'first_name';

    public const LAST_NAME = 'last_name';

    public const BIRTH_DATE = 'birth_date';

    public const DNI = 'dni';

    public const PHONE = 'phone';

    public const EMAIL = 'email';

    public const ADDRESS = 'address';

    public const SOCIAL_SECURITY = 'social_security';

    public const IBAN = 'iban';

    public const SHIRT_SIZE = 'shirt_size';

    public const BLAZER_SIZE = 'blazer_size';

    public const PANTS_SIZE = 'pants_size';

    /** @var list<string> */
    public const KEYS = [
        self::FIRST_NAME,
        self::LAST_NAME,
        self::BIRTH_DATE,
        self::DNI,
        self::PHONE,
        self::EMAIL,
        self::ADDRESS,
        self::SOCIAL_SECURITY,
        self::IBAN,
        self::SHIRT_SIZE,
        self::BLAZER_SIZE,
        self::PANTS_SIZE,
    ];

    /** @var list<string> */
    private const REJECTED = [
        'full_name', 'position', 'job_position_id', 'hours', 'start_date', 'end_date',
        'gross_salary', 'net_salary', 'additional_hour_rate', 'user_id', 'company_id',
        'password', 'pin', 'store_ids', 'stores', 'role', 'role_id',
    ];

    public function assertAllowed(string $field): void
    {
        if (! in_array($field, self::KEYS, true) || in_array($field, self::REJECTED, true)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'Ese dato no se puede solicitar.');
        }
    }

    public function reviewPermission(string $field): string
    {
        $this->assertAllowed($field);

        return match ($field) {
            self::IBAN => EmployeeChangePermissions::BANK_REVIEW,
            self::SHIRT_SIZE, self::BLAZER_SIZE, self::PANTS_SIZE => EmployeeChangePermissions::UNIFORM_REVIEW,
            default => EmployeeChangePermissions::PERSONAL_REVIEW,
        };
    }

    public function companyPermission(string $field): string
    {
        $this->assertAllowed($field);

        return match ($field) {
            self::IBAN => EmployeeChangePermissions::BANK_COMPANY,
            self::SHIRT_SIZE, self::BLAZER_SIZE, self::PANTS_SIZE => EmployeeChangePermissions::UNIFORM_COMPANY,
            default => EmployeeChangePermissions::PERSONAL_COMPANY,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesFor(Employee $employee, string $field, mixed $canonical): array
    {
        $this->assertAllowed($field);

        if ($field === self::FIRST_NAME || $field === self::LAST_NAME) {
            return Employee::officialNameAttributes(
                $field === self::FIRST_NAME ? $this->asString($canonical) : $employee->getAttribute('first_name'),
                $field === self::LAST_NAME ? $this->asString($canonical) : $employee->getAttribute('last_name'),
            );
        }

        if ($field === self::ADDRESS) {
            $parts = is_array($canonical) ? $canonical : [];

            return [
                'street' => $this->emptyToNull($parts['street'] ?? null),
                'postal_code' => $this->emptyToNull($parts['postal_code'] ?? null),
                'city' => $this->emptyToNull($parts['city'] ?? null),
            ];
        }

        return [$field => $this->emptyToNull($this->asString($canonical))];
    }

    public function official(Employee $employee, string $field): mixed
    {
        $this->assertAllowed($field);

        return match ($field) {
            self::FIRST_NAME, self::LAST_NAME => $this->name($employee->getAttribute($field)),
            self::BIRTH_DATE => $this->date($employee->getAttribute('birth_date')),
            self::DNI => $this->identity($employee->getAttribute('dni')),
            self::PHONE => $this->phone($employee->getAttribute('phone')),
            self::EMAIL => $this->email($employee->getAttribute('email')),
            self::ADDRESS => [
                'street' => $this->text($employee->getAttribute('street')),
                'postal_code' => $this->text($employee->getAttribute('postal_code')),
                'city' => $this->text($employee->getAttribute('city')),
            ],
            self::SOCIAL_SECURITY => $this->digits($employee->getAttribute('social_security')),
            self::IBAN => $this->iban($employee->getAttribute('iban')),
            default => $this->text($employee->getAttribute($field)),
        };
    }

    public function proposed(string $field, mixed $input): mixed
    {
        $this->assertAllowed($field);

        return match ($field) {
            self::FIRST_NAME, self::LAST_NAME => $this->requireName($input),
            self::BIRTH_DATE => $this->requireDate($input),
            self::DNI => $this->requireDni($input),
            self::PHONE => $this->requirePhone($input),
            self::EMAIL => $this->requireEmail($input),
            self::ADDRESS => $this->requireAddress($input),
            self::SOCIAL_SECURITY => $this->requireSocialSecurity($input),
            self::IBAN => $this->requireIban($input),
            default => $this->requireSize($input),
        };
    }

    public function same(mixed $left, mixed $right): bool
    {
        return json_encode($left, JSON_UNESCAPED_UNICODE) === json_encode($right, JSON_UNESCAPED_UNICODE);
    }

    public function pack(string $field, mixed $canonical): string
    {
        $encoded = json_encode(
            ['field' => $field, 'value' => $canonical],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        return $encoded;
    }

    /**
     * @return list<string>
     */
    public function needles(mixed $canonical): array
    {
        $values = is_array($canonical) ? array_values($canonical) : [$canonical];
        $needles = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $text = mb_strtolower(trim($value));
            if (mb_strlen($text) >= 5) {
                $needles[] = $text;
            }
        }

        return $needles;
    }

    public function looksLikeSecret(string $text): bool
    {
        if (preg_match('/\d{10,}/', $text) === 1) {
            return true;
        }

        if (preg_match_all('/[A-Za-z0-9]{15,34}/', $text, $ibans) === false) {
            return false;
        }
        foreach ($ibans[0] as $token) {
            if ($this->ibanChecksum($token)) {
                return true;
            }
        }

        if (preg_match_all('/\b[XYZ\d]\d{7}[A-Za-z]\b/i', $text, $documents) < 1) {
            return false;
        }
        foreach ($documents[0] as $token) {
            if ($this->dniChecksum($token)) {
                return true;
            }
        }

        return false;
    }

    private function requireName(mixed $input): string
    {
        $name = $this->name(is_string($input) ? $input : null);
        if ($name === null || mb_strlen($name) > 120) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El nombre no es válido.');
        }

        return $name;
    }

    private function requireDate(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        if (! is_string($input)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La fecha de nacimiento no es válida.');
        }
        try {
            $date = CarbonImmutable::parse($input, 'Europe/Madrid')->startOfDay();
        } catch (\Throwable) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La fecha de nacimiento no es válida.');
        }
        $today = CarbonImmutable::now('Europe/Madrid')->startOfDay();
        $oldest = CarbonImmutable::parse('1900-01-01', 'Europe/Madrid')->startOfDay();
        if ($date->lt($oldest) || $date->gt($today)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La fecha de nacimiento no es válida.');
        }

        return $date->toDateString();
    }

    private function requireDni(mixed $input): string
    {
        $value = $this->identity(is_string($input) ? $input : null);
        if ($value === null || ! $this->dniChecksum($value)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El DNI o NIE no es válido.');
        }

        return $value;
    }

    private function requirePhone(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        $value = $this->phone(is_string($input) ? $input : null);
        $digits = preg_replace('/\D/', '', (string) $value);
        if ($value === null || preg_match('/^[0-9+().\s-]{6,30}$/', $value) !== 1 || strlen((string) $digits) < 6) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El teléfono no es válido.');
        }

        return $value;
    }

    private function requireEmail(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        $value = $this->email(is_string($input) ? $input : null);
        if ($value === null || filter_var($value, FILTER_VALIDATE_EMAIL) === false || mb_strlen($value) > 255) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El correo no es válido.');
        }

        return $value;
    }

    /**
     * @return array{street: ?string, postal_code: ?string, city: ?string}
     */
    private function requireAddress(mixed $input): array
    {
        if (! is_array($input)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La dirección no es válida.');
        }
        $unknown = array_diff(array_keys($input), ['street', 'postal_code', 'city']);
        if ($unknown !== []) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La dirección no es válida.');
        }
        $street = $this->text($input['street'] ?? null);
        $postal = $this->text($input['postal_code'] ?? null);
        $city = $this->text($input['city'] ?? null);
        if (($street !== null && mb_strlen($street) > 255)
            || ($postal !== null && mb_strlen($postal) > 10)
            || ($city !== null && mb_strlen($city) > 255)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La dirección no es válida.');
        }

        return ['street' => $street, 'postal_code' => $postal, 'city' => $city];
    }

    private function requireSocialSecurity(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        $value = $this->digits(is_string($input) ? $input : null);
        if ($value === null || strlen($value) < 8 || strlen($value) > 32 || preg_match('/^\d+$/', $value) !== 1) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El número de la Seguridad Social no es válido.');
        }

        return $value;
    }

    private function requireIban(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        $value = $this->iban(is_string($input) ? $input : null);
        if ($value === null || ! $this->ibanChecksum($value)) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'El IBAN no es válido.');
        }

        return $value;
    }

    private function requireSize(mixed $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }
        $value = $this->text(is_string($input) ? $input : null);
        if ($value === null || mb_strlen($value) > 50) {
            throw new EmployeeChangeException(EmployeeChangeException::INVALID, 'La talla no es válida.');
        }

        return $value;
    }

    private function name(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }
        $normalized = Employee::normalizeFullName($text);

        return $normalized === '' ? null : $normalized;
    }

    private function identity(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }
        $compact = strtoupper((string) preg_replace('/[\s-]/', '', $text));

        return $compact === '' ? null : $compact;
    }

    private function phone(mixed $value): ?string
    {
        return $this->text($value);
    }

    private function email(mixed $value): ?string
    {
        $text = $this->text($value);

        return $text === null ? null : mb_strtolower($text);
    }

    private function digits(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }
        $digits = preg_replace('/[\s-]/', '', $text);

        return $digits === '' ? null : $digits;
    }

    private function iban(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $text));

        return $compact === '' ? null : $compact;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, 'Europe/Madrid')->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $text = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';

        return $text === '' ? null : $text;
    }

    private function emptyToNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function asString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function dniChecksum(string $value): bool
    {
        $value = strtoupper($value);
        $letters = 'TRWAGMYFPDXBNJZSQVHLCKE';
        if (preg_match('/^\d{8}[A-Z]$/', $value) === 1) {
            $number = (int) substr($value, 0, 8);

            return $value[8] === $letters[$number % 23];
        }
        if (preg_match('/^[XYZ]\d{7}[A-Z]$/', $value) !== 1) {
            return false;
        }
        $prefix = ['X' => '0', 'Y' => '1', 'Z' => '2'][$value[0]];
        $number = (int) ($prefix.substr($value, 1, 7));

        return $value[8] === $letters[$number % 23];
    }

    private function ibanChecksum(string $value): bool
    {
        $value = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $value) !== 1) {
            return false;
        }
        $rearranged = substr($value, 4).substr($value, 0, 4);
        $numeric = '';
        foreach (str_split($rearranged) as $character) {
            $numeric .= ctype_alpha($character) ? (string) (ord($character) - 55) : $character;
        }
        $remainder = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $remainder = (int) (($remainder.$chunk) % 97);
        }

        return $remainder === 1;
    }
}
