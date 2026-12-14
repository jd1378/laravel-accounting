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
    public function test_a_hard_close_certifies_the_period(): void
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

    public function test_nothing_posts_into_or_behind_a_closed_period(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        foreach (['2026-01-31', '2025-11-15'] as $day) {
            try {
                $this->accounting->post($this->ledger, $this->sale("late{$day}", 100, $day));
                $this->fail("posted on {$day}");
            } catch (PeriodClosed) {
            }
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_close_readiness(): void
    {
        try {
            $this->accounting->hardClosePeriod($this->ledger, '2026-03');
            $this->fail('closed a period that has not ended');
        } catch (PeriodNotClosable) {
        }
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->expectException(PeriodNotClosable::class);
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
    }

    public function test_balances_roll_forward_from_closed_periods_exactly(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-01-12', 'Invoice')
            ->increase('1200', 400, $this->customer)->increase('4000', 400));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        $this->accounting->post($this->ledger, $this->expense('rent', 500, '2026-02-20'));
        $this->accounting->post($this->ledger, $this->sale('S3', 4_000, '2026-03-05'));

        $read = fn () => [
            $this->bal('1100'), $this->bal('1100', '2026-01-31'), $this->bal('1100', '2026-02-15'),
            $this->bal('1100', '2026-02-28'), $this->bal('1200', null, $this->customer),
        ];
        $before = $read();
        $tbBefore = $this->accounting->trialBalance($this->ledger);

        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        $this->assertSame([6_500, 1_000, 3_000, 2_500, 400], $before);
        $this->assertSame($before, $read());
        $this->assertEquals($tbBefore, $this->accounting->trialBalance($this->ledger));
    }

    public function test_roll_forward_is_skipped_over_an_out_of_order_close(): void
    {
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        config(['accounting.periods.sequential_close' => true]);

        $this->assertSame(3_000, $this->bal('1100'));
        $this->assertSame(3_000, $this->bal('1100', '2026-02-28'));
    }

    public function test_a_statement_shows_one_line_per_entry_with_the_other_side(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-02-10'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('pos', 'day', 'close', '2026-03-02', 'POS day')
            ->increase('1100', 2_200)->increase('4000', 2_000)->increase('2300', 200));
        $this->accounting->post($this->ledger, $this->expense('rent', 500, '2026-03-03'));

        $lines = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31')->all();

        $this->assertCount(2, $lines);
        $this->assertSame([2_200, 0, 3_200, ['2300', '4000']], [$lines[0]->debit, $lines[0]->credit, $lines[0]->balance, $lines[0]->counterAccounts]);
        $this->assertSame([0, 500, 2_700, ['5000']], [$lines[1]->debit, $lines[1]->credit, $lines[1]->balance, $lines[1]->counterAccounts]);

        $detailed = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31', detailed: true)->all();
        $this->assertCount(3, $detailed);
    }

    public function test_a_closed_period_model_is_final(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->expectException(ImmutableRecord::class);
        $period->update(['status' => 'open']);
    }
}
