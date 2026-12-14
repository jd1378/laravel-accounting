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

    public function test_weights_must_be_usable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Allocation::split(100, [0, 0]);
    }
}
