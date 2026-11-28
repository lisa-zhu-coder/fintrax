<?php

namespace App\Workforce;

final class ValidationMatchStatus
{
    public const NONE_PLANNED = 'none_planned';

    public const UNMATCHED = 'unmatched';

    public const MATCHED = 'matched';

    public const AMBIGUOUS = 'ambiguous';

    public const CONFIRMED = 'confirmed';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::NONE_PLANNED,
            self::UNMATCHED,
            self::MATCHED,
            self::AMBIGUOUS,
            self::CONFIRMED,
        ];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::NONE_PLANNED => 'Sin turno planificado',
            self::UNMATCHED => 'Sin coincidencia',
            self::MATCHED => 'Asociación clara',
            self::AMBIGUOUS => 'Ambigua — revisión manual',
            self::CONFIRMED => 'Confirmada por responsable',
            default => $status,
        };
    }
}
