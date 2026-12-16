<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Tests\TestCase;
use LogicException;

class SequenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['accounting.numbering.enabled' => true]);
    }

    public function test_entries_are_not_numbered_by_default(): void
    {
        $default = (require __DIR__.'/../../config/accounting.php')['numbering'];
        $this->assertFalse($default['enabled']);

        // Both the shipped config and a published copy that leaves the key out.
        foreach ([$default, []] as $i => $numbering) {
            config(['accounting.numbering' => $numbering]);
            $this->assertNull($this->accounting->post($this->ledger, $this->sale("S{$i}"))->number);
        }
        $this->assertSame(0, DB::table('accounting_sequences')->where('series', '-JE')->count());
        $this->assertSame([], $this->accounting->verify()->breaches);

        // The journal's series stays reserved, so numbering can be turned on for a later year.
        $this->expectException(\InvalidArgumentException::class);
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'JE', '2027'));
    }

    public function test_entry_numbers_restart_each_fiscal_year(): void
    {
        $this->startBooksOn('2025-12-01');
        $a = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-12-30'));
        $b = $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-02'));
        $c = $this->accounting->post($this->ledger, $this->sale('S3', 100, '2025-12-31'));

        $this->assertSame(['JE-2025-000001', 'JE-2026-000001', 'JE-2025-000002'], [$a->number, $b->number, $c->number]);
    }

    public function test_numbers_need_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        $this->accounting->nextNumber($this->ledger, 'INV', '2026');
    }

    public function test_a_rolled_back_number_is_reused(): void
    {
        DB::transaction(fn () => $this->assertSame(1, $this->accounting->nextNumber($this->ledger, 'INV', '2026')));
        try {
            DB::transaction(function () {
                $this->assertSame(2, $this->accounting->nextNumber($this->ledger, 'INV', '2026'));
                throw new \RuntimeException('document failed to save');
            });
        } catch (\RuntimeException) {
        }

        DB::transaction(fn () => $this->assertSame(2, $this->accounting->nextNumber($this->ledger, 'INV', '2026')));
    }

    public function test_gapless_check_handles_like_wildcards_in_the_series(): void
    {
        config(['accounting.numbering.series' => 'J_E%']);
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    public function test_the_entry_series_is_not_for_documents(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'JE', '2026'));
    }

    public function test_the_allocator_refuses_the_entry_series_too(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        // A number taken there would leave a gap in the journal for good.
        $this->expectException(\InvalidArgumentException::class);
        DB::transaction(fn () => app(\Jd1378\Accounting\Sequences\SequenceAllocator::class)->next($this->ledger, 'JE', '2026'));
    }

    public function test_an_unsaved_ledger_has_no_numbers(): void
    {
        $this->expectException(LogicException::class);
        DB::transaction(fn () => $this->accounting->nextNumber(new \Jd1378\Accounting\Models\Ledger(['name' => 'x']), 'INV', '2026'));
    }

    public function test_a_series_never_contains_the_separator(): void
    {
        // ('A-1', '2') and ('A', '1-2') would both print as A-1-2-000001.
        foreach ([
            'nextNumber' => fn () => DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'A-1', '2')),
            'format' => fn () => \Jd1378\Accounting\Sequences\SequenceAllocator::format('A-1', '2', 1),
        ] as $what => $call) {
            try {
                $call();
                $this->fail("{$what} took a series with '-'");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("has no '-'", $e->getMessage());
            }
        }
        $this->assertSame(1, DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'A', '1-2')));
    }

    public function test_a_fiscal_year_keeps_the_series_it_started_with(): void
    {
        $this->startBooksOn('2025-12-01');
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-12-30'));
        config(['accounting.numbering.series' => 'GL']);
        $this->assertSame('GL-2026-000001', $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-02'))->number);
        // 2025's late postings (a late entry, its year-end close) stay in its series.
        $this->assertSame('JE-2025-000002', $this->accounting->post($this->ledger, $this->sale('S3', 100, '2025-12-31'))->number);
        $this->assertSame('JE-2025-000003', $this->accounting->postYearEndClose($this->ledger, '2025', '3900')->number);
        $this->assertSame('GL-2026-000002', $this->accounting->post($this->ledger, $this->sale('S4', 100, '2026-01-03'))->number);
        $this->assertSame([], $this->accounting->verify()->breaches);

        // A series that numbered entries is the ledger's, whatever the setting says now.
        foreach (['JE', 'GL'] as $series) {
            try {
                DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, $series, '2025'));
                $this->fail("{$series} numbered a document");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('numbers journal entries', $e->getMessage());
            }
        }
    }

    public function test_a_fiscal_year_keeps_whether_it_is_numbered(): void
    {
        $this->startBooksOn('2024-12-01');
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2024-12-30'));
        config(['accounting.numbering.enabled' => true]);
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2025-12-30'));
        $this->assertSame('JE-2025-000001', DB::table('accounting_entries')->whereNotNull('number')->value('number'));
        // Switched on from 2025: 2024's close stays unnumbered, so 2024 has no gap.
        $this->assertNull($this->accounting->postYearEndClose($this->ledger, '2024', '3900')->number);
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->post($this->ledger, $this->sale('S3', 100, '2026-01-02'));
        // Switched off from 2026: 2025's close is still numbered, and 2025 still checked.
        $this->assertSame('JE-2025-000002', $this->accounting->postYearEndClose($this->ledger, '2025', '3900')->number);
        $this->assertNull(DB::table('accounting_entries')->where('entry_date', '2026-01-02')->value('number'));
        $this->assertSame([], $this->accounting->verify()->breaches);

        DB::table('accounting_sequences')->where('series', '-JE')->increment('next_value');
        $this->assertSame(['JE-2025-* has 2 entries numbered 1..2 for 3 issued numbers'], array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
    }

    public function test_an_entry_series_too_long_for_the_number_is_refused(): void
    {
        config(['accounting.numbering.series' => str_repeat('S', 17)]);
        try {
            $this->accounting->post($this->ledger, $this->sale('S1'));
            $this->fail('took a series whose numbers overflow the column');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('too long', $e->getMessage());
        }
        $this->assertSame(0, $this->entryCount());

        config(['accounting.numbering.series' => str_repeat('S', 16)]);
        $this->assertSame(str_repeat('S', 16).'-2026-000001', $this->accounting->post($this->ledger, $this->sale('S1'))->number);
    }

    public function test_verify_checks_every_series_entries_were_numbered_in(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $this->accounting->post($this->ledger, $this->sale('S2'));
        config(['accounting.numbering.series' => 'GL']);
        // As if the setting had changed mid-year before the posting guard existed.
        DB::table('accounting_entries')->where('number', 'JE-2026-000002')->update(['number' => 'GL-2026-000001']);
        DB::table('accounting_sequences')->where('series', '-JE')->update(['next_value' => 2]);
        DB::table('accounting_sequences')->insert(['ledger_id' => $this->ledger->getKey(), 'series' => '-GL', 'scope' => '2026', 'next_value' => 2]);
        $this->assertSame(['fiscal year 2026 is numbered in 2 series (GL, JE)'], array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));

        // The old series' counter is still checked: a number taken without an entry is a gap.
        DB::table('accounting_sequences')->where('series', '-JE')->update(['next_value' => 3]);
        $this->assertContains('JE-2026-* has 1 entries numbered 1..1 for 2 issued numbers', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
    }

    public function test_a_year_does_not_continue_a_document_counter(): void
    {
        DB::transaction(function () {
            foreach ([1, 2, 3] as $n) {
                $this->assertSame($n, $this->accounting->nextNumber($this->ledger, 'INV', '2026'));
            }
        });
        config(['accounting.numbering.series' => 'INV']);
        try {
            $this->accounting->post($this->ledger, $this->sale('S1'));
            $this->fail('the journal started at INV-2026-000004');
        } catch (\Jd1378\Accounting\Exceptions\InvalidEntry $e) {
            $this->assertStringContainsString('already issued 3 numbers', $e->getMessage());
        }
        $this->assertSame(0, $this->entryCount());
        $this->assertSame(4, (int) DB::table('accounting_sequences')->where('series', 'INV')->value('next_value'));

        config(['accounting.numbering.series' => 'JE']);
        $this->assertSame('JE-2026-000001', $this->accounting->post($this->ledger, $this->sale('S1'))->number);
    }

    public function test_a_series_that_reads_as_false_numbers_the_whole_year(): void
    {
        config(['accounting.numbering.series' => '0']);
        $this->assertSame('0-2026-000001', $this->accounting->post($this->ledger, $this->sale('S1'))->number);
        $this->assertSame('0-2026-000002', $this->accounting->post($this->ledger, $this->sale('S2'))->number);
    }

    public function test_a_years_first_posting_takes_the_lock_every_setting_shares(): void
    {
        $this->startBooksOn('2025-12-01');
        $lock = fn (string $year) => DB::table('accounting_sequences')->where('series', \Jd1378\Accounting\Posting\Poster::YEAR_LOCK)->where('scope', $year)->value('next_value');
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-12-30'));
        config(['accounting.numbering.enabled' => true]);
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-02'));
        $this->accounting->post($this->ledger, $this->sale('S3', 100, '2026-01-03'));

        // Taken once per year, numbered or not; later postings follow the year without it.
        $this->assertSame([2, 2], [(int) $lock('2025'), (int) $lock('2026')]);
        $this->assertSame([], $this->accounting->verify()->breaches);
        $this->expectException(\InvalidArgumentException::class);
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, \Jd1378\Accounting\Posting\Poster::YEAR_LOCK, '2027'));
    }

    public function test_numbers_swapped_between_two_years_are_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        $this->startBooksOn('2025-01-01');
        $a = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-12-30'));
        $b = $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-02'));
        foreach ([[$a, 'x'], [$b, $a->number], [$a, $b->number]] as [$entry, $number]) {
            DB::table('accounting_entries')->where('id', $entry->getKey())->update(['number' => $number]);
        }
        $this->assertSame(['1 entries numbered JE-2025-* are of another fiscal year', '1 entries numbered JE-2026-* are of another fiscal year'],
            array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
    }

    public function test_an_entry_deleted_from_the_middle_leaves_a_reported_gap(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        foreach (['S1', 'S2', 'S3'] as $ref) {
            $entries[] = $this->accounting->post($this->ledger, $this->sale($ref))->getKey();
        }
        $this->assertTrue($this->accounting->verify()->ok());
        DB::table('accounting_transfers')->where('entry_id', $entries[1])->delete();
        DB::table('accounting_entries')->where('id', $entries[1])->delete();

        $report = $this->accounting->verify();
        $this->assertFalse($report->ok());
        $this->assertSame(['JE-2026-* has 2 entries numbered 1..3 for 3 issued numbers'], array_map(fn ($b) => $b->message, $report->breaches));
    }
}
