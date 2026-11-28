<?php

namespace App\Workforce;

final class MonthlyLaborBalanceStatus
{
    public const OPEN = 'open';

    public const PROVISIONAL = 'provisional';

    public const NEEDS_REVIEW = 'needs_review';

    public const READY_TO_CLOSE = 'ready_to_close';

    public const CLOSED = 'closed';

    public const OUTDATED = 'outdated';

    public static function label(string $status): string
    {
        return match ($status) {
            self::OPEN => 'Abierto',
            self::PROVISIONAL => 'Provisional',
            self::NEEDS_REVIEW => 'Pendiente de revisión',
            self::READY_TO_CLOSE => 'Listo para cerrar',
            self::CLOSED => 'Cerrado',
            self::OUTDATED => 'Desactualizado',
            default => $status,
        };
    }

    public static function isEditable(string $status): bool
    {
        return ! in_array($status, [self::CLOSED], true);
    }
}
