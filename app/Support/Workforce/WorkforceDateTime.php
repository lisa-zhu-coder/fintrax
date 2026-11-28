<?php

namespace App\Support\Workforce;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * Contrato único de instantes Workforce:
 * - Fichajes: instante real en UTC en BD.
 * - Planificación: hora civil Europe/Madrid (wall-clock) en columnas datetime.
 * - UI: siempre convertir fichajes a la zona del establecimiento (por defecto Europe/Madrid).
 */
final class WorkforceDateTime
{
    public const DEFAULT_TZ = 'Europe/Madrid';

    public static function displayTimezone(?string $timezone = null): string
    {
        $tz = trim((string) $timezone);

        return $tz !== '' ? $tz : self::DEFAULT_TZ;
    }

    public static function instant(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->utc();
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance(CarbonImmutable::parse($value))->utc();
        }

        try {
            $raw = trim((string) $value);
            // ISO con Z u offset → instante inequívoco.
            if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $raw) === 1) {
                return CarbonImmutable::parse($raw)->utc();
            }
            // Naive: se asume UTC (contrato de almacenamiento de fichajes).
            return CarbonImmutable::parse($raw, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Hora civil de planificación (no es un instante UTC).
     */
    public static function civil(mixed $value, ?string $timezone = null): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $tz = self::displayTimezone($timezone);
        try {
            if ($value instanceof CarbonInterface || $value instanceof DateTimeInterface) {
                // Preferir wall-clock guardado: reinterpretar componentes en zona civil.
                $raw = $value instanceof CarbonInterface
                    ? $value->format('Y-m-d H:i:s')
                    : CarbonImmutable::instance($value)->format('Y-m-d H:i:s');

                return CarbonImmutable::parse($raw, $tz);
            }
            $raw = trim((string) $value);
            $raw = str_replace('T', ' ', $raw);
            $raw = preg_replace('/(Z|[+-]\d{2}:?\d{2})$/', '', $raw) ?? $raw;

            return CarbonImmutable::parse(trim($raw), $tz);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function toLocal(mixed $value, ?string $timezone = null): ?CarbonImmutable
    {
        $instant = self::instant($value);
        if (! $instant) {
            return null;
        }

        return $instant->timezone(self::displayTimezone($timezone));
    }

    public static function formatLocal(mixed $value, string $format = 'H:i', ?string $timezone = null): string
    {
        $local = self::toLocal($value, $timezone);

        return $local ? $local->format($format) : '—';
    }

    public static function formatCivil(mixed $value, string $format = 'H:i', ?string $timezone = null): string
    {
        $civil = self::civil($value, $timezone);

        return $civil ? $civil->format($format) : '—';
    }

    public static function toIsoUtc(mixed $value): ?string
    {
        $instant = self::instant($value);

        return $instant ? $instant->format('Y-m-d\TH:i:s\Z') : null;
    }

    /**
     * Interpreta un valor de propuesta UI:
     * - ISO con Z/offset → instante UTC
     * - naive → hora civil del establecimiento → UTC
     */
    public static function proposalToUtc(mixed $value, ?string $timezone = null): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $raw = trim((string) (
            $value instanceof DateTimeInterface
                ? CarbonImmutable::instance($value)->toIso8601String()
                : $value
        ));
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $raw) === 1) {
            return self::instant($raw);
        }

        return self::civil($raw, $timezone)?->utc();
    }

    /**
     * Etiqueta de franja planificada; marca +1d si cruza medianoche civil.
     */
    public static function formatCivilInterval(mixed $start, mixed $end, ?string $timezone = null): string
    {
        $a = self::civil($start, $timezone);
        $b = self::civil($end, $timezone);
        if (! $a || ! $b) {
            return '—';
        }
        $label = $a->format('H:i').'–'.$b->format('H:i');
        if ($b->toDateString() !== $a->toDateString()) {
            $days = $a->startOfDay()->diffInDays($b->startOfDay());
            $label .= ' (+'.$days.'d)';
        }

        return $label;
    }

    public static function formatLocalInterval(mixed $start, mixed $end, ?string $timezone = null): string
    {
        $a = self::toLocal($start, $timezone);
        $b = self::toLocal($end, $timezone);
        if (! $a) {
            return '—';
        }
        if (! $b) {
            return $a->format('H:i').'–…';
        }
        $label = $a->format('H:i').'–'.$b->format('H:i');
        if ($b->toDateString() !== $a->toDateString()) {
            $days = $a->startOfDay()->diffInDays($b->startOfDay());
            $label .= ' (+'.$days.'d)';
        }

        return $label;
    }
}
