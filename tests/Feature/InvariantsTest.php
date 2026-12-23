<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;

class InvariantsTest extends TestCase
{
    public function test_a_healthy_ledger_passes_every_check(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-01-11')), 'dup');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, $this->sale('S3', 700));

        $this->assertSame([], $this->accounting->verify()->breaches);
        $this->artisan('accounting:verify')->assertExitCode(0);
    }

    public function test_a_raw_write_that_bypasses_the_app_is_caught(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $tamper = fn () => DB::table('accounting_transfers')->insert([
            'entry_id' => $entry->getKey(), 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-01-10', 'seq' => 2,
            'debit_account_id' => $this->ledger->account('5000')->getKey(),
            'credit_account_id' => $this->ledger->account('1100')->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 999, 'base_amount' => 999, 'kind' => 'normal',
        ]);

        if (self::usingPgsql()) {
            // The database refuses it outright.
            $this->expectException(PDOException::class);
            $tamper();

            return;
        }

        // SQLite has no guards: the invariants are the safety net.
        $tamper();
        $names = array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches);

        $this->assertContains('entries_well_formed', $names);
        $this->assertContains('closed_periods_unchanged', $names);
        $this->artisan('accounting:verify')->assertExitCode(1);
    }

    public function test_a_period_hard_closed_before_it_ended_is_reported(): void
    {
        config(['accounting.periods.allow_early_close' => true]);
        foreach (['2026-01', '2026-02', '2026-03', '2026-04'] as $key) {   // today is 2026-03-15
            $this->accounting->hardClosePeriod($this->ledger, $key);
        }
        $found = fn () => array_map(fn ($b) => [$b->context['period'], $b->severity], array_values(array_filter(
            $this->accounting->verify()->breaches, fn ($b) => $b->invariant === 'closed_periods_unchanged')));

        // Allowed early, but not before the period began: postings up to its end are refused.
        $this->assertSame([['2026-04', Severity::Attention]], $found());

        // A close the package would have refused (e.g. a raw write of a 2099 period).
        config(['accounting.periods.allow_early_close' => false]);
        $this->assertSame([['2026-03', Severity::Integrity], ['2026-04', Severity::Integrity]], $found());

        $this->freezeAt('2026-05-01 00:00:00');
        $this->assertSame([], $found());
    }

    public function test_raw_writes_that_used_to_pass_verify_are_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these raw writes.');
        }
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 500, '2026-01-10'));
        $other = $this->accounting->post($this->ledger, $this->sale('S2', 70, '2026-02-10'));
        $gone = $this->accounting->createLedger('Gone', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($gone, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);

        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            // A sale relabelled as a year-end close leaves the income statement.
            DB::table('accounting_entries')->where('id', $sale->getKey())->update(['source_type' => 'accounting_fiscal_year']);
            DB::table('accounting_periods')->where('id', $other->period_id)->delete();
            DB::table('accounting_ledgers')->where('id', $gone->getKey())->delete();
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertContains("ledger_exists: accounts or periods of ledger {$gone->getKey()} remain, but the ledger does not exist; they were not checked", $messages);
        $this->assertContains("entries_well_formed: entry {$sale->getKey()} is marked a year-end close but is not keyed and dated as one", $messages);
        $this->assertContains("entries_within_their_period: entry {$other->getKey()} belongs to no period", $messages);
    }

    public function test_a_transfer_moved_to_another_ledger_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses this raw write.');
        }
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');

        foreach ([$other->getKey(), 'NO-SUCH-LEDGER'] as $ledgerId) {
            DB::statement('PRAGMA foreign_keys = OFF');
            try {
                DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->update(['ledger_id' => $ledgerId]);
            } finally {
                DB::statement('PRAGMA foreign_keys = ON');
            }

            $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify([$this->ledger])->breaches);
            $this->assertContains("entries_well_formed: entry {$entry->getKey()} has 0 of its 1 transfers", $messages, $ledgerId);
        }
    }

    public function test_one_account_between_two_party_types_is_not_malformed(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '2200', 'name' => 'Deposits', 'type' => 'liability', 'parties' => 'optional']]);
        $invoice = \Jd1378\Accounting\Tests\Fixtures\Invoice::query()->create(['number' => 'I-1']);
        $this->assertSame((string) $this->customer->getKey(), (string) $invoice->getKey());   // same id, other type

        $this->accounting->post($this->ledger, EntryDraft::forRef('move', '1', 'move', '2026-03-10', 'Move')
            ->increase('2200', 100, $this->customer)->decrease('2200', 100, $invoice));

        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    public function test_raw_rows_a_constraint_would_refuse_are_reported_on_sqlite(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these rows itself.');
        }
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        $raw = fn (array $row) => DB::table('accounting_transfers')->insert($row + [
            'entry_id' => $entry->getKey(), 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10',
            'debit_account_id' => $this->ledger->account('5000')->getKey(), 'credit_account_id' => $this->ledger->account('1100')->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 1, 'base_amount' => 1, 'kind' => 'normal',
        ]);

        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            $raw(['seq' => 2, 'debit_party_type' => 'customer']);                                        // type without id
            $raw(['seq' => 3, 'currency' => 'EUR', 'base_currency' => 'EUR']);                             // not the ledger's base
            $raw(['seq' => 4, 'entry_id' => 'NO-SUCH-ENTRY']);                                             // orphan entry
            $raw(['seq' => 5, 'debit_account_id' => 'NO-SUCH-ACCOUNT']);                                   // orphan account
            DB::table('accounting_entries')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'ledger_id' => $this->ledger->getKey(),
                'period_id' => $entry->period_id, 'entry_date' => '2026-03-10', 'description' => 'raw', 'source_type' => 'raw',
                'source_id' => '1', 'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'transfer_count' => 0, 'created_at' => now()]);
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertCount(2, preg_grep('/^entries_well_formed: transfer \d+ is malformed/', $messages));
        $this->assertCount(1, preg_grep('/^entries_well_formed: entry \w+ has 0 of its 0 transfers/', $messages));
        $this->assertCount(2, preg_grep('/^transfers_match_their_accounts: debit side/', $messages));
    }

    public function test_a_reversal_that_is_not_an_exact_mirror_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('Raw entries need the triggers bypassed.');
        }
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100));
        $id = (string) \Illuminate\Support\Str::ulid();
        DB::table('accounting_entries')->insert(['id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $original->period_id,
            'entry_date' => '2026-03-10', 'description' => 'forged', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
            'fingerprint' => str_repeat('0', 64), 'transfer_count' => 3, 'reverses_entry_id' => $original->getKey(),
            'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => now()]);
        $row = fn (int $seq, string $debit, string $credit) => DB::table('accounting_transfers')->insert([
            'entry_id' => $id, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'seq' => $seq,
            'debit_account_id' => $this->ledger->account($debit)->getKey(), 'credit_account_id' => $this->ledger->account($credit)->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 100, 'base_amount' => 100, 'kind' => 'normal',
        ]);
        $row(1, '4000', '1100');     // the true mirror
        $row(2, '5000', '2300');     // plus two rows on other accounts
        $row(3, '2300', '5000');     // that net to zero

        $this->assertContains('reversals_mirror_originals', array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches));
    }

    public function test_a_period_key_the_calendar_rejects_is_a_breach_not_a_crash(): void
    {
        DB::table('accounting_periods')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'ledger_id' => $this->ledger->getKey(),
            'key' => '2030-Q1', 'fiscal_year' => '2030', 'starts_on' => '2030-01-01', 'ends_before' => '2030-04-01', 'status' => 'open']);

        $breaches = $this->accounting->verify()->breaches;

        $this->assertSame(['entries_within_their_period'], array_values(array_unique(array_map(fn ($b) => $b->invariant, $breaches))));
        $this->assertStringContainsString('not a key of the calendar', $breaches[0]->message);
    }

    public function test_a_check_that_cannot_load_does_not_hide_the_others(): void
    {
        config(['accounting.invariants' => ['App\\NoSuchCheck', \Jd1378\Accounting\Invariants\Checks\EntriesAreWellFormed::class]]);

        $breaches = $this->accounting->verify()->breaches;

        $this->assertSame('App\\NoSuchCheck', $breaches[0]->invariant);
        $this->assertStringStartsWith('check failed', $breaches[0]->message);
        $this->assertCount(1, $breaches);
        $this->artisan('accounting:verify')->assertExitCode(3);
    }

    public function test_the_worst_finding_decides_the_exit_code(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '2150', 'name' => 'Wallets', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true]]);
        $deposit = $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));
        $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdrawal')
            ->decrease('2150', 100, $this->customer)->decrease('1100', 100));
        $this->accounting->reverse($this->ledger, $deposit, 'charged back');
        $this->assertSame(Severity::Attention, $this->accounting->verify()->worst());

        config(['accounting.invariants' => ['App\\NoSuchCheck']]);
        $this->assertSame(Severity::Unchecked, $this->accounting->verify()->worst());
        $this->artisan('accounting:verify')->assertExitCode(3);

        config(['accounting.invariants' => ['App\\NoSuchCheck', Integrity::class]]);
        $this->assertSame(Severity::Integrity, $this->accounting->verify()->worst());
        $this->artisan('accounting:verify')
            ->expectsOutputToContain('integrity')
            ->assertExitCode(1);
    }

    public function test_verifying_an_unknown_ledger_fails(): void
    {
        $this->artisan('accounting:verify', ['--ledger' => ['01HZZZZZZZZZZZZZZZZZZZZZZZ']])->assertExitCode(3);
        $this->artisan('accounting:verify', ['--ledger' => [$this->ledger->getKey()]])->assertExitCode(0);
    }

    public function test_a_non_ascii_entry_series_is_gapless(): void
    {
        config(['accounting.numbering.enabled' => true]);
        config(['accounting.numbering.series' => 'فاکتور']);
        $this->assertSame('فاکتور-2026-000001', $this->accounting->post($this->ledger, $this->sale('S1'))->number);

        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    public function test_a_mirrored_reversal_of_another_ledgers_entry_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('The reversal foreign key carries the ledger; SQLite lets the test switch it off.');
        }
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $theirs = $this->accounting->post($other, $this->sale('S1', 100));
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-03');
        $id = (string) \Illuminate\Support\Str::ulid();
        // A row that mirrors theirs, by account id, in this ledger: the mirror check alone would pass it.
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            DB::table('accounting_entries')->insert(['id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $period->getKey(),
                'entry_date' => '2026-03-10', 'description' => 'forged', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
                'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1, 'reverses_entry_id' => $theirs->getKey(),
                'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => now()]);
            DB::table('accounting_transfers')->insert([
                'entry_id' => $id, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'seq' => 1,
                'debit_account_id' => $other->account('4000')->getKey(), 'credit_account_id' => $other->account('1100')->getKey(),
                'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 100, 'base_amount' => 100, 'kind' => 'normal',
            ]);
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify([$this->ledger])->breaches);
        $this->assertContains("reversals_mirror_originals: entry {$id} reverses an entry outside this ledger", $messages);
    }

    public function test_entry_numbers_are_checked_as_the_range_1_to_n(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        config(['accounting.numbering.enabled' => true]);
        foreach (['S1', 'S2', 'S3'] as $ref) {
            $this->accounting->post($this->ledger, $this->sale($ref));
        }
        // A gap (000003 renumbered 000005) with the count unchanged.
        DB::table('accounting_entries')->where('number', 'JE-2026-000003')->update(['number' => 'JE-2026-000005']);
        $this->assertContains('numbers_are_gapless', array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches));

        DB::table('accounting_entries')->where('number', 'JE-2026-000005')->update(['number' => 'JE-2026-000003']);
        $this->assertSame([], $this->accounting->verify()->breaches);

        // A deleted counter hides nothing.
        DB::table('accounting_sequences')->delete();
        $messages = array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches);
        $this->assertContains('3 entries are numbered in a scope with no counter', $messages);
    }

    public function test_a_non_digit_number_suffix_cannot_hide_a_gap(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        config(['accounting.numbering.enabled' => true]);
        foreach (range(1, 12) as $i) {
            $this->accounting->post($this->ledger, $this->sale("S{$i}", 100));
        }
        // Same length, sorts between 000004 and 000010: count, lowest and highest stay right.
        DB::table('accounting_entries')->where('number', 'JE-2026-000005')->update(['number' => 'JE-2026-00000:']);

        $messages = array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches);
        $this->assertContains('JE-2026-* has 1 entries numbered in a non-canonical form', $messages);
    }

    public function test_an_entry_without_a_number_in_a_numbered_year_is_a_breach(): void
    {
        // An unnumbered year, then a counter for it (a raw write).
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->post($this->ledger, $this->sale('S1'));
        config(['accounting.numbering.enabled' => true]);
        DB::table('accounting_sequences')->insert(['ledger_id' => $this->ledger->getKey(), 'series' => '-JE', 'scope' => '2026', 'next_value' => 1]);

        $messages = array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches);
        $this->assertSame(['1 entries of fiscal year 2026 have no JE number'], $messages);
    }

    public function test_row_rules_sqlite_has_no_check_for_are_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        DB::table('accounting_entries')->where('id', $entry->getKey())->update(['is_reversal' => true]);
        DB::table('accounting_accounts')->where('ledger_id', $this->ledger->getKey())->where('code', '4000')->update(['revaluable' => true]);
        DB::table('accounting_accounts')->where('ledger_id', $this->ledger->getKey())->where('code', '2300')->update(['parties' => 'Required']);

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertEqualsCanonicalizing([
            "reversals_mirror_originals: entry {$entry->getKey()} has reversal flags that disagree with reverses_entry_id",
            'transfers_match_their_accounts: account 2300 has an invalid type, parties rule or revaluable flag',
            'transfers_match_their_accounts: account 4000 has an invalid type, parties rule or revaluable flag',
        ], $messages);
    }

    public function test_rows_stay_in_their_ledger_on_every_driver(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [['code' => '1000', 'name' => 'Assets', 'type' => 'asset', 'postable' => false]]);
        $theirPeriod = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($other, '2026-03');

        foreach ([
            'entry in another ledger\'s period' => fn () => DB::table('accounting_entries')->insert(['id' => (string) \Illuminate\Support\Str::ulid(),
                'ledger_id' => $this->ledger->getKey(), 'period_id' => $theirPeriod->getKey(), 'entry_date' => '2026-03-10', 'description' => 'x',
                'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1,
                'created_at' => now()]),
            'parent in another ledger' => fn () => DB::table('accounting_accounts')->insert(['id' => (string) \Illuminate\Support\Str::ulid(),
                'ledger_id' => $this->ledger->getKey(), 'code' => '1999', 'name' => 'x', 'type' => 'asset', 'parent_id' => $other->account('1000')->getKey()]),
            'reversal of a reversal' => function () {
                $original = $this->accounting->post($this->ledger, $this->sale('S1'));
                $reversal = $this->accounting->reverse($this->ledger, $original, 'typo');
                DB::table('accounting_entries')->insert(['id' => (string) \Illuminate\Support\Str::ulid(),
                    'ledger_id' => $this->ledger->getKey(), 'period_id' => $reversal->period_id, 'entry_date' => '2026-03-10', 'description' => 'x',
                    'source_type' => 'raw', 'source_id' => '2', 'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1,
                    'reverses_entry_id' => $reversal->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => now()]);
            },
            'balance lock in an undefined currency' => fn () => DB::table('accounting_balance_locks')->insert([
                'account_id' => $this->ledger->account('1100')->getKey(), 'currency' => 'QQQ', 'party_key' => '', 'version' => 0]),
        ] as $what => $write) {
            try {
                DB::transaction($write);
                $this->fail("stored: {$what}");
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_stored_fiscal_year_the_calendar_disagrees_with_is_a_breach(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));      // 2026-03, fiscal year 2026
        // A raw row with the right bounds and a wrong year (the ledger's calendar starts in January).
        DB::table('accounting_periods')->insert(['id' => strtolower((string) \Illuminate\Support\Str::ulid()), 'ledger_id' => $this->ledger->getKey(),
            'key' => '2026-05', 'fiscal_year' => '2025', 'starts_on' => '2026-05-01', 'ends_before' => '2026-06-01', 'status' => 'open']);

        $messages = array_map(fn ($b) => $b->message, iterator_to_array((new \Jd1378\Accounting\Invariants\Checks\EntriesWithinTheirPeriod)->check($this->ledger), false));

        $this->assertSame(['period 2026-05 is stored in fiscal year 2025; the calendar says 2026'], $messages);
    }

    public function test_numbers_in_a_non_canonical_form_cannot_hide_a_gap(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        config(['accounting.numbering.enabled' => true]);
        foreach (['S1', 'S2', 'S3'] as $ref) {
            $this->accounting->post($this->ledger, $this->sale($ref));
        }
        // 1, 3, 3 written as 000001, 000003, 0000003: count, lowest and highest still match.
        DB::table('accounting_entries')->where('number', 'JE-2026-000003')->update(['number' => 'JE-2026-0000003']);
        DB::table('accounting_entries')->where('number', 'JE-2026-000002')->update(['number' => 'JE-2026-000003']);

        $messages = array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches);
        $this->assertContains('JE-2026-* has 1 entries numbered in a non-canonical form', $messages);
    }

    public function test_a_capped_breach_list_says_it_was_capped(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these rows itself.');
        }
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        DB::table('accounting_transfers')->insert(array_map(fn (int $seq) => [
            'entry_id' => $entry->getKey(), 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'seq' => $seq,
            'debit_account_id' => $this->ledger->account('5000')->getKey(), 'credit_account_id' => $this->ledger->account('1100')->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 1, 'base_amount' => 1, 'kind' => 'bogus',
        ], range(2, 1002)));

        $malformed = array_filter($this->accounting->verify()->breaches, fn ($b) => str_contains($b->message, 'malformed'));
        $this->assertCount(1_001, $malformed);
        $this->assertContains('more than 1000 malformed transfers; only the first 1000 are listed', array_map(fn ($b) => $b->message, $malformed));
    }

    public function test_verify_fails_when_there_was_nothing_to_check(): void
    {
        $this->accounting->purgeLedger($this->ledger);

        // A connection pointed at an empty database must not pass silently.
        $this->artisan('accounting:verify')
            ->expectsOutputToContain('nothing was checked')
            ->assertExitCode(3);
    }

    public function test_the_built_in_checks_run_whatever_the_config_lists(): void
    {
        // A published config with an empty (or old) list must not switch them off.
        config(['accounting.invariants' => []]);
        $this->accounting->seedChart($this->ledger, [['code' => '2150', 'name' => 'Wallets', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true]]);
        $deposit = $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));
        $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdrawal')
            ->decrease('2150', 100, $this->customer)->decrease('1100', 100));
        $this->accounting->reverse($this->ledger, $deposit, 'charged back');

        $this->assertSame(['never_negative_balances'], array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches));
        // Allowed (a chargeback after the user spent it), but someone must settle it.
        $this->artisan('accounting:verify')->assertExitCode(4);
    }

    public function test_a_hard_closed_period_set_back_to_open_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses to reopen a hard-closed period.');
        }
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        DB::table('accounting_periods')->where('key', '2026-01')->update(['status' => 'open']);
        $this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-01-15'));

        $messages = array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches);
        $this->assertContains('period 2026-01 is open but carries a hard-close record or certificate; a hard close is final', $messages);
        $this->assertContains('closed period 2026-01 changed since its close', $messages);
        $this->artisan('accounting:verify')->assertExitCode(1);
    }

    public function test_an_entry_before_the_books_start_and_a_reversed_year_end_close_are_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses the raw start change; its breaches are planted in PostgresGuardsTest.');
        }
        config(['accounting.numbering.enabled' => false]);
        $this->startBooksOn('2025-01-01');
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2025-06-10'));
        $close = $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        // Raw writes the package refuses: a mirror of the close, and a start moved past an entry.
        $reversal = strtolower((string) \Illuminate\Support\Str::ulid());
        DB::table('accounting_entries')->insert(['id' => $reversal, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $close->period_id,
            'entry_date' => $close->entry_date->toDateString(), 'description' => 'raw', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
            'fingerprint' => str_repeat('0', 64), 'transfer_count' => $close->transfer_count, 'is_adjustment' => true,
            'reverses_entry_id' => $close->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => '2026-03-15 10:00:00']);
        foreach ($close->transfers as $i => $t) {
            DB::table('accounting_transfers')->insert(['entry_id' => $reversal, 'ledger_id' => $t->ledger_id, 'entry_date' => $t->entry_date->toDateString(),
                'seq' => $i + 1, 'debit_account_id' => $t->credit_account_id, 'credit_account_id' => $t->debit_account_id,
                'currency' => $t->currency, 'base_currency' => $t->base_currency, 'amount' => $t->amount, 'base_amount' => $t->base_amount, 'kind' => $t->kind->value]);
        }
        DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['starts_on' => '2025-07-01']);

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertSame([
            "entries_within_their_period: entry {$sale->getKey()} is dated before the books start (2025-07-01)",
            "reversals_mirror_originals: entry {$reversal} reverses a year-end close or a hold entry, which are never reversed",
        ], $messages);
    }

    public function test_a_balance_close_to_the_64_bit_limit_is_reported_before_it_is_unreadable(): void
    {
        $deposit = fn (string $ref) => $this->accounting->post($this->ledger, EntryDraft::forRef('test', $ref, 'p', '2026-03-10', 'Deposit')
            ->increase('1100', 3_000_000_000_000_000_000, currency: 'USDT', baseAmount: 100)
            ->increase('3000', 3_000_000_000_000_000_000, currency: 'USDT', baseAmount: 100));
        $deposit('1');
        $this->assertTrue($this->accounting->verify()->ok());

        $deposit('2');
        $report = $this->accounting->verify();
        $this->assertSame(Severity::Attention, $report->worst());
        $this->assertSame(['balances_fit', 'balances_fit'], array_map(fn ($b) => $b->invariant, $report->breaches));
        $this->assertSame('6000000000000000000', $report->breaches[0]->context['amount']);
        $this->assertSame(6_000_000_000_000_000_000, $this->accounting->balance($this->ledger->account('1100'), currency: 'USDT')->amount);
    }
}

/** A domain check whose breaches take the default severity. */
final class Integrity implements Invariant
{
    public function name(): string
    {
        return 'always_breached';
    }

    public function check(Ledger $ledger): iterable
    {
        yield new Breach($this->name(), $ledger->getKey(), 'planted');
    }
}
