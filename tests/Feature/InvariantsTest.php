<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;

class InvariantsTest extends TestCase
{
    public function test_a_healthy_ledger_passes_every_check(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-01-11')), 'dup');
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

        $this->assertContains('entries_balance', $names);
        $this->assertContains('closed_periods_unchanged', $names);
        $this->artisan('accounting:verify')->assertExitCode(1);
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
        $this->assertCount(2, preg_grep('/^entries_balance: transfer \d+ is malformed/', $messages));
        $this->assertCount(1, preg_grep('/^entries_balance: entry \w+ has 0 of its 0 transfers/', $messages));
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
        config(['accounting.invariants' => ['App\\NoSuchCheck', \Jd1378\Accounting\Invariants\Checks\EntriesBalance::class]]);

        $breaches = $this->accounting->verify()->breaches;

        $this->assertSame('App\\NoSuchCheck', $breaches[0]->invariant);
        $this->assertStringStartsWith('check failed', $breaches[0]->message);
        $this->assertCount(1, $breaches);
    }

    public function test_verifying_an_unknown_ledger_fails(): void
    {
        $this->artisan('accounting:verify', ['--ledger' => ['01HZZZZZZZZZZZZZZZZZZZZZZZ']])->assertExitCode(1);
        $this->artisan('accounting:verify', ['--ledger' => [$this->ledger->getKey()]])->assertExitCode(0);
    }

    public function test_a_non_ascii_entry_series_is_gapless(): void
    {
        config(['accounting.numbering.series' => 'فاکتور']);
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    public function test_a_mirrored_reversal_of_another_ledgers_entry_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses a cross-ledger reversal itself.');
        }
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $theirs = $this->accounting->post($other, $this->sale('S1', 100));
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-03');
        $id = (string) \Illuminate\Support\Str::ulid();
        DB::table('accounting_entries')->insert(['id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $period->getKey(),
            'entry_date' => '2026-03-10', 'description' => 'forged', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
            'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1, 'reverses_entry_id' => $theirs->getKey(),
            'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => now()]);
        // A row that mirrors theirs, by account id, in this ledger: the mirror check alone would pass it.
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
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
        DB::table('accounting_sequences')->insert(['ledger_id' => $this->ledger->getKey(), 'series' => 'JE', 'scope' => '2026', 'next_value' => 1]);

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
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01');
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
                $reversal = $this->accounting->reverse($original, 'typo');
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

        // The same rows read with an April fiscal year start (a changed config).
        $check = new \Jd1378\Accounting\Invariants\Checks\EntriesWithinTheirPeriod(new \Jd1378\Accounting\Periods\MonthlyCalendar(4));
        $messages = array_map(fn ($b) => $b->message, iterator_to_array($check->check($this->ledger), false));

        $this->assertSame(['period 2026-03 is stored in fiscal year 2026; the calendar says 2025'], $messages);
    }

    public function test_numbers_in_a_non_canonical_form_cannot_hide_a_gap(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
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
            ->assertExitCode(1);
    }

    public function test_verify_fails_when_no_invariant_is_configured(): void
    {
        config(['accounting.invariants' => []]);

        $this->artisan('accounting:verify')
            ->expectsOutputToContain('nothing was checked')
            ->assertExitCode(1);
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
}
