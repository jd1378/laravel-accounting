<?php

namespace Jd1378\Accounting\Tests\Unit;

use InvalidArgumentException;
use Jd1378\Accounting\Allocation;
use PHPUnit\Framework\TestCase;

class AllocationTest extends TestCase
{
    public function test_parts_always_add_up_to_the_total(): void
    {
        $this->assertSame([34, 33, 33], Allocation::split(100, [1, 1, 1]));
        $this->assertSame(['a' => 750, 'b' => 250], Allocation::split(1_000, ['a' => 3, 'b' => 1]));
        $this->assertSame([-34, -33, -33], Allocation::split(-100, [1, 1, 1]));
        $this->assertSame([0, 7], Allocation::split(7, [0, 5]));

        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $total = mt_rand(-1_000_000_000, 1_000_000_000);
            $weights = array_map(fn () => mt_rand(0, 1_000_000), range(1, mt_rand(1, 12)));
            $weights[0] += 1;
            $parts = Allocation::split($total, $weights);
            $this->assertSame($total, array_sum($parts));
        }
    }

    public function test_large_totals_do_not_overflow(): void
    {
        $parts = Allocation::split(PHP_INT_MAX, [PHP_INT_MAX, 1]);
        $this->assertSame(PHP_INT_MAX, array_sum($parts));
        $this->assertSame([PHP_INT_MIN], Allocation::split(PHP_INT_MIN, [1]));
    }

    public function test_each_part_is_within_one_of_its_exact_share_and_ties_go_to_earlier_keys(): void
    {
        $this->assertSame([2, 2, 1, 1, 1], Allocation::split(7, [1, 1, 1, 1, 1]));
        $this->assertSame(['b' => 4, 'a' => 3], Allocation::split(7, ['b' => 1, 'a' => 1]));
        $this->assertSame([-2, -2, -1, -1, -1], Allocation::split(-7, [1, 1, 1, 1, 1]));

        mt_srand(11);
        for ($i = 0; $i < 300; $i++) {
            $total = mt_rand(-1_000_000, 1_000_000);
            $weights = array_map(fn () => mt_rand(0, 1_000), range(1, mt_rand(1, 9)));
            $weights[0] += 1;
            $parts = Allocation::split($total, $weights);
            foreach ($weights as $k => $w) {
                $this->assertLessThan(1, abs($parts[$k] - $total * $w / array_sum($weights)));
            }
            // A negative total splits as the mirror of its positive.
            $this->assertSame(array_map(fn (int $p) => -$p, $parts), Allocation::split(-$total, $weights));
        }
    }

    public function test_weights_must_be_usable(): void
    {
        foreach ([[], [0, 0], [1, -1], [1, 1.5], ['a' => '2']] as $weights) {
            try {
                Allocation::split(100, $weights);
                $this->fail('split by unusable weights '.json_encode($weights));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
