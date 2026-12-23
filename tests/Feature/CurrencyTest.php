<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class CurrencyTest extends TestCase
{
    public function test_a_definition_is_idempotent_and_never_changes(): void
    {
        $this->assertSame(2, $this->accounting->defineCurrency('USD', 2)->decimals);

        $this->expectException(InvalidArgumentException::class);
        $this->accounting->defineCurrency('USD', 3);
    }

    public function test_an_unused_currency_can_be_deleted_and_a_used_one_cannot(): void
    {
        $book = app(CurrencyBook::class);
        $this->accounting->defineCurrency('ZZZ', 2);
        $this->assertSame(2, $book->decimals('ZZZ'));

        \Jd1378\Accounting\Models\Currency::query()->findOrFail('ZZZ')->delete();

        try {
            $book->decimals('ZZZ');
            $this->fail('a deleted currency is still known');
        } catch (InvalidEntry) {
        }
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $this->expectException(\Illuminate\Database\QueryException::class);
        \Jd1378\Accounting\Models\Currency::query()->findOrFail('USD')->delete();
    }

    public function test_refusing_to_delete_a_used_currency_keeps_the_callers_other_work(): void
    {
        DB::beginTransaction();
        $customer = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => 'Kept']);
        try {
            \Jd1378\Accounting\Models\Currency::query()->findOrFail('USD')->delete();
            $this->fail('deleted the base currency of a ledger');
        } catch (\Illuminate\Database\QueryException) {
        }
        DB::commit();

        $this->assertTrue($customer->newQuery()->whereKey($customer->getKey())->exists());
        $this->assertTrue(\Jd1378\Accounting\Models\Currency::query()->whereKey('USD')->exists());
    }

    public function test_sqlite_refuses_to_delete_a_currency_without_foreign_keys(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('SQLite only.');
        }
        $this->accounting->post($this->ledger, $this->sale('S1'));
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            \Jd1378\Accounting\Models\Currency::query()->findOrFail('USD')->delete();
            $this->fail('deleted a used currency');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('foreign_key_constraints', $e->getMessage());
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        $this->assertTrue(\Jd1378\Accounting\Models\Currency::query()->whereKey('USD')->exists());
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

    public function test_a_currency_name_longer_than_its_column_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 255 characters');
        $this->accounting->defineCurrency('XYZ', 2, str_repeat('x', 256));
    }

    public function test_a_draft_refuses_a_currency_code_that_is_not_upper_case(): void
    {
        // A case-insensitive collation would find 'usd' as USD while the
        // poster books it as a foreign currency.
        foreach ([
            fn () => EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')->increase('1100', 100, currency: 'usd', baseAmount: 100),
            fn () => EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')->exchangeGain('usdt', 1),
            fn () => EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')->exchangeLoss('US D', 1),
        ] as $build) {
            try {
                $build();
                $this->fail('a malformed currency code was accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('upper-case', $e->getMessage());
            }
        }
    }
}
