<?php

namespace App\Workforce;

use Illuminate\Validation\ValidationException;

/**
 * Importe de una liquidación en céntimos enteros.
 * redondeo half-up: (segundos × céntimos_hora + 1800) / 3600.
 */
final class HourSettlementMoney
{
    public static function rateToCents(string $rate): int
    {
        $rate = trim($rate);
        if (! preg_match('/^\d{1,6}(\.\d{1,2})?$/', $rate)) {
            throw ValidationException::withMessages([
                'hourly_rate' => 'El precio por hora debe ser un importe positivo con dos decimales como máximo.',
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) $fraction;
        if ($cents <= 0) {
            throw ValidationException::withMessages([
                'hourly_rate' => 'El precio por hora debe ser mayor que cero.',
            ]);
        }

        return $cents;
    }

    public static function normalizeRate(string $rate): string
    {
        $cents = self::rateToCents($rate);

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public static function amountFromSeconds(int $seconds, string $rate): string
    {
        if ($seconds <= 0) {
            throw ValidationException::withMessages([
                'lines' => 'Las horas a pagar deben ser mayores que cero.',
            ]);
        }

        $product = $seconds * self::rateToCents($rate);
        $cents = intdiv($product + 1800, 3600);

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
};
