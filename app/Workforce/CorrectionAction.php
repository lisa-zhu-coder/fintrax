<?php

namespace App\Workforce;

final class CorrectionAction
{
    /** Alta de fichaje omitido (sin evento original). */
    public const INSERT = 'insert';

    /** Corrección de fecha/hora (y opcionalmente tipo) de un evento existente. */
    public const AMEND = 'amend';

    /** Anulación lógica: el original permanece, no cuenta en la secuencia efectiva. */
    public const VOID = 'void';

    /** Aceptar un evento offline pending_review / con anomalía (sin mutar el original). */
    public const ACCEPT_PENDING = 'accept_pending';

    /** Rechazar en la capa efectiva un evento offline pending_review (sin borrarlo). */
    public const REJECT_PENDING = 'reject_pending';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::INSERT,
            self::AMEND,
            self::VOID,
            self::ACCEPT_PENDING,
            self::REJECT_PENDING,
        ];
    }

    /** Acciones que requieren evento original. */
    public static function requiresEvent(string $action): bool
    {
        return in_array($action, [
            self::AMEND,
            self::VOID,
            self::ACCEPT_PENDING,
            self::REJECT_PENDING,
        ], true);
    }

    public static function label(string $action): string
    {
        return match ($action) {
            self::INSERT => 'Añadir fichaje omitido',
            self::AMEND => 'Corregir fecha/hora',
            self::VOID => 'Anular evento',
            self::ACCEPT_PENDING => 'Aceptar fichaje offline/anomalía',
            self::REJECT_PENDING => 'Rechazar fichaje offline/anomalía',
            default => $action,
        };
    }
}
