<?php

namespace App\Workforce;

final class LaborPeriodStatus
{
    public const OPEN = 'open';

    public const PENDING_REVIEW = 'pending_review';

    public const READY_TO_CLOSE = 'ready_to_close';

    public const CLOSED = 'closed';

    public const REOPENED = 'reopened';

    public static function label(string $status): string
    {
        return match ($status) {
            self::OPEN => 'Abierto',
            self::PENDING_REVIEW => 'Pendiente de revisión',
            self::READY_TO_CLOSE => 'Listo para cerrar',
            self::CLOSED => 'Cerrado',
            self::REOPENED => 'Reabierto',
            default => $status,
        };
    }

    public static function isClosed(string $status): bool
    {
        return $status === self::CLOSED;
    }
}
