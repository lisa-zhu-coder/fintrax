<?php

namespace App\Workforce;

final class ScheduleCompensationProposalStatus
{
    public const NONE = 'none';

    public const READY = 'ready';

    public const NEEDS_REVIEW = 'needs_review';

    public const INSUFFICIENT = 'insufficient';

    public const BLOCKED = 'blocked';

    public static function label(string $status): string
    {
        return match ($status) {
            self::NONE => 'Sin propuesta',
            self::READY => 'Propuesta lista',
            self::NEEDS_REVIEW => 'Pendiente de revisión',
            self::INSUFFICIENT => 'Saldo insuficiente',
            self::BLOCKED => 'No aplicable',
            default => $status,
        };
    }
}
