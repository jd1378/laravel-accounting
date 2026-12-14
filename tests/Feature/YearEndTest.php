<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class YearEndTest extends TestCase
{
    public function test_soft_close_allows_only_adjustments(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-02');

        try {
            $this->accounting->post($this->ledger, $this->sale('late', 100, '2026-02-20'));
            $this->fail('An ordinary entry posted into a soft-closed period.');
        } catch (PeriodClosed) {
        }

        $accrual = $this->accounting->post($this->ledger, EntryDraft::forRef('accrual', 'feb-rent', 'accrue', '2026-02-28', 'Accrued rent')
            ->debit('5000', 900)->credit('2300', 900)->asAdjustingEntry());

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

    public function test_a_reversal_of_a_soft_closed_period_is_dated_today(): void
    {
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
        $this->accounting->softClosePeriod($this->ledger, '2026-02');

        $this->assertSame('2026-03-15', $this->accounting->reverse($sale, 'refund')->entry_date->toDateString());
    }

    public function test_closing_a_year_moves_profit_into_retained_earnings(): void
    {
        $this->freezeAt('2026-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 10_000, '2025-06-10'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', 'rent', 'r', '2025-07-01', 'rent')
            ->debit('5000', 3_000)->credit('1100', 3_000));

        foreach (['2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12'] as $month) {
            $this->accounting->softClosePeriod($this->ledger, $month);
        }
        // An audit adjustment after the soft close still lands in December.
        $this->accounting->post($this->ledger, EntryDraft::forRef('audit', '1', 'adj', '2025-12-31', 'audit')
            ->debit('5000', 500)->credit('2300', 500)->asAdjustingEntry());

        $close = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');

        $this->assertSame('2025-12-31', $close->entry_date->toDateString());
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('4000')));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('5000')));
        $this->assertSame(6_500, $this->accounting->balance($this->ledger->account('3900')));
        // The income statement still shows the year's result.
        $this->assertSame(6_500, $this->accounting->incomeStatement($this->ledger, '2025-01-01', '2025-12-31')->netIncome());
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());

        // A late adjustment, then a re-run: only the remainder is closed.
        $this->accounting->post($this->ledger, EntryDraft::forRef('audit', '2', 'adj', '2025-12-31', 'audit 2')
            ->debit('5000', 100)->credit('2300', 100)->asAdjustingEntry());
        $second = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertSame('year_end_close:2', $second->purpose);
        $this->assertSame(6_400, $this->accounting->balance($this->ledger->account('3900')));
        $this->assertSame(6_400, $this->accounting->incomeStatement($this->ledger, '2025-01-01', '2025-12-31')->netIncome());

        // Nothing left: no third entry.
        $this->assertSame($second->getKey(), $this->accounting->postYearEndClose($this->ledger, '2025', '3900')->getKey());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_retained_earnings_must_be_a_plain_equity_account(): void
    {
        $this->expectException(\Jd1378\Accounting\Exceptions\InvalidEntry::class);
        $this->accounting->postYearEndClose($this->ledger, '2025', '4000');
    }

    public function test_years_close_in_order(): void
    {
        $this->freezeAt('2027-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-06-10'));

        try {
            $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
            $this->fail('Closed 2026 before 2025.');
        } catch (\Jd1378\Accounting\Exceptions\InvalidEntry) {
        }

        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->accounting->postYearEndClose($this->ledger, '2026', '3900');
        $this->assertSame(3_000, $this->accounting->balance($this->ledger->account('3900')));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('4000')));
    }

    public function test_a_year_end_close_is_not_reversed(): void
    {
        $this->freezeAt('2026-01-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-10'));
        $close = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');

        $this->expectException(\Jd1378\Accounting\Exceptions\CannotReverse::class);
        $this->accounting->reverse($close, 'oops');
    }

    public function test_a_reversed_adjustment_stays_an_adjustment(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $accrual = $this->accounting->post($this->ledger, EntryDraft::forRef('accrual', 'x', 'accrue', '2026-02-28', 'Accrual')
            ->debit('5000', 900)->credit('2300', 900)->asAdjustingEntry());

        $reversal = $this->accounting->reverse($accrual, 'wrong amount', null, '2026-02-28');

        $this->assertTrue($reversal->is_adjustment);
        $this->assertSame('2026-02', $reversal->period->key);
    }

    public function test_soft_close_and_reopen_record_who_did_them(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-02', $this->customer);
        $period = $this->ledger->periods()->where('key', '2026-02')->first();
        $this->assertSame((string) $this->customer->getKey(), $period->soft_closed_by_id);

        $this->accounting->reopenPeriod($this->ledger, '2026-02', $this->customer);
        $period->refresh();
        $this->assertNull($period->soft_closed_by_id);
        $this->assertSame((string) $this->customer->getKey(), $period->reopened_by_id);
        $this->assertNotNull($period->reopened_at);
    }
}
