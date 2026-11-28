<?php

namespace App\Workforce;

final class ValidationStatus
{
    public const PENDING = 'pending';

    public const NO_DISCREPANCY = 'no_discrepancy';

    public const WITH_DIFFERENCES = 'with_differences';

    public const CORRECTION_PENDING = 'correction_pending';

    public const WITH_INCIDENT = 'with_incident';

    public const RECONCILED = 'reconciled';

    public const REOPENED = 'reopened';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::PENDING,
            self::NO_DISCREPANCY,
            self::WITH_DIFFERENCES,
            self::CORRECTION_PENDING,
            self::WITH_INCIDENT,
            self::RECONCILED,
            self::REOPENED,
        ];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::PENDING => 'Pendiente',
            self::NO_DISCREPANCY => 'Sin discrepancias',
            self::WITH_DIFFERENCES => 'Con diferencias',
            self::CORRECTION_PENDING => 'Corrección pendiente',
            self::WITH_INCIDENT => 'Con incidencia',
            self::RECONCILED => 'Conciliada',
            self::REOPENED => 'Reabierta',
            default => $status,
        };
    }

    public static function isTerminalReconciled(string $status): bool
    {
        return $status === self::RECONCILED;
    }
}
