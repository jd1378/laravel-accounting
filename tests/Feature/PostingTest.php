<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Models\Line;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class PostingTest extends TestCase
{
    public function test_posts_a_compound_balanced_entry(): void
    {
        $entry = $this->accounting->post($this->ledger,
            EntryDraft::forRef('test_invoice', 'INV-1', 'issue', '2026-03-10', 'Invoice INV-1')
                ->debit('1200', 11_000, $this->customer)
                ->credit('4000', 10_000)
                ->credit('2300', 1_000));

        $this->assertSame('JE-2026-000001', $entry->number);
        $this->assertSame('2026-03', $entry->period->key);
        $this->assertSame(3, $entry->line_count);
        $this->assertSame([11_000, -10_000, -1_000], $entry->lines->pluck('amount')->all());
        $this->assertSame(0, (int) Line::query()->sum('amount'));

        $this->assertSame(11_000, $this->accounting->balance($this->ledger->account('1200')));
        $this->assertSame(11_000, $this->accounting->balance($this->ledger->account('1200'), null, $this->customer));
        $this->assertSame(10_000, $this->accounting->balance($this->ledger->account('4000')));
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
    }

    public function test_refuses_an_unbalanced_entry(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->debit('1100', 100)->credit('4000', 99));
    }

    public function test_refuses_a_single_line_entry(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')->debit('1100', 100));
    }

    public function test_refuses_an_unknown_account(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->debit('9999', 100)->credit('4000', 100));
    }

    public function test_refuses_a_group_account(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->debit('1000', 100)->credit('4000', 100));
    }

    public function test_a_control_account_needs_a_party(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->debit('1200', 100)->credit('4000', 100));
    }

    public function test_refuses_an_archived_account(): void
    {
        $this->ledger->account('5000')->update(['archived_at' => now()]);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->debit('5000', 100)->credit('1100', 100));
    }

    public function test_refuses_an_amount_over_the_cap(): void
    {
        config(['accounting.posting.max_line_amount' => 1_000]);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_001));
    }

    public function test_refuses_a_date_too_far_ahead(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-05-01'));
    }

    public function test_refuses_a_date_before_the_books_start(): void
    {
        $this->ledger->update(['starts_on' => '2026-03-01']);

        $this->expectException(PeriodClosed::class);
        $this->accounting->post($this->ledger->fresh(), $this->sale('S1', 100, '2026-02-28'));
    }

    public function test_debit_and_credit_take_positive_amounts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')->debit('1100', -5);
    }

    public function test_a_failed_post_leaves_nothing_behind(): void
    {
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
                ->debit('1100', 100)->credit('9999', 100));
        } catch (InvalidEntry) {
        }

        $this->assertSame(0, $this->entryCount());
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $this->assertSame('JE-2026-000001', \Jd1378\Accounting\Models\Entry::query()->value('number'));
    }

    public function test_ledgers_are_isolated(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);

        $this->accounting->post($this->ledger, $this->sale('S1', 500));
        $this->accounting->post($other, $this->sale('S1', 700));

        $this->assertSame(500, $this->accounting->balance($this->ledger->account('1100')));
        $this->assertSame(700, $this->accounting->balance($other->account('1100')));
        $this->assertSame(2, $this->entryCount());
    }

    public function test_line_count_is_capped_at_the_column_limit(): void
    {
        $draft = EntryDraft::forRef('x', 'big', 'r', '2026-03-10', 'big');
        for ($i = 0; $i < 16_384; $i++) {
            $draft->debit('1100', 1)->credit('4000', 1);
        }

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $draft);
    }

    public function test_a_control_account_needs_a_party_type_too(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->signedLine(new \Jd1378\Accounting\Posting\DraftLine('1200', 100, null, '1'))
            ->credit('4000', 100));
    }

    public function test_a_ledger_with_entries_keeps_its_identity(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(\Jd1378\Accounting\Exceptions\ImmutableRecord::class);
        $this->ledger->update(['timezone' => 'Asia/Tehran']);
    }

    public function test_an_account_parent_must_be_a_group_of_the_same_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1300', 'name' => 'Bad child', 'type' => 'asset', 'parent' => '1100'],
        ]);
    }

    public function test_an_account_parent_cannot_have_another_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2900', 'name' => 'Bad child', 'type' => 'liability', 'parent' => '1000'],
        ]);
    }

    public function test_open_periods_creates_rows_ahead(): void
    {
        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-06-30'));

        $this->assertSame(['2026-03', '2026-04', '2026-05', '2026-06'],
            $this->ledger->periods()->orderBy('starts_on')->pluck('key')->all());
    }
}
