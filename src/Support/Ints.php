<?php

namespace Jd1378\Accounting\Support;

use InvalidArgumentException;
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

    /**
     * An amount as the caller passed it. Amount parameters are mixed only to
     * land here: typed int, PHP would cut 19.99 to 19 and turn true into 1
     * with no more than a deprecation notice. A whole float is refused too:
     * 20.0 * 100 is whole, 19.99 * 100 is 1998.9999999999998, and code that
     * passes one passes the other. Only the caller knows how to round.
     */
    public static function exact(mixed $value, string $what): int
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException("{$what} is an integer in minor units (got ".(is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value)).'): round it yourself, then cast it, e.g. (int) round($price * 100).');
        }

        return $value;
    }

    /** $a + $b, refusing instead of turning into a float. */
    public static function add(int $a, int $b): int
    {
        $sum = $a + $b;
        if (! is_int($sum)) {
            throw new OverflowException('Accounting sum does not fit a 64-bit integer.');
        }

        return $sum;
    }

    /** -$a, refusing PHP_INT_MIN (its negation does not fit). */
    public static function neg(int $a): int
    {
        if ($a === PHP_INT_MIN) {
            throw new OverflowException('Accounting amount does not fit a 64-bit integer.');
        }

        return -$a;
    }

    /** @param  iterable<int>  $values */
    public static function sum(iterable $values): int
    {
        $sum = 0;
        foreach ($values as $v) {
            $sum = self::add($sum, $v);
        }

        return $sum;
    }
}
