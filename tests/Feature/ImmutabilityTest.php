<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Tests\TestCase;

class ImmutabilityTest extends TestCase
{
    public function test_an_entry_cannot_be_updated(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(ImmutableRecord::class);
        $entry->update(['description' => 'edited']);
    }

    public function test_a_line_cannot_be_deleted(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(ImmutableRecord::class);
        $entry->lines->first()->delete();
    }

    public function test_an_account_type_never_changes(): void
    {
        $this->expectException(ImmutableRecord::class);
        $this->ledger->account('4000')->update(['type' => 'expense']);
    }

    public function test_posting_rules_of_a_used_account_are_fixed(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(ImmutableRecord::class);
        $this->ledger->account('1100')->update(['requires_party' => true]);
    }

    public function test_an_account_can_be_renamed(): void
    {
        $this->ledger->account('4000')->update(['name' => 'Revenue']);

        $this->assertSame('Revenue', $this->ledger->account('4000')->name);
    }
}
