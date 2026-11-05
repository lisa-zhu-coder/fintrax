<?php

namespace App\Workforce;

final class PunchSyncStatus
{
    public const RECEIVED = 'received';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const PENDING_REVIEW = 'pending_review';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::RECEIVED,
            self::ACCEPTED,
            self::REJECTED,
            self::PENDING_REVIEW,
        ];
    }
}
