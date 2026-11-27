<?php

namespace App\Workforce;

final class AdditionalHourDecisionType
{
    public const AUTHORIZE = 'authorize';

    public const AUTHORIZE_PARTIAL = 'authorize_partial';

    public const REJECT = 'reject';

    public const START_REVIEW = 'start_review';

    public static function label(string $type): string
    {
        return match ($type) {
            self::AUTHORIZE => 'Autorizar',
            self::AUTHORIZE_PARTIAL => 'Autorizar parcialmente',
            self::REJECT => 'Rechazar',
            self::START_REVIEW => 'Iniciar revisión',
            default => $type,
        };
    }
}
