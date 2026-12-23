<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\PeriodBalance;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Tests\Fixtures\Customer;

class PeriodCloseTest extends TestCase
{
    public function test_a_party_type_with_a_colon_never_reads_another_partys_closed_totals(): void
    {
        $party = fn (string $type, string $id) => tap(new class extends \Illuminate\Database\Eloquent\Model {
            public string $morphType = '';

            public $incrementing = false;

            protected $keyType = 'string';

            public function getMorphClass()
            {
                return $this->morphType;
            }
        }, function ($m) use ($type, $id) {
            $m->morphType = $type;
            $m->setAttribute('id', $id);
            $m->exists = true;
        });
        $owner = $party('customer', 'eu:7');     // stored as "customer:eu:7"
        $lookalike = $party('customer:eu', '7'); // the same text
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-01-10', 'Invoice')
            ->increase('1200', 100, $owner)->increase('4000', 100));
        $receivables = $this->ledger->account('1200');

        $this->assertSame(0, $this->accounting->baseBalance($receivables, party: $lookalike));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame(0, $this->accounting->baseBalance($receivables, party: $lookalike));
        $this->assertSame(100, $this->accounting->baseBalance($receivables, party: $owner));
    }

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

        // One line per line as written: the 2,200 is one line, however the pairing stored it.
        $detailed = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31', detailed: true)->all();
        $this->assertSame([[2_200, 0, 3_200], [0, 500, 2_700]], array_map(fn ($l) => [$l->debit, $l->credit, $l->balance], $detailed));
    }

    public function test_a_closed_period_model_is_final(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->expectException(ImmutableRecord::class);
        $period->update(['status' => 'open']);
    }

    public function test_a_period_model_loaded_before_a_close_cannot_undo_it(): void
    {
        $stale = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        foreach ([
            'soft-closed' => fn () => $stale->update(['status' => 'soft_closed']),
            'deleted' => fn () => $stale->delete(),
        ] as $what => $write) {
            try {
                $write();
                $this->fail("a stale model {$what} a hard-closed period");
            } catch (ImmutableRecord $e) {
                $this->assertStringContainsString('written by the package only', $e->getMessage(), $what);
            }
        }
        $this->assertSame('closed', DB::table('accounting_periods')->where('id', $stale->getKey())->value('status'));
    }

    public function test_a_period_keeps_its_identity_and_bounds(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-02');

        // Moved back over January, it would take dates of a hard-closed month.
        foreach (['starts_on' => '2026-01-15', 'ends_before' => '2026-03-15', 'key' => '2026-13', 'fiscal_year' => '2025'] as $column => $value) {
            try {
                $period->fresh()->update([$column => $value]);
                $this->fail("changed a period's {$column}");
            } catch (ImmutableRecord $e) {
                $this->assertStringContainsString('written by the package only', $e->getMessage(), $column);
            }
        }
        $this->assertSame('2026-02-01', substr((string) DB::table('accounting_periods')->where('id', $period->getKey())->value('starts_on'), 0, 10));
    }

    public function test_no_entry_is_dated_before_the_books_start(): void
    {
        $ledger = $this->accounting->createLedger('Started', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($ledger, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);

        // A typo for 2026 cannot open a period decades back that every later close would have to close first.
        $this->expectException(PeriodClosed::class);
        $this->expectExceptionMessage('before the books start');
        $this->accounting->post($ledger, $this->sale('old', 100, '1901-01-10'));
    }

    public function test_a_month_nobody_posted_in_still_closes_in_order(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-03-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        try {
            $this->accounting->hardClosePeriod($this->ledger, '2026-03');
            $this->fail('skipped February');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('2026-02', $e->getMessage());
        }
        $this->accounting->post($this->ledger, $this->sale('S3', 100, '2026-02-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        $this->accounting->hardClosePeriod($this->ledger, '2026-03');
        $this->assertSame(300, $this->bal('1100'));
    }

    public function test_prepared_periods_skip_closed_history_and_refuse_a_reversed_range(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2025-06-01'), new \DateTimeImmutable('2026-03-31'));
        $this->assertSame(['2026-01', '2026-02', '2026-03'], $this->ledger->periods()->orderBy('starts_on')->pluck('key')->all());
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');   // no open row behind the close blocks it

        $this->expectException(\InvalidArgumentException::class);
        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2026-01-01'));
    }

    public function test_a_day_before_the_books_start_is_not_open(): void
    {
        $ledger = $this->accounting->createLedger('Later books', 'USD', startsOn: '2026-03-01', timezone: 'UTC');
        $periods = app(\Jd1378\Accounting\Periods\PeriodManager::class);

        $this->assertFalse($periods->accepts($ledger, '2026-02-15', false));
        $this->assertTrue($periods->accepts($ledger, '2026-03-01', false));
    }

    public function test_only_an_open_period_can_be_deleted(): void
    {
        $this->startBooksOn('2026-02-01');
        $period = $this->accounting->softClosePeriod($this->ledger, '2026-02');

        $this->expectException(ImmutableRecord::class);
        $period->delete();
    }

    public function test_a_reopened_period_keeps_its_close_record_and_cannot_be_deleted(): void
    {
        $this->startBooksOn('2026-02-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $period = $this->accounting->reopenPeriod($this->ledger, '2026-02');

        try {
            $period->delete();
            $this->fail('deleted a period with a soft close and reopen on record');
        } catch (ImmutableRecord $e) {
            $this->assertStringContainsString('written by the package only', $e->getMessage());
        }
        $this->assertNotNull($period->fresh()->soft_closed_at);

        // A period with no history can still go, by a raw delete (the PostgreSQL guard allows that one).
        $empty = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-04');
        $this->assertSame(1, DB::table('accounting_periods')->where('id', $empty->getKey())->delete());
    }

    public function test_a_long_statement_pages_by_key_and_can_be_read_twice(): void
    {
        config(['accounting.numbering.enabled' => false]);
        for ($i = 1; $i <= 520; $i++) {
            $this->accounting->post($this->ledger, $this->sale("S{$i}", 1, '2026-03-'.str_pad((string) (1 + $i % 14), 2, '0', STR_PAD_LEFT)));
        }

        foreach ([false, true] as $detailed) {
            $statement = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31', detailed: $detailed);
            $first = $statement->all();
            $second = $statement->all();

            $this->assertCount(520, $first);
            $this->assertEquals($first, $second);
            $this->assertCount(520, array_unique(array_map(fn ($l) => $l->entryId, $first)));
            $this->assertSame(520, end($first)->balance);
        }
    }

    public function test_balances_inside_a_closed_period_and_after_an_out_of_order_close(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 200, '2026-01-20'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertSame(100, $this->bal('1100', '2026-01-15'));  // strictly inside the closed month
        $this->assertSame(300, $this->bal('1100', '2026-01-31'));  // its last day

        // Without sequential close, a later month closes first: its
        // certificate cannot be rolled forward over the open month before it.
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->post($this->ledger, $this->sale('S3', 400, '2026-02-10'));
        $this->accounting->post($this->ledger, $this->expense('E1', 50, '2026-03-02'));
        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-03-01'));
        $this->freezeAt('2026-04-15 10:00:00');
        $this->accounting->hardClosePeriod($this->ledger, '2026-03');
        $this->assertSame(650, $this->bal('1100'));
        $this->assertSame(700, $this->bal('1100', '2026-02-28'));
    }

    public function test_periods_before_the_books_start_are_not_closed(): void
    {
        $ledger = $this->accounting->createLedger('Late start', 'USD', startsOn: '2026-02-01', timezone: 'UTC');
        foreach (['softClosePeriod', 'hardClosePeriod'] as $method) {
            try {
                $this->accounting->{$method}($ledger, '2026-01');
                $this->fail("{$method} closed a month before the books start");
            } catch (PeriodNotClosable $e) {
                $this->assertStringContainsString('before the books start', $e->getMessage());
            }
        }
        // Nothing left behind blocks the first real close.
        $this->assertSame('2026-02', $this->accounting->hardClosePeriod($ledger, '2026-02')->key);
    }

    public function test_a_soft_close_of_a_hard_closed_period_is_refused(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->expectException(PeriodNotClosable::class);
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
    }

    public function test_a_statement_reads_its_opening_when_enumerated(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-03-02'));
        $statement = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31');
        // Backdated after the call, before the rows are read.
        $this->accounting->post($this->ledger, $this->sale('S0', 500, '2026-02-20'));

        $lines = $statement->all();
        $this->assertSame(1_500, end($lines)->balance);
        $this->assertSame($this->bal('1100', '2026-03-31'), end($lines)->balance);
    }

    public function test_a_statement_from_the_first_possible_day(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-03-02'));

        $lines = $this->accounting->statement($this->ledger->account('1100'), '0001-01-01', '2026-03-31')->all();
        $this->assertSame([1_000], array_map(fn ($l) => $l->balance, $lines));
    }

    public function test_a_statement_balance_past_64_bits_overflows_cleanly(): void
    {
        config(['accounting.posting.max_line_amount' => null]);
        $this->accounting->post($this->ledger, $this->sale('S1', 5_000_000_000_000_000_000, '2026-03-02'));
        $this->accounting->post($this->ledger, $this->sale('S2', 5_000_000_000_000_000_000, '2026-03-03'));

        $this->expectException(\OverflowException::class);
        $this->accounting->statement($this->ledger->account('4000'), '2026-03-01', '2026-03-31')->all();
    }

    public function test_a_party_statement_rolls_forward_that_party_only(): void
    {
        $other = Customer::query()->create(['name' => 'Other']);
        $invoice = fn (string $ref, Customer $c, int $amount, string $date) => EntryDraft::forRef('inv', $ref, 'issue', $date, "Invoice {$ref}")
            ->increase('1200', $amount, $c)->increase('4000', $amount);
        $this->accounting->post($this->ledger, $invoice('1', $this->customer, 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $invoice('2', $other, 7_000, '2026-01-11'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, $invoice('3', $this->customer, 300, '2026-03-02'));
        $this->accounting->post($this->ledger, $invoice('4', $other, 9_000, '2026-03-03'));

        $lines = $this->accounting->statement($this->ledger->account('1200'), '2026-02-01', '2026-03-31', party: $this->customer)->all();

        $this->assertSame([[300, 1_300]], array_map(fn ($l) => [$l->debit, $l->balance], $lines));
        $usd = $this->accounting->statement($this->ledger->account('1200'), '2026-02-01', '2026-03-31', party: $other, currency: 'USD')->all();
        $this->assertSame([[9_000, 16_000]], array_map(fn ($l) => [$l->debit, $l->balance], $usd));
    }

    public function test_reads_refuse_an_unsaved_party_and_an_unknown_currency(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-03-02', 'x')
            ->increase('1200', 1_000, $this->customer)->increase('4000', 1_000));
        $ar = $this->ledger->account('1200');
        $unsaved = new Customer(['name' => 'x']);

        foreach ([
            'balance' => fn () => $this->accounting->balance($ar, party: $unsaved),
            'baseBalance' => fn () => $this->accounting->baseBalance($ar, party: $unsaved),
            'statement' => fn () => $this->accounting->statement($ar, '2026-03-01', '2026-03-31', party: $unsaved),
        ] as $what => $read) {
            try {
                $read();
                $this->fail("{$what} read an unsaved party as zero");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidEntry::class);
        $this->accounting->statement($ar, '2026-03-01', '2026-03-31', currency: 'XYZ');
    }

    public function test_a_reopen_before_the_books_start_is_refused_and_leaves_no_row(): void
    {
        $ledger = $this->accounting->createLedger('Late start', 'USD', startsOn: '2019-01-01', timezone: 'UTC');
        try {
            $this->accounting->reopenPeriod($ledger, '2018-06');
            $this->fail('reopened a month before the books start');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('before the books start', $e->getMessage());
        }

        $this->assertSame('2019-01', $this->accounting->hardClosePeriod($ledger, '2019-01')->key);
    }

    public function test_rows_left_before_a_moved_start_do_not_block_closes(): void
    {
        $ledger = $this->accounting->createLedger('Moved start', 'USD', '2026-01-01', 'UTC');
        $this->accounting->preparePeriods($ledger, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2026-02-28'));
        $ledger->update(['starts_on' => '2026-01-01']);     // allowed: nothing is posted yet

        $this->assertSame('soft_closed', $this->accounting->softClosePeriod($ledger, '2026-01')->status->value);
        $this->assertSame('closed', $this->accounting->hardClosePeriod($ledger, '2026-01')->status->value);
        $this->assertSame('closed', $this->accounting->hardClosePeriod($ledger, '2026-02')->status->value);
    }

    public function test_a_swapped_date_range_is_refused_not_read_as_empty(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000));
        foreach ([
            'income statement' => fn () => $this->accounting->incomeStatement($this->ledger, '2026-12-31', '2026-01-01'),
            'statement' => fn () => $this->accounting->statement($this->ledger->account('1100'), '2026-03-31', '2026-03-01'),
        ] as $what => $read) {
            try {
                $read();
                $this->fail("{$what} read a swapped range");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('starts after it ends', $e->getMessage(), $what);
            }
        }
        $this->assertSame(1_000, $this->accounting->incomeStatement($this->ledger, '2026-01-01', '2026-12-31')->netIncome());
    }

    public function test_a_statement_credit_of_exactly_2_pow_63_overflows_cleanly(): void
    {
        config(['accounting.posting.max_line_amount' => null]);
        // Two credits of 2^62 on cash in one entry: the entry's net is -2^63.
        $this->accounting->post($this->ledger, EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->decrease('1100', 2 ** 62)->decrease('1100', 2 ** 62)->increase('5000', 2 ** 62)->increase('5000', 2 ** 62));

        $this->expectException(\OverflowException::class);
        $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31')->all();
    }

    public function test_a_close_committed_while_a_balance_is_read_is_not_lost(): void
    {
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 2_000, '2026-02-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        // January closes right after the reader summed the certificates.
        $closed = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$closed) {
            if (! $closed && str_contains($query->sql, 'accounting_period_balances')) {
                $closed = true;
                $this->accounting->hardClosePeriod($this->ledger, '2026-01');
            }
        });

        $this->assertSame(3_000, $this->bal('1100'));
        $this->assertTrue($closed);
        $this->assertSame(3_000, $this->bal('1100'));
    }

    public function test_a_reopen_behind_a_hard_close_leaves_no_row(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        try {
            $this->accounting->reopenPeriod($this->ledger, '2025-06');
            $this->fail('reopened a month before the books start');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('before the books start', $e->getMessage());
        }

        $this->assertFalse($this->ledger->periods()->where('key', '2025-06')->exists());
        $this->assertSame('2026-02', $this->accounting->hardClosePeriod($this->ledger, '2026-02')->key);
    }

    public function test_reopening_an_idle_month_reopens_the_later_soft_closes(): void
    {
        $this->freezeAt('2026-04-15 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $this->accounting->softClosePeriod($this->ledger, '2026-03');

        $this->assertSame('open', $this->accounting->reopenPeriod($this->ledger, '2026-01')->status->value);
        $this->assertSame(['open'], $this->ledger->periods()->pluck('status')->map(fn ($s) => $s->value)->unique()->values()->all());
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-15'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame('2026-02', $this->accounting->hardClosePeriod($this->ledger, '2026-02')->key);
    }

    public function test_no_period_past_a_year_end_closes_before_that_year_is_closed(): void
    {
        $this->startBooksOn('2025-12-01');
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-12-10'));

        // Closing January would leave 2025's closing date behind a hard close for good.
        try {
            $this->accounting->hardClosePeriod($this->ledger, '2026-01');
            $this->fail('closed a period past an unclosed year end');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('Post the year-end close of fiscal year 2025 before hard-closing 2026-01', $e->getMessage());
        }

        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2025-12');
        $this->assertSame([100, 0], [$this->bal('3900'), $this->bal('4000')]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_detailed_statement_reads_counter_accounts_from_the_whole_entry(): void
    {
        // Cash and fees up; receivable and revenue down: the pairing splits cash between two credits.
        $this->accounting->post($this->ledger, EntryDraft::forRef('t', '1', 'p', '2026-03-02', 'Mixed')
            ->increase('1100', 50)->increase('5000', 10)
            ->decrease('1200', 30, $this->customer)->increase('4000', 30));

        $lines = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31', detailed: true)->all();

        // Stored over two transfers, shown as the one line written.
        $this->assertSame(2, DB::table('accounting_transfers')->where('debit_account_id', $this->ledger->account('1100')->getKey())->count());
        $this->assertCount(1, $lines);
        $this->assertSame([50, ['1200', '4000']], [$lines[0]->debit, $lines[0]->counterAccounts]);
    }

    public function test_recorded_times_are_utc_instants_whatever_the_app_timezone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        try {
            $entry = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
            $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

            foreach ([
                [$entry->created_at, DB::table('accounting_entries')->where('id', $entry->getKey())->value('created_at'), true],
                [$period->closed_at, DB::table('accounting_periods')->where('id', $period->getKey())->value('closed_at'), true],
                [$period->created_at, DB::table('accounting_periods')->where('id', $period->getKey())->value('created_at'), false],
            ] as [$read, $stored, $stampedByTrigger]) {
                // Stored as UTC wall time, read back as that instant.
                $this->assertSame(substr((string) $stored, 0, 19), $read->utc()->format('Y-m-d H:i:s'));
                if (self::usingPgsql() && $stampedByTrigger) {
                    $this->assertEqualsWithDelta(time(), $read->getTimestamp(), 120);   // the database clock
                }
            }
            if (! self::usingPgsql()) {
                // The frozen test clock, 10:00 UTC, not Tokyo's 19:00.
                $this->assertSame('2026-03-15 10:00:00', substr((string) DB::table('accounting_entries')->value('created_at'), 0, 19));
            }
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_ledgers_and_accounts_record_utc_like_every_other_row(): void
    {
        $zone = date_default_timezone_get();
        $this->freezeAt('2026-03-15 10:00:00.700000');   // UTC; whole seconds are cut, not rounded up
        date_default_timezone_set('Asia/Tehran');
        try {
            $ledger = $this->accounting->createLedger('Tehran app', 'USD', '2026-01-01', 'UTC');
            $this->accounting->seedChart($ledger, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);
            $account = $ledger->account('1100');
            $account->update(['name' => 'Cash at bank']);

            foreach ([
                [$ledger->fresh()->created_at, DB::table('accounting_ledgers')->where('id', $ledger->getKey())->value('created_at')],
                [$account->fresh()->created_at, DB::table('accounting_accounts')->where('id', $account->getKey())->value('created_at')],
                [$account->fresh()->updated_at, DB::table('accounting_accounts')->where('id', $account->getKey())->value('updated_at')],
            ] as [$read, $stored]) {
                // The frozen clock, 10:00 UTC, not Tehran's 13:30, in whole seconds as the column holds.
                $this->assertSame('2026-03-15 10:00:00', (string) $stored);
                $this->assertSame('2026-03-15 13:30:00', $read->format('Y-m-d H:i:s'));
            }
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_a_close_refused_for_an_earlier_month_writes_no_rows(): void
    {
        $this->startBooksOn('2016-01-01');      // a start years too early: every month since must close first
        $rows = DB::table('accounting_periods')->count();

        try {
            $this->accounting->hardClosePeriod($this->ledger, '2026-02');
            $this->fail('closed past ten years of open months');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('Close 2016-01 before 2026-02', $e->getMessage());
        }
        $this->assertSame($rows, DB::table('accounting_periods')->count());

        // The fix while nothing is hard-closed: move the start.
        $this->startBooksOn('2026-01-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame('closed', $this->accounting->hardClosePeriod($this->ledger, '2026-02')->status->value);
    }

    public function test_period_helpers_take_y_m_d_strings(): void
    {
        $this->accounting->preparePeriods($this->ledger, '2026-03-01', '2026-05-31');

        $this->assertSame(['2026-03', '2026-04', '2026-05'], DB::table('accounting_periods')->orderBy('starts_on')->pluck('key')->all());
        $this->assertSame('2026-04', $this->accounting->periodKey($this->ledger, '2026-04-30'));
    }
}
