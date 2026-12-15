<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class YearEndTest extends TestCase
{
    private function accrual(string $ref, int $amount, string $date): EntryDraft
    {
        return EntryDraft::forRef('accrual', $ref, 'accrue', $date, 'Accrual')
            ->increase('5000', $amount)->increase('2300', $amount);
    }

    public function test_soft_close_allows_only_adjusting_entries(): void
    {
        $this->startBooksOn('2026-02-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');

        try {
            $this->accounting->post($this->ledger, $this->sale('late', 100, '2026-02-20'));
            $this->fail('An ordinary entry posted into a soft-closed period.');
        } catch (PeriodClosed) {
        }

        $accrual = $this->accounting->post($this->ledger, $this->accrual('feb', 900, '2026-02-28')->asAdjustingEntry());
        $this->assertTrue($accrual->is_adjustment);
        $this->assertSame('2026-02', $accrual->period->key);
    }

    public function test_a_soft_close_can_be_reopened_but_a_hard_close_cannot(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');

        $this->accounting->reopenPeriod($this->ledger, '2026-01');
        $this->assertSame('open', $this->ledger->periods()->where('key', '2026-02')->first()->status->value);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-20'));

        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->expectException(PeriodNotClosable::class);
        $this->accounting->reopenPeriod($this->ledger, '2026-01');
    }

    public function test_a_hard_close_needs_earlier_periods_hard_closed(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-01');

        $this->expectException(PeriodNotClosable::class);
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
    }

    public function test_reversal_dating_and_adjustments(): void
    {
        $this->startBooksOn('2026-02-01');
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $this->assertSame('2026-03-15', $this->accounting->reverse($this->ledger, $sale, 'refund')->entry_date->toDateString());

        $accrual = $this->accounting->post($this->ledger, $this->accrual('x', 900, '2026-02-28')->asAdjustingEntry());
        $reversal = $this->accounting->reverse($this->ledger, $accrual, 'wrong amount', null, '2026-02-28');
        $this->assertTrue($reversal->is_adjustment);
        $this->assertSame('2026-02', $reversal->period->key);
    }

    public function test_closing_a_year_moves_profit_into_retained_earnings(): void
    {
        $this->startBooksOn('2025-06-01');
        $this->freezeAt('2026-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 10_000, '2025-06-10'));
        $this->accounting->post($this->ledger, $this->expense('rent', 3_000, '2025-07-01'));

        foreach (['2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12'] as $month) {
            $this->accounting->softClosePeriod($this->ledger, $month);
        }
        $this->accounting->post($this->ledger, $this->accrual('audit1', 500, '2025-12-31')->asAdjustingEntry());

        $close = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');

        $this->assertSame('2025-12-31', $close->entry_date->toDateString());
        $this->assertSame([0, 0, 6_500], [$this->bal('4000'), $this->bal('5000'), $this->bal('3900')]);
        $this->assertSame(6_500, $this->accounting->incomeStatement($this->ledger, '2025-01-01', '2025-12-31')->netIncome());
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());

        $this->accounting->post($this->ledger, $this->accrual('audit2', 100, '2025-12-31')->asAdjustingEntry());
        $second = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertSame('year_end_close:2', $second->purpose);
        $this->assertSame(6_400, $this->bal('3900'));
        $this->assertSame(6_400, $this->accounting->incomeStatement($this->ledger, '2025-01-01', '2025-12-31')->netIncome());

        $this->assertSame($second->getKey(), $this->accounting->postYearEndClose($this->ledger, '2025', '3900')->getKey());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_years_close_in_order_and_are_never_reversed(): void
    {
        $this->startBooksOn('2025-06-01');
        $this->freezeAt('2027-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-06-10'));

        try {
            $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
            $this->fail('Closed 2026 before 2025.');
        } catch (InvalidEntry) {
        }

        $close = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
        $this->assertSame([3_000, 0], [$this->bal('3900'), $this->bal('4000')]);

        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($this->ledger, $close, 'oops');
    }

    public function test_a_year_with_nothing_to_close_does_not_block_the_next(): void
    {
        $this->startBooksOn('2025-06-01');
        $this->freezeAt('2027-01-15 10:00:00');
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-02'));
        $this->accounting->reverse($this->ledger, $sale, 'cancelled');
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-06-10'));

        $this->assertNull($this->accounting->postYearEndClose($this->ledger, '2025', '3900'));
        $this->accounting->postYearEndClose($this->ledger, '2026', '3900');

        $this->assertSame(2_000, $this->bal('3900'));
    }

    public function test_the_year_end_close_sweeps_the_years_own_rows_once_earlier_years_are_behind_a_hard_close(): void
    {
        $this->startBooksOn('2025-11-01');
        $this->freezeAt('2027-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-11-10'));
        $this->accounting->post($this->ledger, $this->expense('E1', 300, '2025-12-10'));
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        foreach (['2025-11', '2025-12', '2026-01'] as $key) {
            $this->accounting->hardClosePeriod($this->ledger, $key);
        }
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        // Revenue up and down within the year: nothing of it is left to sweep.
        $returned = $this->accounting->post($this->ledger, $this->sale('S3', 400, '2026-03-10'));
        $this->accounting->reverse($this->ledger, $returned, 'returned', null, '2026-04-01');

        $close = $this->accounting->postYearEndClose($this->ledger, '2026', '3900');

        $this->assertSame([['4000', 2_000]], $close->transfers()->get()->map(fn ($t) => [$t->debitAccount->code, $t->amount])->all());
        $this->assertSame([0, 0, 2_700], [$this->bal('4000'), $this->bal('5000'), $this->bal('3900')]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_retained_earnings_must_be_a_plain_equity_account(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->postYearEndClose($this->ledger, '2025', '4000');
    }

    public function test_retained_earnings_is_not_a_contra_account(): void
    {
        $this->freezeAt('2027-01-15 10:00:00');
        $this->accounting->seedChart($this->ledger, [['code' => '3950', 'name' => 'Drawings', 'type' => 'equity', 'contra' => true]]);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-06-10'));

        try {
            $this->accounting->postYearEndClose($this->ledger, '2026', '3950');
            $this->fail('swept the profit into a contra account');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('non-contra', $e->getMessage());
        }
        $this->assertSame(1_000, $this->bal('4000'));
    }

    public function test_soft_close_and_reopen_record_who_did_them(): void
    {
        $this->startBooksOn('2026-02-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02', $this->customer);
        $period = $this->ledger->periods()->where('key', '2026-02')->first();
        $this->assertSame((string) $this->customer->getKey(), $period->soft_closed_by_id);

        $clerk = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => 'Clerk']);
        $this->accounting->reopenPeriod($this->ledger, '2026-02', $clerk);
        $period->refresh();
        // The reopen is recorded next to the soft close it undid.
        $this->assertSame('open', $period->status->value);
        $this->assertSame((string) $this->customer->getKey(), $period->soft_closed_by_id);
        $this->assertNotNull($period->soft_closed_at);
        $this->assertSame((string) $clerk->getKey(), $period->reopened_by_id);
    }

    public function test_a_year_is_not_closed_before_it_ends(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000));     // today is 2026-03-15

        try {
            $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
            $this->fail('closed a running year');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('not ended', $e->getMessage());
        }
        $this->assertSame(1_000, $this->bal('4000'));
    }

    public function test_offsetting_years_still_close_in_order(): void
    {
        $this->startBooksOn('2024-05-01');
        $this->freezeAt('2027-01-15 10:00:00');
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2024-05-01'));
        $this->accounting->reverse($this->ledger, $sale, 'returned', null, '2025-03-01');

        try {
            $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
            $this->fail('closed 2026 while 2024 and 2025 are open');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('2024', $e->getMessage());
        }
        $this->accounting->postYearEndClose($this->ledger, '2024', '3900');
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertNull($this->accounting->postYearEndClose($this->ledger, '2026', '3900'));
        $this->assertSame(0, $this->bal('3900'));
    }

    public function test_a_hard_close_out_of_order_checks_every_year_it_covers(): void
    {
        $this->startBooksOn('2024-05-01');
        config(['accounting.periods.sequential_close' => false]);
        $this->freezeAt('2026-01-15 10:00:00');
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2024-05-01'));
        $this->accounting->reverse($this->ledger, $sale, 'returned', null, '2025-03-01');

        foreach (['2025-12', '2025-06', '2024-12'] as $key) {
            try {
                $this->accounting->hardClosePeriod($this->ledger, $key);
                $this->fail("hard-closed {$key} while 2024 was never swept");
            } catch (PeriodNotClosable $e) {
                $this->assertStringContainsString('fiscal year 2024', $e->getMessage());
            }
        }

        $this->accounting->postYearEndClose($this->ledger, '2024', '3900');
        $this->assertTrue($this->accounting->hardClosePeriod($this->ledger, '2024-12')->isClosed());
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertTrue($this->accounting->hardClosePeriod($this->ledger, '2025-12')->isClosed());
        $this->assertSame(0, $this->bal('3900'));
    }

    public function test_retained_earnings_must_be_usable(): void
    {
        $this->freezeAt('2027-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-06-10'));
        $this->ledger->account('3900')->update(['archived_at' => now()]);

        $this->expectException(InvalidEntry::class);
        $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
    }

    public function test_the_last_period_of_a_year_closes_only_after_the_year_end_close(): void
    {
        $this->startBooksOn('2025-12-01');
        $this->freezeAt('2026-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-12-10'));

        try {
            $this->accounting->hardClosePeriod($this->ledger, '2025-12');
            $this->fail('hard-closed a year whose profit was never closed');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('year-end close of fiscal year 2025', $e->getMessage());
        }

        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertTrue($this->accounting->hardClosePeriod($this->ledger, '2025-12')->isClosed());
        $this->assertSame(1_000, $this->bal('3900'));
    }

    public function test_an_early_year_end_close_is_capped_like_postings(): void
    {
        config(['accounting.periods.allow_early_close' => true, 'accounting.posting.max_future_days' => 31]);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('days ahead');
        $this->accounting->postYearEndClose($this->ledger, '2030', '3900');
    }

    public function test_without_sequential_closing_the_year_end_close_reaches_an_idle_last_month(): void
    {
        config(['accounting.periods.sequential_close' => false]);
        $this->freezeAt('2026-11-10 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-11-10'));
        $this->freezeAt('2027-02-05 10:00:00');
        $this->accounting->softClosePeriod($this->ledger, '2027-01');

        // 2026-12 has no row and lies behind the soft close; the close is dated in it.
        $close = $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
        $this->assertSame('2026-12-31', $close->entry_date->toDateString());
        $this->assertSame(0, $this->bal('4000', '2026-12-31'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_every_run_of_a_year_closes_into_the_same_account(): void
    {
        $this->startBooksOn('2025-01-01');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-10'));
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2025-12-20'));

        // A supplement into another equity account would split the year's earnings.
        try {
            $this->accounting->postYearEndClose($this->ledger, '2025', '3000');
            $this->fail('closed one year into two accounts');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('closed into 3900', $e->getMessage());
        }
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertSame([1_100, 0], [$this->bal('3900'), $this->bal('3000')]);
    }
}
