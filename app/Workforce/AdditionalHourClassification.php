<?php

namespace App\Workforce;

final class AdditionalHourClassification
{
    public const PENDING = 'pending';

    public const OVERTIME = 'overtime';

    public const COMPLEMENTARY = 'complementary';

    public const IRREGULAR_DISTRIBUTION = 'irregular_distribution';

    public const OTHER = 'other';

    public static function label(string $value): string
    {
        return match ($value) {
            self::PENDING => 'Pendiente de clasificación',
            self::OVERTIME => 'Horas extraordinarias',
            self::COMPLEMENTARY => 'Horas complementarias',
            self::IRREGULAR_DISTRIBUTION => 'Distribución irregular de jornada',
            self::OTHER => 'Otra situación',
            default => $value,
        };
    }
}
