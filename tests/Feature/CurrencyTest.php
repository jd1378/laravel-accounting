<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Tests\TestCase;

class CurrencyTest extends TestCase
{
    public function test_a_definition_is_idempotent_and_never_changes(): void
    {
        $this->assertSame(2, $this->accounting->defineCurrency('USD', 2)->decimals);

        $this->expectException(InvalidArgumentException::class);
        $this->accounting->defineCurrency('USD', 3);
    }

    public function test_codes_and_decimals_are_checked(): void
    {
        foreach ([["USD\n", 2], ['usd', 2], ['X', 2], ['ABC', 9], ['ABC', -1]] as [$code, $decimals]) {
            try {
                $this->accounting->defineCurrency($code, $decimals);
                $this->fail("defined {$code}/{$decimals}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_definition_that_rolls_back_is_forgotten(): void
    {
        $book = $this->app->make(CurrencyBook::class);
        try {
            DB::transaction(function () use ($book) {
                $book->define('XYZ', 2);
                $this->assertSame(2, $book->decimals('XYZ'));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->expectException(InvalidEntry::class);
        $book->decimals('XYZ');
    }
}
