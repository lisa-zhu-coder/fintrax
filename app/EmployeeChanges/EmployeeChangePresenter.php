<?php

namespace App\EmployeeChanges;

use App\Models\EmployeeChangeRequest;
use Carbon\CarbonImmutable;

/**
 * Textos de la solicitud para el móvil. No descifra ni escribe.
 */
final class EmployeeChangePresenter
{
    public const BASELINE_MISSING = 'Valor anterior no disponible';

    /** @var list<string> */
    private const SENSITIVE = [
        EmployeeChangeFields::DNI,
        EmployeeChangeFields::SOCIAL_SECURITY,
        EmployeeChangeFields::IBAN,
    ];

    public function label(string $field): string
    {
        return match ($field) {
            EmployeeChangeFields::FIRST_NAME => 'Nombre',
            EmployeeChangeFields::LAST_NAME => 'Apellidos',
            EmployeeChangeFields::BIRTH_DATE => 'Fecha de nacimiento',
            EmployeeChangeFields::DNI => 'DNI/NIE',
            EmployeeChangeFields::PHONE => 'Teléfono',
            EmployeeChangeFields::EMAIL => 'Correo electrónico',
            EmployeeChangeFields::ADDRESS => 'Dirección',
            EmployeeChangeFields::SOCIAL_SECURITY => 'Nº Seguridad Social',
            EmployeeChangeFields::IBAN => 'IBAN',
            EmployeeChangeFields::SHIRT_SIZE => 'Camiseta',
            EmployeeChangeFields::BLAZER_SIZE => 'Blazer',
            EmployeeChangeFields::PANTS_SIZE => 'Pantalón',
            default => 'Dato',
        };
    }

    public function status(string $status): string
    {
        return match ($status) {
            EmployeeChangeRequest::PENDING => 'Pendiente',
            EmployeeChangeRequest::APPROVED => 'Aprobada',
            EmployeeChangeRequest::REJECTED => 'Rechazada',
            EmployeeChangeRequest::CANCELLED => 'Cancelada',
            default => 'Pendiente',
        };
    }

    public function sensitive(string $field): bool
    {
        return in_array($field, self::SENSITIVE, true);
    }

    public function section(string $field): string
    {
        return match ($field) {
            EmployeeChangeFields::IBAN => 'portal.perfil.banco',
            EmployeeChangeFields::SHIRT_SIZE, EmployeeChangeFields::BLAZER_SIZE, EmployeeChangeFields::PANTS_SIZE => 'portal.perfil.uniforme',
            default => 'portal.perfil.personal',
        };
    }

    public function inputType(string $field): string
    {
        return match ($field) {
            EmployeeChangeFields::BIRTH_DATE => 'date',
            EmployeeChangeFields::EMAIL => 'email',
            EmployeeChangeFields::PHONE => 'tel',
            default => 'text',
        };
    }

    public function baseline(string $field, bool $available, mixed $value, bool $maskSensitive = false): string
    {
        if (! $available) {
            return self::BASELINE_MISSING;
        }

        return $this->show($field, $value, $maskSensitive);
    }

    public function show(string $field, mixed $value, bool $maskSensitive = false): string
    {
        if ($this->blank($value)) {
            return 'Sin dato';
        }
        if ($maskSensitive && $this->sensitive($field)) {
            return $this->mask($value);
        }
        if ($field === EmployeeChangeFields::BIRTH_DATE && is_string($value)) {
            return CarbonImmutable::parse($value, 'Europe/Madrid')->format('d/m/Y');
        }
        if ($field === EmployeeChangeFields::ADDRESS && is_array($value)) {
            $parts = array_values(array_filter([
                $value['street'] ?? null,
                $value['postal_code'] ?? null,
                $value['city'] ?? null,
            ], fn ($part) => is_string($part) && $part !== ''));

            return $parts === [] ? 'Sin dato' : implode(', ', $parts);
        }

        return is_string($value) ? $value : 'Sin dato';
    }

    public function when(?\DateTimeInterface $moment): ?string
    {
        return $moment?->format('d/m/Y');
    }

    private function blank(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (! is_array($value)) {
            return false;
        }

        return array_filter($value, fn ($part) => is_string($part) && $part !== '') === [];
    }

    private function mask(mixed $value): string
    {
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', is_string($value) ? $value : ''));
        if ($compact === '') {
            return 'Sin dato';
        }
        $tail = substr($compact, -4);

        return '•••• '.$tail;
    }
}
