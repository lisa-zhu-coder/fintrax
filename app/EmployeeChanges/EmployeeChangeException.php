<?php

namespace App\EmployeeChanges;

use RuntimeException;

/**
 * Error controlado de una solicitud. El mensaje no incluye el dato de la ficha.
 */
class EmployeeChangeException extends RuntimeException
{
    public const UNCHANGED = 'unchanged';

    public const DUPLICATE = 'duplicate';

    public const FORBIDDEN = 'forbidden';

    public const CONFLICT = 'conflict';

    public const KEYS = 'keys';

    public const INVALID = 'invalid';

    public const NOT_PENDING = 'not_pending';

    public const REASON = 'reason';

    public function __construct(public readonly string $error, string $message)
    {
        parent::__construct($message);
    }
}
