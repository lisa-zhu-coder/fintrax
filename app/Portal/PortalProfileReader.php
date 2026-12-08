<?php

namespace App\Portal;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lectura de la ficha propia para Mi perfil.
 * No escribe, no parte full_name y no incluye salarios ni la bolsa de horas.
 */
class PortalProfileReader
{
    /**
     * @return list<array{title: string, items: list<array<string, mixed>>}>
     */
    public function personalGroups(Employee $employee): array
    {
        $first = $this->text($employee->getAttribute('first_name'));
        $last = $this->text($employee->getAttribute('last_name'));
        $identity = [[
            'kind' => 'pair',
            'fields' => [
                $this->field('Nombre', $first, false, 'first_name'),
                $this->field('Apellidos', $last, false, 'last_name'),
            ],
        ]];
        if ($first === null || $last === null) {
            $official = $this->text($employee->full_name);
            if ($official !== null) {
                $identity[] = $this->field('Nombre completo', $official);
            }
            $identity[] = [
                'kind' => 'note',
                'text' => 'El nombre y los apellidos están pendientes de completar en la ficha.',
            ];
        }
        $identity[] = $this->field('Fecha de nacimiento', $this->date($employee->getAttribute('birth_date')), false, 'birth_date');
        $identity[] = $this->field('DNI/NIE', $this->text($employee->getAttribute('dni')), false, 'dni');

        $contact = [
            $this->field('Teléfono', $this->text($employee->getAttribute('phone')), false, 'phone'),
            $this->field('Correo electrónico', $this->text($employee->getAttribute('email')), true, 'email'),
            $this->field('Dirección', $this->address($employee), true, 'address'),
        ];

        return [
            ['title' => 'Identidad', 'items' => $identity],
            ['title' => 'Contacto', 'items' => $contact],
            ['title' => 'Información administrativa', 'items' => [
                $this->field('Nº Seguridad Social', $this->text($employee->getAttribute('social_security')), false, 'social_security'),
            ]],
        ];
    }

    /**
     * @param  Collection<int, mixed>  $stores
     * @return list<array{title: string, items: list<array<string, mixed>>}>
     */
    public function laborGroups(Employee $employee, ?string $company, Collection $stores): array
    {
        $names = $stores->pluck('name')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->map(fn ($name) => trim($name))
            ->values()
            ->all();
        $start = $this->field('Fecha de alta', $this->date($employee->getAttribute('start_date')));
        $hours = $this->field('Jornada semanal', $this->hours($employee->getAttribute('hours')));
        $end = $this->date($employee->getAttribute('end_date'));
        $conditions = [
            $this->field('Puesto de trabajo', $this->text($employee->getAttribute('position')), true),
        ];
        if ($end !== null) {
            $conditions[] = ['kind' => 'pair', 'fields' => [
                $start,
                $this->field('Fecha de finalización', $end),
            ]];
            $conditions[] = $hours;
        } else {
            $conditions[] = ['kind' => 'pair', 'fields' => [$start, $hours]];
        }

        return [
            ['title' => 'Empresa y establecimientos', 'items' => [
                $this->field('Empresa', $this->text($company), true),
                ['kind' => 'tags', 'label' => 'Establecimientos', 'values' => $names],
            ]],
            ['title' => 'Puesto y condiciones laborales', 'items' => $conditions],
        ];
    }

    /**
     * @return array{kind: string, label: string, value: ?string, wrap: bool}
     */
    private function field(string $label, ?string $value, bool $wrap = false, ?string $key = null): array
    {
        return ['kind' => 'field', 'label' => $label, 'value' => $value, 'wrap' => $wrap, 'key' => $key];
    }

    /**
     * @return list<array{label: string, value: ?string}>
     */
    public function uniform(Employee $employee): array
    {
        return [
            ['label' => 'Camiseta', 'value' => $this->text($employee->getAttribute('shirt_size')), 'key' => 'shirt_size'],
            ['label' => 'Blazer', 'value' => $this->text($employee->getAttribute('blazer_size')), 'key' => 'blazer_size'],
            ['label' => 'Pantalón', 'value' => $this->text($employee->getAttribute('pants_size')), 'key' => 'pants_size'],
        ];
    }

    public function username(Employee $employee): ?string
    {
        if ($employee->user_id === null) {
            return null;
        }

        $username = User::query()->whereKey($employee->user_id)->value('username');

        return is_string($username) && $username !== '' ? $username : null;
    }

    public function maskedIban(Employee $employee): ?string
    {
        $compact = $this->compactIban($employee->getAttribute('iban'));
        if ($compact === null) {
            return null;
        }

        $length = strlen($compact);
        if ($length <= 4) {
            return $this->group(str_repeat('•', $length));
        }

        $head = $length >= 8 ? substr($compact, 0, 4) : '';
        $tail = substr($compact, -4);
        $hidden = $length - strlen($head) - 4;

        return $this->group($head.str_repeat('•', $hidden).$tail);
    }

    public function readableIban(Employee $employee): ?string
    {
        $compact = $this->compactIban($employee->getAttribute('iban'));

        return $compact === null ? null : $this->group($compact);
    }

    private function compactIban(mixed $iban): ?string
    {
        if (! is_string($iban)) {
            return null;
        }

        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $iban));

        return $compact === '' ? null : $compact;
    }

    private function group(string $value): string
    {
        return trim(implode(' ', str_split($value, 4)));
    }

    private function address(Employee $employee): ?string
    {
        $parts = array_values(array_filter([
            $this->text($employee->getAttribute('street')),
            $this->text($employee->getAttribute('postal_code')),
            $this->text($employee->getAttribute('city')),
        ]));

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::parse($value->format('Y-m-d'))->format('d/m/Y');
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->format('d/m/Y');
        } catch (\Throwable) {
            return null;
        }
    }

    private function hours(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $formatted.' h semanales';
    }
}
