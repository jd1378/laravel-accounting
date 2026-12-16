<?php

namespace Jd1378\Accounting;

use Brick\Math\BigInteger;
use InvalidArgumentException;
use Jd1378\Accounting\Support\Ints;

/**
 * Exact splitting of an integer amount: the parts always add up to the
 * total. Use it before posting, e.g. to spread a discount or tax over
 * invoice lines, or to convert a split payment line by line.
 */
final class Allocation
{
    /**
     * Split $total (minor units, any sign) in proportion to $weights with the
     * largest-remainder method: each part is rounded down, then the units
     * left over go to the parts with the largest remainders (ties: the
     * earlier key). Keys are preserved.
     *
     *   Allocation::split(100, [1, 1, 1])        // [34, 33, 33]
     *   Allocation::split(1_000, ['a' => 3, 'b' => 1])  // ['a' => 750, 'b' => 250]
     *
     * @param  int  $total
     * @param  array<array-key, int>  $weights  non-negative, at least one positive
     * @return array<array-key, int>
     */
    public static function split(mixed $total, array $weights): array
    {
        $total = Ints::exact($total, 'total');
        if ($weights === []) {
            throw new InvalidArgumentException('Allocation needs at least one weight.');
        }
        $sum = BigInteger::of(0);
        foreach ($weights as $key => $w) {
            if (! is_int($w) || $w < 0) {
                throw new InvalidArgumentException("Weight {$key} must be a non-negative integer.");
            }
            $sum = $sum->plus($w);
        }
        if ($sum->isZero()) {
            throw new InvalidArgumentException('Allocation needs at least one positive weight.');
        }

        $sign = $total < 0 ? -1 : 1;
        $abs = BigInteger::of($total)->abs();

        $parts = [];
        $remainders = [];
        $given = BigInteger::of(0);
        foreach ($weights as $key => $w) {
            [$q, $r] = $abs->multipliedBy($w)->quotientAndRemainder($sum);
            $parts[$key] = $q;
            $remainders[$key] = $r;
            $given = $given->plus($q);
        }

        $left = $abs->minus($given)->toInt();
        $order = array_keys($weights);
        $position = array_flip($order);
        usort($order, fn ($a, $b) => $remainders[$b]->compareTo($remainders[$a]) ?: $position[$a] <=> $position[$b]);
        foreach (array_slice($order, 0, $left) as $key) {
            $parts[$key] = $parts[$key]->plus(1);
        }

        return array_map(fn (BigInteger $p) => $p->multipliedBy($sign)->toInt(), $parts);
    }
}
