<?php

namespace App\Workforce;

/**
 * Estados del resultado diario de cálculo laboral (Fase 4.4.2).
 */
final class DailyLaborResultStatus
{
    /** Cálculo usable para consulta informativa. */
    public const READY = 'ready';

    /** Hay tiempos conocidos, pero faltan clasificaciones o datos. */
    public const PROVISIONAL = 'provisional';

    /** Ambigüedades / fichajes incompletos / sin reconciliar suficiente. */
    public const NEEDS_REVIEW = 'needs_review';

    /** Sustituido por un recálculo posterior. */
    public const OUTDATED = 'outdated';

    /** Reservado: período cerrado (no usado aún en 4.4.2). */
    public const LOCKED = 'locked';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::READY,
            self::PROVISIONAL,
            self::NEEDS_REVIEW,
            self::OUTDATED,
            self::LOCKED,
        ];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::READY => 'Listo',
            self::PROVISIONAL => 'Provisional',
            self::NEEDS_REVIEW => 'Requiere revisión',
            self::OUTDATED => 'Desactualizado',
            self::LOCKED => 'Bloqueado',
            default => $status,
        };
    }

    public static function isCurrentEligible(string $status): bool
    {
        return in_array($status, [self::READY, self::PROVISIONAL, self::NEEDS_REVIEW, self::LOCKED], true);
    }
}
