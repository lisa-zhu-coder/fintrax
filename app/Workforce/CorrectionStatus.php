<?php

namespace App\Workforce;

final class CorrectionStatus
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::PENDING, self::APPROVED, self::REJECTED];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::PENDING => 'Pendiente',
            self::APPROVED => 'Aprobada',
            self::REJECTED => 'Rechazada',
            default => $status,
        };
    }
}
