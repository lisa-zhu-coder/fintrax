<?php

namespace App\Workforce;

/**
 * Intenciones de UI del terminal (botones Llegada / Salida).
 * La máquina de estados las traduce a PunchType según el estado actual.
 */
final class PunchIntent
{
    public const ARRIVAL = 'arrival';
    public const DEPARTURE = 'departure';
    public const DEPARTURE_BREAK = 'departure_break';
    public const DEPARTURE_END = 'departure_end';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::ARRIVAL,
            self::DEPARTURE,
            self::DEPARTURE_BREAK,
            self::DEPARTURE_END,
        ];
    }
}
