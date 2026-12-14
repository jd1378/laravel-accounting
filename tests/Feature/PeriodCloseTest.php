<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\PeriodBalance;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class PeriodCloseTest extends TestCase
{
    public function test_closing_certifies_the_period(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-01-20'));

        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01', $this->customer);

        $this->assertTrue($period->isClosed());
        $this->assertSame(2, $period->entry_count);
        $this->assertSame(64, strlen($period->checksum));
        $this->assertSame((string) $this->customer->getKey(), $period->closed_by_id);
        $this->assertSame(2, PeriodBalance::query()->where('period_id', $period->getKey())->count());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_closing_twice_is_a_no_op(): void
    {
        $a = $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $b = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertSame($a->checksum, $b->checksum);
    }

    public function test_nothing_posts_into_a_closed_period(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->expectException(PeriodClosed::class);
        $this->accounting->post($this->ledger, $this->sale('late', 100, '2026-01-31'));
    }

    public function test_nothing_posts_behind_the_last_close_even_into_an_unused_period(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        // 2025-11 has no period row yet; it is still behind the close.
        $this->expectException(PeriodClosed::class);
        $this->accounting->post($this->ledger, $this->sale('old', 100, '2025-11-15'));
    }

    public function test_a_period_cannot_close_before_it_ends(): void
    {
        $this->expectException(PeriodNotClosable::class);
        $this->accounting->hardClosePeriod($this->ledger, '2026-03');
    }

    public function test_periods_close_in_order(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));

        $this->expectException(PeriodNotClosable::class);
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
    }

    public function test_balances_roll_forward_from_closed_periods_exactly(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', 'rent', 'r', '2026-02-20', 'rent')
            ->debit('5000', 500)->credit('1100', 500));
        $this->accounting->post($this->ledger, $this->sale('S3', 4_000, '2026-03-05'));

        $cash = $this->ledger->account('1100');
        $before = [
            $this->accounting->balance($cash),
            $this->accounting->balance($cash, '2026-01-31'),
            $this->accounting->balance($cash, '2026-02-15'),
            $this->accounting->balance($cash, '2026-02-28'),
        ];
        $tbBefore = $this->accounting->trialBalance($this->ledger);

        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        $after = [
            $this->accounting->balance($cash),
            $this->accounting->balance($cash, '2026-01-31'),
            $this->accounting->balance($cash, '2026-02-15'),
            $this->accounting->balance($cash, '2026-02-28'),
        ];

        $this->assertSame([6_500, 1_000, 3_000, 2_500], $before);
        $this->assertSame($before, $after);
        $this->assertEquals($tbBefore, $this->accounting->trialBalance($this->ledger));
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
    }

    public function test_statement_runs_from_the_opening_balance(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-02-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-03-02'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', 'rent', 'r', '2026-03-03', 'rent')
            ->debit('5000', 500)->credit('1100', 500));

        $lines = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31')->all();

        $this->assertCount(2, $lines);
        $this->assertSame([2_000, 0, 3_000], [$lines[0]->debit, $lines[0]->credit, $lines[0]->balance]);
        $this->assertSame([0, 500, 2_500], [$lines[1]->debit, $lines[1]->credit, $lines[1]->balance]);
    }

    public function test_a_closed_period_model_is_final(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->expectException(ImmutableRecord::class);
        $period->update(['status' => 'open']);
    }

    public function test_corrections_of_a_closed_period_post_in_the_open_one(): void
    {
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $reversal = $this->accounting->reverse($sale, 'customer never paid');

        $this->assertSame('2026-03', $reversal->period->key);
        $this->assertSame(1_000, $this->accounting->balance($this->ledger->account('1100'), '2026-01-31'));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1100')));
    }

    public function test_roll_forward_is_skipped_over_an_out_of_order_close(): void
    {
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        config(['accounting.periods.sequential_close' => true]);

        $this->assertSame(3_000, $this->accounting->balance($this->ledger->account('1100')));
        $this->assertSame(3_000, $this->accounting->balance($this->ledger->account('1100'), '2026-02-28'));
    }

    public function test_balance_dates_must_be_strict(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounting->balance($this->ledger->account('1100'), '2026-3-5');
    }
}
