<?php

namespace Jd1378\Accounting\Support;

use OverflowException;

/** @internal */
final class Ints
{
    /**
     * A database integer or integral numeric (pgsql SUM(bigint) is numeric)
     * as a PHP int, refusing instead of saturating when it does not fit.
     */
    public static function fromDb(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        $s = preg_replace('/\.0*$/', '', trim((string) ($value ?? '0')));
        if (! preg_match('/^-?\d+$/', $s) || (string) (int) $s !== ltrim($s, '+')) {
            throw new OverflowException("Accounting sum {$value} does not fit a 64-bit integer.");
        }

        return (int) $s;
    }
}
