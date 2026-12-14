<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class ReversalTest extends TestCase
{
    public function test_a_reversal_is_the_mirror_dated_today(): void
    {
        $original = $this->accounting->post($this->ledger,
            EntryDraft::forRef('test_invoice', 'INV-1', 'issue', '2026-03-10', 'Invoice')
                ->debit('1200', 11_000, $this->customer)->credit('4000', 10_000)->credit('2300', 1_000));

        $reversal = $this->accounting->reverse($original, 'wrong customer');

        $this->assertSame($original->getKey(), $reversal->reverses_entry_id);
        $this->assertSame('2026-03-15', $reversal->entry_date->toDateString());
        $this->assertSame([-11_000, 10_000, 1_000], $reversal->lines->pluck('amount')->all());
        $this->assertSame($this->customer->getKey(), (int) $reversal->lines->first()->party_id);
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1200')));
        $this->assertSame($reversal->getKey(), $original->fresh()->reversal->getKey());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_reversing_twice_returns_the_same_reversal(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1'));

        $a = $this->accounting->reverse($original, 'typo');
        $b = $this->accounting->reverse($original->fresh(), 'typo again');

        $this->assertSame($a->getKey(), $b->getKey());
        $this->assertSame(2, $this->entryCount());
    }

    public function test_a_reversal_cannot_be_reversed(): void
    {
        $reversal = $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S1')), 'typo');

        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($reversal, 'undo the undo');
    }

    public function test_a_reversal_needs_a_reason(): void
    {
        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S1')), '  ');
    }

    public function test_an_archived_account_can_still_be_reversed(): void
    {
        $original = $this->accounting->post($this->ledger,
            EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'rent')->debit('5000', 300)->credit('1100', 300));
        $this->ledger->account('5000')->update(['archived_at' => now()]);

        $this->accounting->reverse($original, 'duplicate bill');

        $this->assertSame(0, $this->accounting->balance($this->ledger->account('5000')));
    }
}
