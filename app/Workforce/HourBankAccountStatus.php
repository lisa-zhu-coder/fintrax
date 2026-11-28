<?php

namespace App\Workforce;

final class HourBankAccountStatus
{
    public const OPEN = 'open';

    public const FROZEN = 'frozen';

    public const CLOSED = 'closed';

    public static function label(string $status): string
    {
        return match ($status) {
            self::OPEN => 'Abierta',
            self::FROZEN => 'Congelada',
            self::CLOSED => 'Cerrada',
            default => $status,
        };
    }
}
