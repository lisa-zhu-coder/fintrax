<?php

namespace App\Workforce;

final class AdditionalHourCaseStatus
{
    public const PENDING_REVIEW = 'pending_review';

    public const IN_REVIEW = 'in_review';

    public const AUTHORIZED = 'authorized';

    public const PARTIALLY_AUTHORIZED = 'partially_authorized';

    public const REJECTED = 'rejected';

    public const OUTDATED = 'outdated';

    public const NONE = 'none';

    public static function label(string $status): string
    {
        return match ($status) {
            self::PENDING_REVIEW => 'Pendiente de revisión',
            self::IN_REVIEW => 'En revisión',
            self::AUTHORIZED => 'Autorizado',
            self::PARTIALLY_AUTHORIZED => 'Parcialmente autorizado',
            self::REJECTED => 'Rechazado',
            self::OUTDATED => 'Desactualizado',
            self::NONE => 'Sin horas adicionales',
            default => $status,
        };
    }

    public static function isDecisionable(string $status): bool
    {
        return in_array($status, [self::PENDING_REVIEW, self::IN_REVIEW], true);
    }
}
