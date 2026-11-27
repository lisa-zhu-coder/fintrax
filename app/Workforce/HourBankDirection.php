<?php

namespace App\Workforce;

final class HourBankDirection
{
    public const CREDIT = 'credit';

    public const DEBIT = 'debit';

    public const RESERVE = 'reserve';

    public const RELEASE = 'release';

    public const ADJUST = 'adjust';

    public static function label(string $direction): string
    {
        return match ($direction) {
            self::CREDIT => 'Crédito',
            self::DEBIT => 'Débito',
            self::RESERVE => 'Reserva',
            self::RELEASE => 'Liberación',
            self::ADJUST => 'Ajuste',
            default => $direction,
        };
    }
}
