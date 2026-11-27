<?php

namespace App\Workforce;

final class HourBankMovementType
{
    public const CREDIT_FROM_AUTHORIZATION = 'credit_from_authorization';

    public const RESERVE_FOR_COMPENSATION = 'reserve_for_compensation';

    public const RELEASE_RESERVATION = 'release_reservation';

    public const CONSUME_COMPENSATION = 'consume_compensation';

    public const ADJUST_CREDIT = 'adjust_credit';

    public const ADJUST_DEBIT = 'adjust_debit';

    public const SETTLE_PAYMENT = 'settle_payment';

    public static function label(string $type): string
    {
        return match ($type) {
            self::CREDIT_FROM_AUTHORIZATION => 'Acreditación desde autorización',
            self::RESERVE_FOR_COMPENSATION => 'Reserva para compensación',
            self::RELEASE_RESERVATION => 'Liberación de reserva',
            self::CONSUME_COMPENSATION => 'Consumo por disfrute',
            self::ADJUST_CREDIT => 'Rectificación (crédito)',
            self::ADJUST_DEBIT => 'Rectificación (débito)',
            self::SETTLE_PAYMENT => 'Liquidación por pago',
            default => $type,
        };
    }
}
