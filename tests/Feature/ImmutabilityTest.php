<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Tests\TestCase;

class ImmutabilityTest extends TestCase
{
    public function test_entries_and_transfers_cannot_change(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        try {
            $entry->update(['description' => 'edited']);
            $this->fail('entry updated');
        } catch (ImmutableRecord) {
        }
        $this->expectException(ImmutableRecord::class);
        $entry->transfers->first()->delete();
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
        $this->ledger->account('1100')->update(['parties' => 'required']);
    }

    public function test_an_account_can_be_renamed(): void
    {
        $this->ledger->account('4000')->update(['name' => 'Revenue']);

        $this->assertSame('Revenue', $this->ledger->account('4000')->name);
    }

    public function test_a_rollback_outside_tests_does_not_erase_the_books(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100));
        $this->app['env'] = 'production';
        try {
            \Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--force' => true]);
            $this->fail('a rollback dropped tables that hold ledgers');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('purgeLedger()', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(1, $this->entryCount());
        $this->assertSame(100, $this->bal('1100'));
        $this->assertTrue($this->accounting->verify()->ok());
    }
}
