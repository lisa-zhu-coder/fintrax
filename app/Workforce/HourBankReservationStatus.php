<?php

namespace App\Workforce;

final class HourBankReservationStatus
{
    public const RESERVED = 'reserved';

    public const RELEASED = 'released';

    public const CONSUMED = 'consumed';

    public const CANCELLED = 'cancelled';

    public static function label(string $status): string
    {
        return match ($status) {
            self::RESERVED => 'Reservada',
            self::RELEASED => 'Liberada',
            self::CONSUMED => 'Consumida',
            self::CANCELLED => 'Cancelada',
            default => $status,
        };
    }

    public static function isOpen(string $status): bool
    {
        return $status === self::RESERVED;
    }
}
