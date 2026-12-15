<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\PeriodBalance;
use Jd1378\Accounting\Models\Transfer;
use Jd1378\Accounting\Support\AccountingDb;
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

    public function test_journal_rows_are_never_created_through_eloquent(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        $transfer = DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->first();
        $period = $entry->period;

        // Mass-assigned attributes would skip every posting rule the database does not hold.
        foreach ([
            'entry' => fn () => Entry::query()->create(['ledger_id' => $this->ledger->getKey(), 'period_id' => $period->getKey(), 'entry_date' => '2026-03-10',
                'description' => 'forged', 'source_type' => 'accounting_entry', 'source_id' => $entry->getKey(), 'purpose' => 'reversal',
                'fingerprint' => str_repeat('0', 64), 'transfer_count' => 0, 'is_reversal' => false, 'created_at' => now()]),
            'transfer' => fn () => Transfer::query()->forceCreate(array_merge((array) $transfer, ['id' => null, 'seq' => 2])),
            'period balance' => fn () => PeriodBalance::query()->create(['period_id' => $period->getKey(), 'account_id' => $transfer->debit_account_id,
                'currency' => 'USD', 'party_key' => '', 'net_amount' => 1, 'base_debit' => 1, 'base_credit' => 0]),
        ] as $what => $create) {
            try {
                $create();
                $this->fail("created a {$what} through Eloquent");
            } catch (ImmutableRecord $e) {
                $this->assertStringContainsString('written by the package only', $e->getMessage(), $what);
            }
        }
        $this->assertSame(1, $this->entryCount());
        $this->assertSame(1, DB::table('accounting_transfers')->count());
        $this->assertSame(0, DB::table('accounting_period_balances')->count());
    }

    public function test_a_currency_created_through_eloquent_is_checked_like_a_defined_one(): void
    {
        foreach ([['usd', 2], ['XYZ', 20], ['XYZ', -1], ['XYZ', 'two']] as [$code, $decimals]) {
            try {
                Currency::query()->create(['code' => $code, 'decimals' => $decimals]);
                $this->fail("created currency {$code} with {$decimals} decimals");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(8, Currency::query()->create(['code' => 'XYZ', 'decimals' => 8])->decimals);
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

    public function test_identity_and_rule_changes_lock_their_row_until_they_commit(): void
    {
        // A posting share-locks the ledger and its accounts: the check must
        // wait for one in flight and keep new ones out until the write commits.
        $db = AccountingDb::connection();
        $locks = [];
        $db->listen(function ($q) use ($db, &$locks) {
            if (preg_match('/^select \* from "accounting_(ledgers|accounts)" where "accounting_\1"\."id" = \?/', $q->sql)) {
                $locks[] = [$db->transactionLevel() > 0, $db->getDriverName() !== 'pgsql' || str_contains($q->sql, 'for update')];
            }
        });
        $cash = $this->ledger->account('1100');
        $this->ledger->update(['timezone' => 'Europe/Berlin']);
        $cash->update(['never_negative' => true]);

        $this->assertSame([[true, true], [true, true]], $locks);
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
