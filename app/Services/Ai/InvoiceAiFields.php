<?php

namespace App\Services\Ai;

use Carbon\Carbon;

class InvoiceAiFields
{
    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *     date: ?string,
     *     invoice_number: ?string,
     *     supplier_name: ?string,
     *     supplier_cif: ?string,
     *     total_amount: ?float,
     *     payment_method: ?string,
     *     status: string,
     *     details: ?string
     * }
     */
    public static function fromModel(array $raw): array
    {
        $payment = self::payment($raw['payment_method'] ?? null);
        $status = self::text($raw['status'] ?? null);
        $status = $status === null ? null : mb_strtolower($status);
        $status = in_array($status, ['pendiente', 'pagada'], true) ? $status : 'pendiente';

        return [
            'date' => self::date($raw['date'] ?? null),
            'invoice_number' => self::limit($raw['invoice_number'] ?? null, 255),
            'supplier_name' => self::limit($raw['supplier_name'] ?? null, 255),
            'supplier_cif' => self::cif($raw['supplier_cif'] ?? null),
            'total_amount' => self::amount($raw['total_amount'] ?? null),
            'payment_method' => $payment,
            'status' => $status,
            'details' => self::limit($raw['details'] ?? null, 2000),
        ];
    }

    private static function date(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!d.m.Y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $text);
            } catch (\Throwable) {
                continue;
            }
            if ($parsed !== false) {
                return $parsed->toDateString();
            }
        }

        return null;
    }

    private static function amount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return round(max(0, (float) $value), 2);
        }

        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        $text = str_replace(['€', ' '], '', $text);
        $comma = strrpos($text, ',');
        $dot = strrpos($text, '.');
        if ($comma !== false && $dot !== false) {
            if ($comma > $dot) {
                $text = str_replace('.', '', $text);
                $text = str_replace(',', '.', $text);
            } else {
                $text = str_replace(',', '', $text);
            }
        } elseif ($comma !== false) {
            $text = str_replace('.', '', $text);
            $text = str_replace(',', '.', $text);
        }

        if (! is_numeric($text)) {
            return null;
        }

        return round(max(0, (float) $text), 2);
    }

    private static function cif(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        $text = strtoupper((string) preg_replace('/[\s.\-]/', '', $text));
        if ($text === '' || strlen($text) > 32) {
            return null;
        }

        return $text;
    }

    private static function payment(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        $text = mb_strtolower($text);

        return match (true) {
            in_array($text, ['cash', 'efectivo', 'metálico', 'metalico', 'contado'], true) => 'cash',
            in_array($text, ['card', 'tarjeta', 'visa', 'mastercard'], true) => 'card',
            default => null,
        };
    }

    private static function limit(mixed $value, int $max): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        return mb_substr($text, 0, $max);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
