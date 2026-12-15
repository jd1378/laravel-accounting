<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Tests\TestCase;
use LogicException;

class SequenceTest extends TestCase
{
    public function test_entry_numbers_restart_each_fiscal_year(): void
    {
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
}
