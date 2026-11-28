<?php

namespace App\Workforce;

final class WorkdayStatus
{
    public const NONE = 'none';
    public const WORKING = 'working';
    public const ON_BREAK = 'on_break';
    public const CLOSED = 'closed';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::NONE, self::WORKING, self::ON_BREAK, self::CLOSED];
    }
}
