<?php

namespace Jd1378\Accounting\Support;

use InvalidArgumentException;

/** @internal */
final class Text
{
    /**
     * Refused here, not as a database error (or silently kept whole on
     * SQLite): text that is not UTF-8, or longer than its column. A NUL byte
     * is valid UTF-8, but the PostgreSQL driver cuts a string there: two
     * source ids or parties that differ only after it would become one.
     */
    public static function assertStorable(string $value, string $what, ?int $max = null): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException("{$what} is not valid UTF-8.");
        }
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException("{$what} contains a NUL byte.");
        }
        if ($max !== null && mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} has at most {$max} characters.");
        }
    }

    /** For names and codes people read: one of only spaces names nothing. */
    public static function assertNotBlank(string $value, string $what): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("{$what} cannot be empty.");
        }
    }
}
