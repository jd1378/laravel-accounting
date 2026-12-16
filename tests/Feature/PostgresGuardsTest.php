<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;

/**
 * The database-level guards: row CHECKs and composite foreign keys (portable),
 * and the PostgreSQL triggers. Every write here bypasses the package.
 */
class PostgresGuardsTest extends TestCase
{
    protected function setUp(): void
    {
        if (! self::usingPgsql()) {
            $this->markTestSkipped('Set ACCOUNTING_TEST_DB=pgsql to test the database guards.');
        }
        parent::setUp();
    }

    public function test_entries_and_transfers_are_append_only(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', $entry->getKey())->update(['description' => 'x']), 'entry update', 'append-only');
        $this->assertRefused(fn () => DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->update(['amount' => 1]), 'transfer update', 'append-only');
        $this->assertRefused(fn () => DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete(), 'transfer delete', 'append-only');
    }

    public function test_every_row_is_balanced_by_construction(): void
    {
        foreach ([
            'negative amount' => [['amount' => -100, 'base_amount' => -100], 'amounts_check'],
            'base differs in the base currency' => [['amount' => 100, 'base_amount' => 101], 'base_check'],
            'both zero' => [['amount' => 0, 'base_amount' => 0], 'amounts_check'],
        ] as $what => [$amounts, $expect]) {
            $this->assertRefused(fn () => DB::transaction(function () use ($amounts) {
                $id = $this->rawEntry('2026-03-10', 1);
                $this->rawTransfer($id, 1, '1100', '4000', $amounts);
            }), $what, $expect);
        }
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '1100');
        }), 'same account on both sides', 'sides_check');
        $this->assertSame(0, $this->entryCount());
    }

    public function test_an_entry_missing_a_transfer_fails_at_commit(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawTransfer($id, 1, '1100', '4000');
        }), 'missing transfer', 'has 1 of its 2 transfers');
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_complete_raw_entry_is_accepted(): void
    {
        DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '4000');
        });

        $this->assertSame(1, $this->entryCount());
    }

    public function test_transfers_cannot_be_added_to_a_committed_entry(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => $this->rawTransfer($entry->getKey(), 2, '1100', '4000'), 'late transfer', 'already has its 1 transfers');
    }

    public function test_rows_stay_in_their_ledger_and_on_their_entry_date(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);

        $this->assertRefused(fn () => DB::transaction(function () use ($other) {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '4000', ['debit_account_id' => $other->account('1100')->getKey()]);
        }), 'cross-ledger account', 'accounting_transfers_debit_fk');
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-03-11']);
        }), 'transfer dated off its entry', 'accounting_transfers_entry_fk');
    }

    public function test_account_rules_are_enforced_on_raw_transfers(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
        ]);
        foreach ([
            'party on a no-party account' => ['1100', '4000', ['debit_party_type' => 'x', 'debit_party_id' => '1'], 'takes no party'],
            'control account without party' => ['1200', '4000', [], 'needs a party'],
            'group account' => ['1000', '4000', [], 'is a group account'],
            'wrong fixed currency' => ['1150', '4000', [], 'only takes USDT'],
        ] as $what => [$debit, $credit, $extra, $expect]) {
            $this->assertRefused(fn () => DB::transaction(function () use ($debit, $credit, $extra) {
                $id = $this->rawEntry('2026-03-10', 1);
                $this->rawTransfer($id, 1, $debit, $credit, $extra);
            }), $what, $expect);
        }
    }

    public function test_an_exact_type_overload_does_not_replace_a_guard_helper(): void
    {
        // Functions of different argument types compete whatever their place
        // in search_path, and an exact match wins over one needing a cast.
        DB::statement("CREATE FUNCTION accounting_transfer_side_ok(bpchar, bpchar, varchar, varchar, varchar) RETURNS void LANGUAGE sql AS 'select'");
        try {
            $this->assertRefused(fn () => DB::transaction(function () {
                $id = $this->rawEntry('2026-03-10', 1);
                $this->rawTransfer($id, 1, '1000', '4000');
            }), 'group account through an overload', 'is a group account');
        } finally {
            DB::statement('DROP FUNCTION accounting_transfer_side_ok(bpchar, bpchar, varchar, varchar, varchar)');
        }
    }

    public function test_the_side_guard_finds_its_account_by_index(): void
    {
        // A text key compares as id::text, which no index serves: every
        // transfer would scan the accounts of every ledger.
        $types = DB::selectOne("select array_to_string(array(select format_type(t, null) from unnest(proargtypes[0:1]) t), ',') as t
            from pg_proc where proname = 'accounting_transfer_side_ok'")->t;
        [$acct, $ledger] = explode(',', $types);
        $plan = DB::transaction(function () use ($acct, $ledger) {
            DB::statement('set local enable_seqscan = off');

            return implode("\n", array_map(fn ($r) => $r->{'QUERY PLAN'}, DB::select(
                "explain select is_postable from accounting_accounts where id = 'x'::{$acct} and ledger_id = 'y'::{$ledger} for share")));
        });
        $this->assertStringContainsString('Index', $plan);
    }

    public function test_a_reversal_of_a_reversal_is_impossible(): void
    {
        $reversal = $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S1')), 'typo');

        $this->assertRefused(fn () => DB::transaction(function () use ($reversal) {
            $id = $this->rawEntry('2026-03-10', 1, null, [
                'reverses_entry_id' => $reversal->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false,
            ]);
            $this->rawTransfer($id, 1, '1100', '4000');
        }), 'reversal of a reversal', 'accounting_entries_reverses_fk');
    }

    public function test_nothing_is_written_behind_a_close(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $jan = app(PeriodManager::class)->ensure($this->ledger, '2026-01')->getKey();
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();

        $this->assertRefused(fn () => DB::transaction(function () use ($jan) {
            $id = $this->rawEntry('2026-01-15', 1, $jan);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-01-15']);
        }), 'behind a hard close', 'inside a closed period');
        $this->assertRefused(fn () => DB::transaction(function () use ($feb) {
            $id = $this->rawEntry('2026-02-10', 1, $feb);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-02-10']);
        }), 'ordinary entry in a soft-closed period', 'inside a closed period');
    }

    public function test_a_closed_period_never_reopens(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->update(['status' => 'open']), 'reopen a closed period', 'closed and final');
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->delete(), 'delete a closed period', 'cannot be deleted');
    }

    public function test_an_open_period_with_a_close_record_cannot_be_deleted(): void
    {
        $this->startBooksOn('2026-02-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $period = $this->accounting->reopenPeriod($this->ledger, '2026-02');

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->delete(), 'delete a reopened period', 'never soft-closed');
        $fresh = app(PeriodManager::class)->ensure($this->ledger, '2026-04');
        $this->assertSame(1, DB::table('accounting_periods')->where('id', $fresh->getKey())->delete());
    }

    public function test_a_closed_period_certificate_cannot_be_forged(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 500, '2026-01-10'));
        $closed = $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $cash = $this->ledger->account('1100')->getKey();

        // An extra certificate row would roll forward into every balance.
        $this->assertRefused(fn () => DB::table('accounting_period_balances')->insert([
            'period_id' => $closed->getKey(), 'account_id' => $cash, 'currency' => 'USD', 'party_key' => 'x:1',
            'net_amount' => 1_000_000, 'base_debit' => 1_000_000, 'base_credit' => 0,
        ]), 'certificate row added to a closed period', 'certificate of a closed period is final');

        // Closing by hand without a matching certificate would drop the period's rows from balances.
        $this->accounting->post($this->ledger, $this->sale('S2', 300, '2026-02-10'));
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $feb)
            ->update(['status' => 'closed', 'checksum' => str_repeat('0', 64), 'entry_count' => 1, 'closed_at' => now()]),
            'closed without a certificate', 'does not match its entries');
        $this->assertRefused(fn () => DB::table('accounting_periods')->insert([
            'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(), 'key' => '2026-09', 'fiscal_year' => '2026',
            'starts_on' => '2026-09-01', 'ends_before' => '2026-10-01', 'status' => 'closed',
        ]), 'period created closed', 'created open');

        $this->assertSame(800, $this->bal('1100'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        $this->assertSame(800, $this->bal('1100'));
    }

    public function test_a_stale_snapshot_cannot_overdraw_a_wallet(): void
    {
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));
        $withdraw = fn (string $ref) => EntryDraft::forRef('wd', $ref, 'withdraw', '2026-03-11', 'Withdraw')
            ->decrease('2150', 100, $this->customer)->decrease('1100', 100);
        $this->accounting->post($this->ledger, $withdraw('warm'));     // creates the lock row
        $this->accounting->reverse($this->ledger, \Jd1378\Accounting\Models\Entry::query()->where('source_id', 'warm')->firstOrFail(), 'warm-up');

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');          // the snapshot starts here

        // Another session takes the wallet's balance lock (as a withdrawal
        // does) and commits.
        $cfg = config('database.connections.pgsql');
        $other = new \PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}", $cfg['username'], $cfg['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $account = $this->ledger->account('2150')->getKey();
        $key = $this->customer->getMorphClass().':'.$this->customer->getKey();
        $other->exec("update accounting_balance_locks set version = version + 1
            where account_id = '{$account}' and currency = 'USD' and party_key = '{$key}'");

        try {
            $this->accounting->post($this->ledger, $withdraw('late'));
            $this->fail('posted from a stale snapshot');
        } catch (\Illuminate\Database\DeadlockException $e) {
            // SQLSTATE 40001: the caller retries the transaction, as for a deadlock.
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_identities_are_frozen(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('4000')->getKey())->update(['type' => 'expense']), 'account type change', 'never change');
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('1100')->getKey())->update(['parties' => 'required']), 'rules of a used account', 'posting rules are fixed');
        $this->assertRefused(fn () => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['timezone' => 'Asia/Tehran']), 'ledger timezone', 'keeps its base currency');
        $this->assertRefused(fn () => DB::table('accounting_currencies')->where('code', 'USDT')->update(['decimals' => 8]), 'currency decimals', 'never change');

        $this->accounting->seedChart($this->ledger, [
            ['code' => '1900', 'name' => 'Sub group', 'type' => 'asset', 'parent' => '1000', 'postable' => false],
        ]);
        $assets = $this->ledger->account('1000')->getKey();
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $assets)
            ->update(['parent_id' => $this->ledger->account('1900')->getKey()]), 'cycle', 'may not form a cycle');
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('2300')->getKey())->update(['parent_id' => $assets]), 'parent of another type', 'same ledger and type');
    }

    public function test_purge_erases_a_whole_ledger_and_nothing_else(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S2')), 'dup');

        // The purge flag of one ledger does not unlock another, and cannot rewrite history.
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $entry = $this->accounting->post($this->ledger, $this->sale('S3'));
        $this->assertRefused(fn () => DB::transaction(function () use ($other, $entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$other->getKey()]);
            DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete();
        }), 'purge flag of another ledger', 'append-only');
        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);
            DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete();
            $this->rawTransfer($entry->getKey(), 1, '1100', '4000', ['amount' => 9, 'base_amount' => 9]);
        }), 'insert while purging', 'is being purged');

        $this->accounting->purgeLedger($this->ledger);
        $this->assertSame(0, DB::table('accounting_entries')->where('ledger_id', $this->ledger->getKey())->count());
        $this->assertSame(1, DB::table('accounting_ledgers')->count());
    }

    public function test_an_open_posting_holds_the_ledger_lock_until_it_commits(): void
    {
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));

        $this->assertSame('55P03', $this->otherSession(
            fn (\PDO $pdo) => $pdo->exec("select 1 from accounting_ledgers where id = '{$this->ledger->getKey()}' for update"),
        ));

        DB::commit();
    }

    public function test_a_running_close_blocks_a_raw_backdated_insert(): void
    {
        $period = app(PeriodManager::class)->ensure($this->ledger, '2026-02');
        DB::beginTransaction();
        // FOR NO KEY UPDATE, not FOR UPDATE: the insert's foreign-key checks
        // (FOR KEY SHARE) pass it, so only the trigger's FOR SHARE can block.
        DB::select('select 1 from accounting_ledgers where id = ? for no key update', [$this->ledger->getKey()]);

        try {
            $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
                "insert into accounting_entries (id, ledger_id, period_id, entry_date, description, source_type, source_id, purpose, fingerprint, transfer_count, created_at)
                 values ('".Str::ulid()."', '{$this->ledger->getKey()}', '{$period->getKey()}', '2026-02-10', 'raw', 'raw', 'r1', 'raw', '".str_repeat('0', 64)."', 1, now())",
            )));
        } finally {
            DB::rollBack();
        }
    }

    public function test_withdrawals_from_one_wallet_wait_for_each_other_but_not_for_other_wallets(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
        ]);
        $other = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => 'Other']);
        foreach ([$this->customer, $other] as $i => $user) {
            $this->accounting->post($this->ledger, EntryDraft::forRef('dep', (string) $i, 'deposit', '2026-03-10', 'Deposit')
                ->increase('1100', 1_000)->increase('2150', 1_000, $user));
            // Its lock row exists and is committed: waiting on another session's new row would prove nothing.
            $this->accounting->post($this->ledger, EntryDraft::forRef('wd', "first-{$i}", 'withdraw', '2026-03-10', 'Withdraw')
                ->decrease('2150', 1, $user)->decrease('1100', 1));
        }

        DB::beginTransaction();
        $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdraw')
            ->decrease('2150', 600, $this->customer)->decrease('1100', 600));

        $withdraw = fn (Customer $user, string $ref) => fn () => $this->accounting->post($this->ledger, EntryDraft::forRef('wd', $ref, 'withdraw', '2026-03-11', 'Withdraw')
            ->decrease('2150', 600, $user)->decrease('1100', 600));
        $this->assertStringContainsString('55P03', (string) $this->onSecondConnection($withdraw($this->customer, '2')), 'same wallet must wait');
        $this->assertNull($this->onSecondConnection($withdraw($other, '3')), 'another wallet must not wait');

        DB::commit();
    }

    /** @param  string  $expect  a fragment of the refusal, so another error cannot pass for the guard */
    public function test_an_open_posting_blocks_the_real_close(): void
    {
        $this->startBooksOn('2026-02-01');
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));

        $error = $this->onSecondConnection(fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-02'));

        DB::rollBack();
        $this->assertStringContainsString('55P03', (string) $error, 'the close must wait for the open posting');
        $this->assertNull($this->onSecondConnection(fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-02')),
            'once the posting is gone the close goes through');
    }

    public function test_an_idempotent_close_does_not_wait_for_postings(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));

        $hard = $this->onSecondConnection(fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-01'));
        $soft = $this->onSecondConnection(fn () => $this->accounting->softClosePeriod($this->ledger, '2026-02'));
        $closing = $this->onSecondConnection(fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-02'));

        DB::rollBack();
        $this->assertSame([null, null], [$hard, $soft], 'nothing to change: no exclusive ledger lock');
        $this->assertStringContainsString('55P03', (string) $closing, 'a real close still waits for the posting');
    }

    public function test_a_running_close_blocks_a_real_posting(): void
    {
        $this->startBooksOn('2026-02-01');
        DB::beginTransaction();
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        $error = $this->onSecondConnection(fn () => $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10')));

        DB::rollBack();
        $this->assertStringContainsString('55P03', (string) $error, 'the posting must wait for the running close');
        $this->assertNull($this->onSecondConnection(fn () => $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'))));
    }

    public function test_two_workers_posting_the_same_key_converge_on_one_entry(): void
    {
        $draft = $this->sale('S1', 100, '2026-03-10');
        $period = app(PeriodManager::class)->ensure($this->ledger, '2026-03')->getKey();
        $winner = (string) Str::ulid();

        // Another worker inserts the same key and commits while this one is
        // already waiting on the unique index: the race branch must answer
        // with the winner instead of surfacing the unique violation.
        $worker = $this->holdInAnotherProcess([
            $this->rawEntrySql($winner, $period, 'test_sale', 'S1', 'issue', $draft->fingerprint('USD')),
            $this->rawTransferSql($winner, '1100', '4000', 100),
        ]);
        $entry = $this->accounting->post($this->ledger, $draft);
        $this->assertSame(0, $this->finish($worker));

        $this->assertSame($winner, $entry->getKey());
        $this->assertFalse($entry->wasRecentlyCreated);
        $this->assertSame(1, $this->entryCount());
    }

    public function test_a_reversal_racing_another_reversal_is_refused_cleanly(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));
        $theirs = (string) Str::ulid();

        $worker = $this->holdInAnotherProcess([
            $this->rawEntrySql($theirs, $original->period_id, 'raw', 'r1', 'raw', str_repeat('0', 64),
                ['reverses_entry_id' => $original->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false]),
            $this->rawTransferSql($theirs, '4000', '1100', 100),
        ]);
        try {
            $this->accounting->reverse($this->ledger, $original, 'typo');
            $this->fail('a second reversal went through');
        } catch (\Jd1378\Accounting\Exceptions\CannotReverse $e) {
            $this->assertStringContainsString("already reversed by {$theirs}", $e->getMessage());
        } finally {
            $this->assertSame(0, $this->finish($worker));
        }
    }

    public function test_first_postings_of_a_year_with_different_settings_wait_for_each_other(): void
    {
        config(['accounting.numbering.enabled' => true]);
        $this->startBooksOn('2025-06-01');
        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2025-06-01'), new \DateTimeImmutable('2025-07-31'));
        DB::beginTransaction();
        $this->assertSame('JE-2025-000001', $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-06-10'))->number);

        // A process still on other settings must not start 2025 in a second series, or unnumbered.
        foreach ([['accounting.numbering.series' => 'GL'], ['accounting.numbering.enabled' => false]] as $settings) {
            $previous = array_map(fn ($key) => config($key), array_combine(array_keys($settings), array_keys($settings)));
            config($settings);
            $error = $this->onSecondConnection(fn () => $this->accounting->post($this->ledger, $this->sale('S2', 100, '2025-07-10')));
            config($previous);
            $this->assertStringContainsString('55P03', (string) $error, 'the second first posting must wait');
        }

        DB::commit();
        config(['accounting.numbering.series' => 'GL']);
        $this->assertSame('JE-2025-000002', $this->accounting->post($this->ledger, $this->sale('S2', 100, '2025-07-10'))->number);
    }

    public function test_postings_of_one_year_wait_for_each_other_only_when_numbered(): void
    {
        $this->startBooksOn('2025-01-01');
        foreach (['2025' => false, '2026' => true] as $year => $numbered) {
            config(['accounting.numbering.enabled' => $numbered]);
            $this->accounting->post($this->ledger, $this->sale("{$year}-1", 100, "{$year}-02-10"));

            DB::beginTransaction();
            try {
                $this->accounting->post($this->ledger, $this->sale("{$year}-2", 100, "{$year}-02-11"));
                $error = $this->onSecondConnection(fn () => $this->accounting->post($this->ledger, $this->sale("{$year}-3", 100, "{$year}-02-12")));
            } finally {
                DB::rollBack();
            }
            $numbered
                ? $this->assertStringContainsString('55P03', (string) $error, 'numbered postings wait on the counter')
                : $this->assertNull($error, 'unnumbered postings do not wait');
        }
    }

    public function test_a_first_posting_that_commits_midway_still_numbers_the_next_one(): void
    {
        config(['accounting.numbering.enabled' => true]);
        $this->accounting->preparePeriods($this->ledger, '2026-01-01', '2026-03-31');
        $raced = false;
        DB::listen(function ($query) use (&$raced) {
            // Right after this posting first looks at the year, another one starts it.
            if (! $raced && $query->connectionName === 'pgsql' && str_contains($query->sql, 'accounting_sequences')) {
                $raced = true;
                $this->assertNull($this->onSecondConnection(fn () => $this->accounting->post($this->ledger, $this->sale('first'))));
            }
        });

        $second = $this->accounting->post($this->ledger, $this->sale('second'));

        $this->assertTrue($raced);
        $this->assertSame('JE-2026-000002', $second->number);
        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    /** Run $then on a second session right after this one's first query that contains $sql. */
    private function afterFirstQuery(string $sql, callable $then): void
    {
        $done = false;
        DB::listen(function ($query) use (&$done, $sql, $then) {
            if (! $done && $query->connectionName === 'pgsql' && str_contains($query->sql, $sql)) {
                $done = true;
                $then();
            }
        });
    }

    public function test_a_reversal_holds_the_ledger_before_it_chooses_its_date(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $error = null;
        $this->afterFirstQuery('max(case when status', function () use (&$error) {
            $error = $this->onSecondConnection(fn () => $this->accounting->softClosePeriod($this->ledger, '2026-01'));
        });

        $reversal = $this->accounting->reverse($this->ledger, $entry, 'test');
        $this->assertStringContainsString('55P03', (string) $error, 'the close waits');
        $this->assertSame('2026-01-10', $reversal->entry_date->toDateString());
    }

    public function test_a_year_end_close_holds_its_retained_earnings_account(): void
    {
        $this->startBooksOn('2025-01-01');
        $this->accounting->post($this->ledger, $this->expense('E1', 100, '2025-05-01'));
        $error = null;
        $this->afterFirstQuery('accounting_transfer_sides', function () use (&$error) {
            $error = $this->onSecondConnection(fn () => Account::query()->where('code', '3900')->firstOrFail()->update(['never_negative' => true]));
        });

        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertStringContainsString('55P03', (string) $error, 'the rule change waits');
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('code', '3900')->update(['never_negative' => true]), 'flag on the year-end account', 'takes the year-end close');
    }

    /** README, "Transactions, isolation and retries". */
    public function test_a_serialization_failure_is_retried_by_the_documented_loop(): void
    {
        $this->accounting->preparePeriods($this->ledger, '2026-01-01', '2026-03-31');
        $attempts = 0;
        $work = function () use (&$attempts) {
            DB::statement('set transaction isolation level repeatable read');
            DB::select('select 1 from accounting_ledgers');
            if (++$attempts === 1) {
                $this->assertNull($this->onSecondConnection(fn () => $this->accounting->softClosePeriod($this->ledger, '2026-01')));
            }

            return $this->accounting->post($this->ledger, $this->sale('S1'));
        };

        $entry = retry(3, fn () => DB::transaction($work), 0, fn (\Throwable $e) => str_contains($e->getMessage(), 'SQLSTATE[40001]'));

        $this->assertSame(2, $attempts);
        $this->assertTrue($entry->wasRecentlyCreated);
        $this->assertSame(1, $this->entryCount());
    }

    public function test_adding_a_child_account_does_not_scan_every_ledgers_accounts(): void
    {
        DB::unprepared("set session_replication_role = replica;
            insert into accounting_accounts (id, ledger_id, code, name, type)
            select lpad(g::text, 26, '0'), '{$this->ledger->getKey()}', 'x' || g, 'x', 'asset' from generate_series(1, 5000) g;
            set session_replication_role = origin; analyze accounting_accounts");
        $parent = $this->ledger->account('1000')->getKey();
        $scans = DB::transaction(function () use ($parent) {
            $count = fn () => DB::selectOne("select seq_scan as n from pg_stat_xact_user_tables where relname = 'accounting_accounts'")->n;
            $before = $count();
            DB::table('accounting_accounts')->insert(['id' => strtolower((string) Str::ulid()), 'ledger_id' => $this->ledger->getKey(),
                'code' => '1010', 'name' => 'Child', 'type' => 'asset', 'parent_id' => $parent]);

            return $count() - $before;
        });
        $this->assertSame(0, $scans);
    }

    /** The grants of ARCHITECTURE.md, "Production database setup". */
    public function test_the_documented_application_role_can_run_the_books(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        DB::unprepared('drop role if exists accounting_test_app; create role accounting_test_app;
            grant usage on schema public to accounting_test_app;
            grant select, insert, update on all tables in schema public to accounting_test_app;
            grant usage on sequence accounting_transfers_id_seq to accounting_test_app');
        try {
            DB::statement('set role accounting_test_app');
            $sale = $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-01-11'));
            $this->accounting->reverse($this->ledger, $sale, 'test');
            $this->accounting->softClosePeriod($this->ledger, '2026-01');
            $this->assertTrue($this->accounting->hardClosePeriod($this->ledger, '2026-01')->isClosed());
            $this->assertSame(100, $this->bal('1100'));
            $this->assertSame([], $this->accounting->verify()->breaches);
            $this->assertRefused(fn () => $this->accounting->purgeLedger($this->ledger), 'purge', 'permission denied');
        } finally {
            DB::statement('reset role');
            DB::unprepared('drop owned by accounting_test_app; drop role accounting_test_app');
        }
    }

    /** Each constraint on its own: the poster never trips them, so nothing else would miss one. */
    public function test_the_row_constraints_hold_without_the_package(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawTransfer($id, 1, '1100', '4000');
            $this->rawTransfer($id, 1, '1100', '4000');
        }), 'a seq used twice', 'entry_id_seq');
        $this->assertRefused(fn () => DB::transaction(function () {
            foreach ([1, 2] as $_) {
                $this->rawTransfer($this->rawEntry('2026-03-10', 1, null, ['number' => 'JE-2026-000001']), 1, '1100', '4000');
            }
        }), 'a number used twice', 'number');
        $this->assertRefused(fn () => DB::transaction(fn () => $this->rawEntry('2026-03-10', 0)), 'an entry of no transfers', 'transfer_count_check');
        $this->assertRefused(fn () => DB::transaction(function () {
            $this->rawTransfer($this->rawEntry('2026-03-10', 1), 1, '1100', '4000', ['debit_party_type' => 'x']);
        }), 'a party type without an id', 'parties_check');
        $this->assertRefused(fn () => DB::transaction(function () {
            $this->rawTransfer($this->rawEntry('2026-03-10', 1), 1, '1100', '1200', ['credit_party_id' => 'x']);
        }), 'a credit party id without a type', 'parties_check');
        $this->assertRefused(fn () => DB::transaction(function () {
            $this->rawTransfer($this->rawEntry('2026-03-10', 1), 1, '1100', '4000', ['currency' => 'EUR', 'base_amount' => -1]);
        }), 'a negative base amount', 'amounts_check');
        $this->assertRefused(fn () => DB::transaction(function () {
            $this->rawTransfer($this->rawEntry('2026-03-10', 1), 1, '1100', '4000', ['kind' => 'bogus']);
        }), 'an unknown kind', 'kind_check');
        $march = app(PeriodManager::class)->ensure($this->ledger, '2026-03')->getKey();
        $this->assertRefused(fn () => $this->rawEntry('2026-04-01', 1, $march), 'an entry on the day its period ends', 'accounting:');
        $this->startBooksOn('2026-03-05');
        $this->assertRefused(fn () => $this->rawEntry('2026-03-04', 1, $march), 'an entry before the books start', 'accounting:');
        $this->assertRefused(fn () => DB::transaction(function () use ($march) {
            DB::statement('set transaction isolation level repeatable read');
            DB::table('accounting_periods')->where('id', $march)->update(['status' => 'closed', 'entry_count' => 0, 'checksum' => str_repeat('0', 64)]);
        }), 'a raw close under REPEATABLE READ', 'READ COMMITTED');
        $this->assertRefused(fn () => DB::table('accounting_ledgers')->insert(['id' => strtolower((string) Str::ulid()), 'name' => 'x',
            'base_currency' => 'USD', 'timezone' => 'UTC', 'starts_on' => '2026-01-01', 'calendar' => 'x', 'fiscal_year_start_month' => 13]), 'month 13', 'fiscal_year_check');
    }

    /** Run $work with the package on a second database session (lock_timeout 300ms); returns the error message, or null. */
    private function onSecondConnection(callable $work): ?string
    {
        config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
        $previous = config('accounting.connection');
        config(['accounting.connection' => 'pgsql_second']);
        $db = DB::connection('pgsql_second');
        $db->statement("set lock_timeout = '300ms'");
        try {
            $work();

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        } finally {
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            config(['accounting.connection' => $previous]);
            DB::purge('pgsql_second');
        }
    }

    /**
     * Start a separate PHP process that runs $statements in one transaction,
     * signals, and commits once another session waits for its locks: the test
     * then really exercises the wait, however slow the runner. If nobody
     * waits within $maxWait seconds it commits anyway and finish() fails.
     *
     * @param  list<array{0: string, 1: list<mixed>}>  $statements
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function holdInAnotherProcess(array $statements, float $maxWait = 10.0): array
    {
        $cfg = config('database.connections.pgsql');
        $code = <<<'PHP'
$in = json_decode(stream_get_contents(STDIN), true);
$pdo = new PDO($in['dsn'], $in['user'], $in['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
foreach ($in['statements'] as [$sql, $bindings]) { $pdo->prepare($sql)->execute($bindings); }
fwrite(STDOUT, "ready\n"); fflush(STDOUT);
$waiting = $pdo->prepare('select count(*) from pg_stat_activity where pg_backend_pid() = any(pg_blocking_pids(pid))');
for ($deadline = microtime(true) + $in['maxWait']; ; usleep(10_000)) {
    $waiting->execute();
    if ((int) $waiting->fetchColumn() > 0) { break; }
    if (microtime(true) > $deadline) { fwrite(STDERR, "nobody waited for the worker's locks\n"); break; }
}
$pdo->commit();
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode([
            'dsn' => "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}",
            'user' => $cfg['username'], 'pass' => $cfg['password'], 'statements' => $statements, 'maxWait' => $maxWait,
        ]));
        fclose($pipes[0]);
        if (fgets($pipes[1]) !== "ready\n") {
            // Read stderr only on failure: reading it waits for the worker to exit.
            $this->fail('worker failed: '.stream_get_contents($pipes[2]));
        }

        return [$proc, $pipes];
    }

    /** @param  array{0: resource, 1: array<int, resource>}  $worker */
    private function finish(array $worker): int
    {
        [$proc, $pipes] = $worker;
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame('', $err, 'worker stderr');

        return $code;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{0: string, 1: list<mixed>}
     */
    private function rawEntrySql(string $id, string $periodId, string $sourceType, string $sourceId, string $purpose, string $fingerprint, array $extra = []): array
    {
        $row = $extra + [
            'id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $periodId, 'entry_date' => '2026-03-10',
            'description' => 'raw', 'source_type' => $sourceType, 'source_id' => $sourceId, 'purpose' => $purpose,
            'fingerprint' => $fingerprint, 'transfer_count' => 1, 'created_at' => '2026-03-15 10:00:00',
        ];
        $row = array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $row);

        return ['insert into accounting_entries ('.implode(', ', array_keys($row)).') values ('.implode(', ', array_fill(0, count($row), '?')).')', array_values($row)];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function rawTransferSql(string $entryId, string $debitCode, string $creditCode, int $amount): array
    {
        return ['insert into accounting_transfers (entry_id, ledger_id, entry_date, seq, debit_account_id, credit_account_id, currency, base_currency, amount, base_amount, kind)
                 values (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)', [
            $entryId, $this->ledger->getKey(), '2026-03-10',
            $this->ledger->account($debitCode)->getKey(), $this->ledger->account($creditCode)->getKey(),
            'USD', 'USD', $amount, $amount, 'normal',
        ]];
    }

    /** $expect: a fragment of the refusal, so a different guard (or a typo in the raw SQL) cannot pass for this one. */
    private function assertRefused(callable $write, string $what, string $expect): void
    {
        try {
            $write();
        } catch (PDOException $e) {
            // QueryException (a PDOException) for statement-time guards; a
            // bare PDOException for the deferred check, which fails at COMMIT.
            $this->assertStringContainsString($expect, $e->getMessage(), $what);

            return;
        }
        $this->fail("The database accepted a write it must refuse: {$what}");
    }

    /** Run $work in a second session with a short lock timeout; returns the SQLSTATE it failed with. */
    private function otherSession(callable $work): ?string
    {
        $cfg = config('database.connections.pgsql');
        $pdo = new \PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}", $cfg['username'], $cfg['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("set lock_timeout = '300ms'");
        $pdo->beginTransaction();
        try {
            $work($pdo);

            return null;
        } catch (PDOException $e) {
            return (string) $e->getCode();
        } finally {
            $pdo->rollBack();
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function rawEntry(string $date, int $transfers, ?string $periodId = null, array $extra = []): string
    {
        $id = (string) Str::ulid();
        $periodId ??= app(PeriodManager::class)->ensure($this->ledger, substr($date, 0, 7))->getKey();
        DB::table('accounting_entries')->insert($extra + [
            'id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $periodId,
            'entry_date' => $date, 'description' => 'raw', 'source_type' => 'raw', 'source_id' => $id,
            'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'transfer_count' => $transfers,
            'created_at' => now(),
        ]);

        return $id;
    }

    /** @param  array<string, mixed>  $extra */
    private function rawTransfer(string $entryId, int $seq, string $debitCode, string $creditCode, array $extra = []): void
    {
        DB::table('accounting_transfers')->insert($extra + [
            'entry_id' => $entryId, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'seq' => $seq,
            'debit_account_id' => $this->ledger->account($debitCode)->getKey(),
            'credit_account_id' => $this->ledger->account($creditCode)->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 100, 'base_amount' => 100, 'kind' => 'normal',
        ]);
    }

    public function test_truncate_is_refused(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        foreach (['accounting_transfers', 'accounting_period_balances', 'accounting_entries cascade', 'accounting_periods cascade', 'accounting_ledgers cascade'] as $table) {
            $this->assertRefused(fn () => DB::statement("truncate {$table}"), $table, 'cannot be truncated');
        }
        $this->assertSame(100, $this->bal('1100'));
    }

    public function test_a_raw_close_needs_exactly_the_certificate_rows_of_its_period(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 300, '2026-02-10'));
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();
        $row = fn (string $code, int $net) => [
            'period_id' => $feb, 'account_id' => $this->ledger->account($code)->getKey(), 'currency' => 'USD', 'party_key' => '',
            'net_amount' => $net, 'base_debit' => max($net, 0), 'base_credit' => max(-$net, 0),
        ];
        $close = fn () => DB::table('accounting_periods')->where('id', $feb)
            ->update(['status' => 'closed', 'checksum' => str_repeat('0', 64), 'entry_count' => 1, 'closed_at' => now()]);

        foreach ([
            'a wrong total' => [$row('1100', 301), $row('4000', -300)],
            'a missing row' => [$row('1100', 300)],
            'a row of zeros the period never touched' => [$row('1100', 300), $row('4000', -300), $row('2300', 0)],
        ] as $what => $rows) {
            DB::table('accounting_period_balances')->insert($rows);
            $this->assertRefused($close, $what, 'does not match its entries');
            DB::table('accounting_period_balances')->where('period_id', $feb)->delete();
        }

        DB::table('accounting_period_balances')->insert([$row('1100', 300), $row('4000', -300)]);
        $this->assertSame(1, $close());
    }

    public function test_a_stray_certificate_row_does_not_block_the_close(): void
    {
        $this->startBooksOn('2026-02-01');
        $this->accounting->post($this->ledger, $this->sale('S1', 300, '2026-02-10'));
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02');
        DB::table('accounting_period_balances')->insert([
            'period_id' => $feb->getKey(), 'account_id' => $this->ledger->account('1100')->getKey(), 'currency' => 'USD',
            'party_key' => 'x:1', 'net_amount' => 1, 'base_debit' => 1, 'base_credit' => 0,
        ]);

        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        $this->assertSame(300, $this->bal('1100'));
        $this->assertSame(0, DB::table('accounting_period_balances')->where('party_key', 'x:1')->count());
    }

    public function test_an_entry_cannot_reverse_another_ledgers_entry(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $theirs = $this->accounting->post($other, $this->sale('S1'));

        $this->assertRefused(fn () => DB::transaction(function () use ($theirs) {
            $id = $this->rawEntry('2026-03-10', 1, null, ['reverses_entry_id' => $theirs->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false]);
            $this->rawTransfer($id, 1, '4000', '1100');
        }), 'cross-ledger reversal', 'accounting_entries_reverses_fk');
        $this->accounting->reverse($other, $theirs, 'still reversible by its own ledger');
    }

    public function test_period_rows_tile_time(): void
    {
        app(PeriodManager::class)->ensure($this->ledger, '2026-02');

        $this->assertRefused(fn () => DB::table('accounting_periods')->insert([
            'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(), 'key' => 'Q', 'fiscal_year' => '2026',
            'starts_on' => '2026-02-15', 'ends_before' => '2026-03-15', 'status' => 'open',
        ]), 'overlapping period', 'overlaps');
    }

    public function test_a_purge_refuses_new_rows_in_its_ledger(): void
    {
        foreach ([
            'account' => fn () => DB::table('accounting_accounts')->insert(['id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(),
                'code' => '9000', 'name' => 'x', 'type' => 'asset']),
            'period' => fn () => DB::table('accounting_periods')->insert(['id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(),
                'key' => '2031-01', 'fiscal_year' => '2031', 'starts_on' => '2031-01-01', 'ends_before' => '2031-02-01', 'status' => 'open']),
        ] as $what => $insert) {
            $this->assertRefused(fn () => DB::transaction(function () use ($insert) {
                DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);
                $insert();
            }), $what, 'being purged');
        }
    }

    public function test_counters_currencies_and_certificates_stay_sane(): void
    {
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', '2026'));

        $this->assertRefused(fn () => DB::table('accounting_sequences')->update(['next_value' => -5]), 'negative counter', 'only moves forward');
        // An unused currency can be deleted (a typo); a used one cannot.
        $this->assertRefused(fn () => DB::table('accounting_currencies')->where('code', 'USD')->delete(), 'delete a used currency', 'foreign key');
        $this->assertSame(1, DB::table('accounting_currencies')->where('code', 'EUR')->delete());
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('1000')->getKey())
            ->update(['is_postable' => true]), 'group with children made postable', 'child accounts');
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('4000')->getKey())
            ->update(['revaluable' => true]), 'revaluable revenue', 'revaluable_check');
    }

    public function test_a_close_runs_under_read_committed_only(): void
    {
        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        try {
            $this->accounting->hardClosePeriod($this->ledger, '2026-01');
            $this->fail('closed under REPEATABLE READ');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('READ COMMITTED', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_posting_whose_period_closed_after_its_snapshot_fails_to_serialize(): void
    {
        config(['accounting.numbering.enabled' => false]);
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');          // the snapshot starts here
        $this->otherConnection()->exec("update accounting_periods set status = 'soft_closed', soft_closed_at = now() where id = '{$feb}'");

        try {
            $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
            $this->fail('posted into a period that closed after the snapshot');
        } catch (\Illuminate\Database\DeadlockException $e) {
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_raw_close_waits_for_an_open_posting(): void
    {
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));

        $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
            "update accounting_periods set status = 'closed', entry_count = 0, checksum = '".str_repeat('0', 64)."', closed_at = now() where id = '{$feb}'",
        )));

        DB::commit();
    }

    public function test_a_posting_share_locks_the_accounts_it_reads_rules_from(): void
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $read = array_key_first(preg_grep('/from "accounting_accounts" where .*"code" in .* for share/', $sql));
        $insert = array_key_first(preg_grep('/insert into "accounting_transfers"/', $sql));
        $this->assertNotNull($read);
        $this->assertLessThan($insert, $read);
    }

    public function test_reparenting_share_locks_the_ancestors(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1700', 'name' => 'G', 'type' => 'asset', 'postable' => false],
            ['code' => '1800', 'name' => 'A', 'type' => 'asset', 'postable' => false, 'parent' => '1700'],
            ['code' => '1900', 'name' => 'B', 'type' => 'asset', 'postable' => false],
        ]);
        $g = $this->ledger->account('1700')->getKey();
        $a = $this->ledger->account('1800')->getKey();
        $b = $this->ledger->account('1900')->getKey();

        DB::beginTransaction();
        DB::table('accounting_accounts')->where('id', $b)->update(['parent_id' => $a]);   // uncommitted: B under A

        // A under B would close the loop: it must wait for B's change, not miss it.
        $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
            "update accounting_accounts set parent_id = '{$b}' where id = '{$a}'",
        )));
        DB::rollBack();

        // The walk reaches past the new parent: B under A waits for a change
        // to A's parent G (the immediate parent A is not locked here).
        DB::beginTransaction();
        DB::table('accounting_accounts')->where('id', $g)->update(['name' => 'G2']);
        $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
            "update accounting_accounts set parent_id = '{$a}' where id = '{$b}'",
        )));
        DB::rollBack();
    }

    public function test_the_first_balance_lock_of_a_wallet_serializes_under_repeatable_read(): void
    {
        config(['accounting.numbering.enabled' => false]);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');
        // Another withdrawal creates the wallet's first lock row and commits.
        $account = $this->ledger->account('2150')->getKey();
        $key = $this->customer->getMorphClass().':'.$this->customer->getKey();
        $this->otherConnection()->exec("insert into accounting_balance_locks (account_id, currency, party_key, version) values ('{$account}', 'USD', '{$key}', 1)");

        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdraw')
                ->decrease('2150', 80, $this->customer)->decrease('1100', 80));
            $this->fail('the balance check read a stale snapshot');
        } catch (\Illuminate\Database\DeadlockException $e) {
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_revaluation_writes_a_new_version_of_the_ledger_row(): void
    {
        // Like a close: a REPEATABLE READ posting whose snapshot predates the
        // run then fails to serialize on its ledger lock, instead of missing
        // the run when it orders its entry id after it.
        $this->useExchangeAccount('7900');
        $this->accounting->seedChart($this->ledger, [
            ['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue'],
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)->increase('3000', 10_000));
        $version = fn () => DB::selectOne('select xmin::text as v from accounting_ledgers where id = ?', [$this->ledger->getKey()])->v;

        $before = $version();
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units * 11, 100_000));
        $this->assertNotSame($before, $version());
    }

    public function test_a_counter_committed_after_the_snapshot_is_never_number_zero(): void
    {
        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');
        $this->otherConnection()->exec("insert into accounting_sequences (ledger_id, series, scope, next_value) values ('{$this->ledger->getKey()}', 'INV', '2026', 2)");

        try {
            $this->accounting->nextNumber($this->ledger, 'INV', '2026');
            $this->fail('took a number from an invisible counter');
        } catch (PDOException $e) {
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_hold_outcome_locks_the_placement(): void
    {
        $withdrawal = \Jd1378\Accounting\Tests\Fixtures\Invoice::query()->create(['number' => 'WD-1']);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2160', 'name' => 'Pending', 'type' => 'liability', 'parties' => 'required'],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));
        $holds = $this->accounting->holds($this->ledger);
        $placed = $holds->place($withdrawal, '2150', '2160', 100, $this->customer);
        $lock = fn (\PDO $pdo) => $pdo->exec("select 1 from accounting_entries where id = '{$placed->getKey()}' for update");

        DB::beginTransaction();
        $holds->release($withdrawal);
        $this->assertSame('55P03', $this->otherSession($lock), 'an outcome locks the placement');
        DB::rollBack();
    }

    public function test_a_period_keeps_its_bounds_and_never_reopens_behind_a_close(): void
    {
        $manager = app(PeriodManager::class);
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        config(['accounting.periods.sequential_close' => false]);
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        $jan = $manager->ensure($this->ledger, '2026-01')->getKey();
        $apr = $manager->ensure($this->ledger, '2026-04')->getKey();

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $jan)->update(['status' => 'open']),
            'raw reopen behind a hard close', 'cannot reopen behind a closed period');
        foreach (['starts_on' => '2026-03-15', 'ends_before' => '2026-05-15', 'key' => '2026-13', 'fiscal_year' => '2025'] as $column => $value) {
            $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $apr)->update([$column => $value]),
                "period {$column} changed", 'identity and bounds never change');
        }
    }

    private function otherConnection(): \PDO
    {
        $cfg = config('database.connections.pgsql');

        $pdo = new \PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}", $cfg['username'], $cfg['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("set lock_timeout = '2s'");   // a regression fails the test instead of hanging it

        return $pdo;
    }

    public function test_a_reversal_row_must_name_what_it_reverses_is_not_a_reversal(): void
    {
        $reversal = $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S1')), 'typo');

        // reversed_is_reversal left NULL would skip both the CHECK and the composite FK.
        $this->assertRefused(fn () => DB::transaction(function () use ($reversal) {
            $id = $this->rawEntry('2026-03-10', 1, null, ['reverses_entry_id' => $reversal->getKey(), 'is_reversal' => true]);
            $this->rawTransfer($id, 1, '1100', '4000');
        }), 'reversal of a reversal with a NULL flag', 'accounting_entries_reversal_check');
    }

    public function test_a_purge_after_a_posting_in_one_transaction_commits(): void
    {
        DB::transaction(function () {
            $this->accounting->post($this->ledger, $this->sale('S1'));
            $this->accounting->purgeLedger($this->ledger);
        });

        $this->assertSame(0, DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->count());
        $this->assertSame(0, $this->entryCount());
    }

    public function test_counters_only_move_forward(): void
    {
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', '2026'));
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', '2026'));

        $this->assertRefused(fn () => DB::table('accounting_sequences')->update(['next_value' => 2]), 'rewound counter', 'only moves forward');
        $this->assertRefused(fn () => DB::table('accounting_sequences')->delete(), 'deleted counter', 'cannot be deleted');
        $this->assertRefused(fn () => DB::statement('truncate accounting_sequences'), 'truncated counters', 'cannot be truncated');
        $this->assertSame(3, DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', '2026')));
    }

    public function test_a_transfer_seq_outside_its_entry_is_refused(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 0, '1100', '4000');
        }), 'seq 0', 'out of range');
    }

    public function test_racing_overlapping_periods_cannot_both_commit(): void
    {
        $worker = $this->holdInAnotherProcess([[
            "insert into accounting_periods (id, ledger_id, key, fiscal_year, starts_on, ends_before, status) values (?, ?, 'H1', '2027', '2027-01-01', '2027-07-01', 'open')",
            [(string) Str::ulid(), $this->ledger->getKey()],
        ]]);
        try {
            // Waits for the worker's insert to commit, then sees it.
            $this->assertRefused(fn () => DB::table('accounting_periods')->insert([
                'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(), 'key' => 'Q2', 'fiscal_year' => '2027',
                'starts_on' => '2027-04-01', 'ends_before' => '2027-10-01', 'status' => 'open',
            ]), 'racing overlap', 'overlaps');
        } finally {
            $this->assertSame(0, $this->finish($worker));
        }
    }

    public function test_hold_outcomes_need_read_committed(): void
    {
        $withdrawal = \Jd1378\Accounting\Tests\Fixtures\Invoice::query()->create(['number' => 'WD-1']);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2160', 'name' => 'Pending', 'type' => 'liability', 'parties' => 'required'],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('2150', 100, $this->customer));
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 100, $this->customer);

        foreach ([
            'release' => fn () => $holds->release($withdrawal),
            'soft close' => fn () => $this->accounting->softClosePeriod($this->ledger, '2026-02'),
            'reopen' => fn () => $this->accounting->reopenPeriod($this->ledger, '2026-02'),
        ] as $what => $call) {
            DB::beginTransaction();
            DB::statement('set transaction isolation level repeatable read');
            try {
                $call();
                $this->fail("{$what} ran under REPEATABLE READ");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('READ COMMITTED', $e->getMessage(), $what);
            } finally {
                DB::rollBack();
            }
        }
        $this->assertSame('held', $holds->status($withdrawal));
    }

    public function test_a_reversal_racing_one_with_another_date_is_refused(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));
        DB::beginTransaction();
        $fingerprint = $this->accounting->reverse($this->ledger, $original, 'typo', null, '2026-03-12')->fingerprint;
        DB::rollBack();
        $theirs = (string) Str::ulid();

        // The same reversal under the real key, dated 2026-03-10, committing while this one runs.
        $worker = $this->holdInAnotherProcess([
            $this->rawEntrySql($theirs, $original->period_id, 'accounting_entry', $original->getKey(), 'reversal', $fingerprint,
                ['reverses_entry_id' => $original->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false]),
            $this->rawTransferSql($theirs, '4000', '1100', 100),
        ]);
        try {
            $this->accounting->reverse($this->ledger, $original, 'typo', null, '2026-03-12');
            $this->fail('a reversal asked for 2026-03-12 returned one dated 2026-03-10');
        } catch (\Jd1378\Accounting\Exceptions\CannotReverse $e) {
            $this->assertStringContainsString("already reversed by {$theirs} on 2026-03-10", $e->getMessage());
        } finally {
            $this->assertSame(0, $this->finish($worker));
        }
    }

    public function test_a_revaluation_committed_while_a_reversal_waits_blocks_it(): void
    {
        $first = DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1, null, ['source_type' => 'accounting_revaluation', 'source_id' => 'r1', 'purpose' => 'revaluation']);
            $this->rawTransfer($id, 1, '1100', '4000');

            return \Jd1378\Accounting\Models\Entry::query()->findOrFail($id);
        });
        usleep(2_000);
        $later = (string) Str::ulid();

        // A later revaluation holding the ledger exclusively, as revalue() does.
        $worker = $this->holdInAnotherProcess([
            ['select 1 from accounting_ledgers where id = ? for update', [$this->ledger->getKey()]],
            $this->rawEntrySql($later, $first->period_id, 'accounting_revaluation', 'r2', 'revaluation', str_repeat('0', 64)),
            $this->rawTransferSql($later, '1100', '4000', 100),
        ]);
        try {
            $this->accounting->reverse($this->ledger, $first, 'rate error');
            $this->fail('reversed a revaluation under a later one that committed meanwhile');
        } catch (\Jd1378\Accounting\Exceptions\CannotReverse $e) {
            $this->assertStringContainsString('A later revaluation stands on top of this one', $e->getMessage());
        } finally {
            $this->assertSame(0, $this->finish($worker));
        }
    }

    public function test_a_posting_share_locks_the_exchange_account_it_checks(): void
    {
        $this->useExchangeAccount('7900');
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
            ['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue'],
        ]);
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->increase('1150', 100, currency: 'USDT', baseAmount: 100)->decrease('1100', 100));

        // Archiving it waits for the posting instead of slipping in after the check.
        $read = array_key_first(preg_grep('/from "accounting_accounts" where "ledger_id" = \? and "code" = \? .*for share/', $sql));
        $this->assertNotNull($read);
        $this->assertLessThan(array_key_first(preg_grep('/insert into "accounting_entries"/', $sql)), $read);
    }

    public function test_the_purge_flag_erases_whole_ledgers_only(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $closed = $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $entry = \Jd1378\Accounting\Models\Entry::query()->where('period_id', $closed->getKey())->firstOrFail();
        $flag = fn () => DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);

        foreach ([
            'an entry of a closed period' => function () use ($entry) {
                DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete();
                DB::table('accounting_entries')->where('id', $entry->getKey())->delete();
            },
            'a certificate row' => fn () => DB::table('accounting_period_balances')->where('period_id', $closed->getKey())->limit(1)->delete(),
            'an unused account' => fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('2300')->getKey())->delete(),
        ] as $what => $delete) {
            $this->assertRefused(fn () => DB::transaction(function () use ($flag, $delete) {
                $flag();
                $delete();
            }), $what, 'only a whole ledger is purged');
        }
        $this->assertSame(100, $this->bal('1100'));
    }

    public function test_clearing_the_purge_flag_before_commit_does_not_free_a_certificate_row(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $closed = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertRefused(fn () => DB::transaction(function () use ($closed) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);
            DB::table('accounting_period_balances')->where('period_id', $closed->getKey())->delete();
            DB::select("select set_config('accounting.purge_ledger', '', true)");
        }), 'certificate rows deleted under a flag cleared before commit', 'only a whole ledger is purged');

        $this->assertSame(2, DB::table('accounting_period_balances')->where('period_id', $closed->getKey())->count());
        $this->assertSame(100, $this->bal('1100'));
    }

    public function test_close_and_reopen_records_are_written_by_their_transitions_only(): void
    {
        $manager = app(PeriodManager::class);
        $this->accounting->softClosePeriod($this->ledger, '2026-01', $this->customer);
        $jan = $manager->ensure($this->ledger, '2026-01')->getKey();
        $feb = $manager->ensure($this->ledger, '2026-02')->getKey();

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $jan)->update(['soft_closed_by_id' => 'someone-else']),
            'soft closer rewritten', 'keeps its soft-close record');
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $jan)->update(['status' => 'open', 'soft_closed_at' => null]),
            'soft close erased by a reopen', 'keeps its soft-close record');
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $feb)->update(['reopened_at' => '2020-01-01']),
            'reopen invented', 'keeps its reopen record');
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $feb)->update(['closed_by_id' => '1', 'closed_by_type' => 'user']),
            'closer of an open period', 'has no closer');

        // Each transition stamps the database clock, whatever the writer sent.
        DB::table('accounting_periods')->where('id', $feb)->update(['status' => 'soft_closed', 'soft_closed_at' => '2001-01-01 00:00:00']);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));
        $closed = $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $dbNow = substr(DB::selectOne("select (now() at time zone 'UTC')::date as d")->d, 0, 10);
        foreach ([
            DB::table('accounting_periods')->where('id', $feb)->value('soft_closed_at'),
            DB::table('accounting_periods')->where('id', $closed->getKey())->value('closed_at'),
            DB::table('accounting_entries')->where('source_id', 'S1')->value('created_at'),
        ] as $stamp) {
            $this->assertSame($dbNow, substr((string) $stamp, 0, 10));
        }
    }

    public function test_a_raw_transition_is_not_credited_to_the_previous_actor(): void
    {
        $this->startBooksOn('2026-02-01');
        $alice = $this->customer;
        $bob = Customer::query()->create(['name' => 'Bob']);
        $this->accounting->softClosePeriod($this->ledger, '2026-02', $alice);
        $this->accounting->reopenPeriod($this->ledger, '2026-02', $bob);
        $row = fn () => DB::table('accounting_periods')->where('ledger_id', $this->ledger->getKey())->where('key', '2026-02')->first();

        DB::table('accounting_periods')->where('id', $row()->id)->update(['status' => 'soft_closed']);
        $this->assertSame([null, null], [$row()->soft_closed_by_type, $row()->soft_closed_by_id]);
        DB::table('accounting_periods')->where('id', $row()->id)->update(['status' => 'open']);
        $this->assertSame([null, null], [$row()->reopened_by_type, $row()->reopened_by_id]);

        // The same actor acting again through the package is still recorded.
        $this->accounting->softClosePeriod($this->ledger, '2026-02', $alice);
        $this->accounting->reopenPeriod($this->ledger, '2026-02', $alice);
        $this->accounting->softClosePeriod($this->ledger, '2026-02', $alice);
        $this->assertSame((string) $alice->getKey(), $row()->soft_closed_by_id);
        $this->assertSame((string) $alice->getKey(), $row()->reopened_by_id);
    }

    public function test_accounts_are_never_deleted_and_a_moved_subtree_counts_toward_the_depth_limit(): void
    {
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('2300')->getKey())->delete(),
            'delete an unused account', 'never deleted');

        $parent = '1000';
        for ($i = 1; $i <= 59; $i++) {
            $this->accounting->seedChart($this->ledger, [['code' => "G{$i}", 'name' => 'g', 'type' => 'asset', 'postable' => false, 'parent' => $parent]]);
            $parent = "G{$i}";
        }
        $this->accounting->seedChart($this->ledger, [['code' => 'X0', 'name' => 'x', 'type' => 'asset', 'postable' => false]]);
        for ($i = 1, $below = 'X0'; $i <= 10; $i++, $below = 'X'.($i - 1)) {
            $this->accounting->seedChart($this->ledger, [['code' => "X{$i}", 'name' => 'x', 'type' => 'asset', 'postable' => false, 'parent' => $below]]);
        }
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('X0')->getKey())
            ->update(['parent_id' => $this->ledger->account('G59')->getKey()]), 'subtree past 64 levels', 'at most 64 levels deep');
    }

    public function test_a_purge_waits_for_an_open_posting_and_erases_it_too(): void
    {
        $period = app(PeriodManager::class)->ensure($this->ledger, '2026-03')->getKey();
        $theirs = (string) Str::ulid();
        // A posting in flight: it holds the ledger FOR SHARE until it commits.
        $worker = $this->holdInAnotherProcess([
            ['select 1 from accounting_ledgers where id = ? for share', [$this->ledger->getKey()]],
            $this->rawEntrySql($theirs, $period, 'raw', 'r1', 'raw', str_repeat('0', 64)),
            $this->rawTransferSql($theirs, '1100', '4000', 100),
        ]);
        try {
            $this->accounting->purgeLedger($this->ledger);
        } finally {
            $this->assertSame(0, $this->finish($worker));
        }

        $this->assertSame(0, DB::table('accounting_entries')->where('ledger_id', $this->ledger->getKey())->count());
        $this->assertSame(0, DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->count());
    }

    public function test_certificate_writes_wait_for_a_close_in_flight(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 300, '2026-02-10'));
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();
        $row = ['period_id' => $feb, 'account_id' => $this->ledger->account('1100')->getKey(), 'currency' => 'USD',
            'party_key' => 'x:1', 'net_amount' => 1, 'base_debit' => 1, 'base_credit' => 0];
        DB::table('accounting_period_balances')->insert($row);       // a stray row, as a raw writer could leave
        $columns = implode(', ', array_keys($row));
        $values = implode(', ', array_map(fn ($v) => is_int($v) ? (string) $v : "'{$v}'", $row));

        DB::beginTransaction();
        // A close updates the period row (FOR NO KEY UPDATE), as below.
        DB::select('select 1 from accounting_periods where id = ? for no key update', [$feb]);
        try {
            $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
                "insert into accounting_period_balances ({$columns}) values ({$values})".' on conflict do nothing',
            )), 'insert');
            $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
                "delete from accounting_period_balances where period_id = '{$feb}'",
            )), 'delete');
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_raw_soft_close_waits_for_an_open_posting(): void
    {
        $march = app(PeriodManager::class)->ensure($this->ledger, '2026-03')->getKey();
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
        try {
            $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
                "update accounting_periods set status = 'soft_closed', soft_closed_at = now() where id = '{$march}'",
            )));
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_raw_reopen_waits_for_a_close_in_flight(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $january = $this->accounting->softClosePeriod($this->ledger, '2026-01')->getKey();
        DB::beginTransaction();
        // A hard close of a later period holds the ledger until it commits.
        DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->lockForUpdate()->first();
        try {
            $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
                "update accounting_periods set status = 'open' where id = '{$january}'",
            )));
        } finally {
            DB::rollBack();
        }
    }

    public function test_guard_functions_ignore_tables_that_shadow_theirs(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $jan = $this->accounting->hardClosePeriod($this->ledger, '2026-01')->getKey();

        // A temporary table comes first in an unset search_path.
        $this->assertRefused(fn () => DB::transaction(function () use ($jan) {
            DB::statement('create temporary table accounting_periods (like public.accounting_periods) on commit drop');
            $this->rawEntry('2026-01-12', 1, $jan);
        }), 'entry behind a close, periods shadowed', 'inside a closed period');
    }

    public function test_the_migrations_roll_back_and_apply_again(): void
    {
        // An application's own function with this prefix is not the package's to change.
        DB::unprepared("create function accounting_of_the_app() returns int language sql as 'select 1'");
        $functions = fn () => DB::selectOne("select count(*) as n from pg_proc where proname like 'accounting\\_%' and proname <> 'accounting_of_the_app'")->n;
        $this->assertGreaterThan(0, $functions());

        $this->artisan('migrate:rollback')->assertExitCode(0);
        $this->assertSame(0, $functions());
        $this->assertSame(0, DB::selectOne("select count(*) as n from pg_class where relname like 'accounting\\_%'")->n);

        $this->artisan('migrate')->assertExitCode(0);
        $this->assertGreaterThan(0, $functions());
        $config = DB::selectOne("select array_to_string(proconfig, ',') as c from pg_proc where proname = 'accounting_periods_guard'")->c;
        $this->assertStringContainsString('search_path=pg_catalog, public, pg_temp', $config);
        $this->assertNull(DB::selectOne("select proconfig from pg_proc where proname = 'accounting_of_the_app'")->proconfig);
        DB::unprepared('drop function accounting_of_the_app()');
    }

    public function test_a_repeatable_read_posting_behind_a_later_hard_close_fails_to_serialize(): void
    {
        config(['accounting.numbering.enabled' => false, 'accounting.periods.sequential_close' => false]);
        $manager = app(PeriodManager::class);
        $manager->ensure($this->ledger, '2026-01');
        $manager->ensure($this->ledger, '2026-02');

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');          // the snapshot starts here
        // The close only locks the ledger and updates another period's row.
        $this->assertNull($this->onSecondConnection(fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-02')));

        try {
            $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-20'));
            $this->fail('posted behind a hard close committed after the snapshot');
        } catch (\Illuminate\Database\DeadlockException $e) {
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_repeatable_read_posting_behind_a_later_raw_soft_close_fails_to_serialize(): void
    {
        config(['accounting.numbering.enabled' => false, 'accounting.periods.sequential_close' => false]);
        $manager = app(PeriodManager::class);
        $manager->ensure($this->ledger, '2026-01');
        $feb = $manager->ensure($this->ledger, '2026-02')->getKey();

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');
        $this->otherConnection()->exec("update accounting_periods set status = 'soft_closed' where id = '{$feb}'");

        try {
            // Trigger only: the application check reads the stale snapshot.
            DB::table('accounting_entries')->insert([
                'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(),
                'period_id' => $manager->ensure($this->ledger, '2026-01')->getKey(), 'entry_date' => '2026-01-20',
                'description' => 'raw', 'source_type' => 'raw', 'source_id' => 'R1', 'purpose' => 'raw',
                'fingerprint' => str_repeat('0', 64), 'transfer_count' => 0, 'created_at' => now(),
            ]);
            $this->fail('an ordinary entry went in behind a soft close committed after the snapshot');
        } catch (PDOException $e) {
            $this->assertStringContainsString('40001', $e->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_account_rules_and_ledger_identity_change_under_read_committed_only(): void
    {
        $period = app(PeriodManager::class)->ensure($this->ledger, '2026-03')->getKey();
        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        try {
            DB::select('select 1 from accounting_accounts limit 1');   // the snapshot starts here
            // The first posting to 2300 and the ledger's first entry commit after the snapshot.
            $other = $this->otherConnection();
            $id = (string) Str::ulid();
            $other->beginTransaction();
            foreach ([$this->rawEntrySql($id, $period, 'raw', $id, 'raw', str_repeat('0', 64)), $this->rawTransferSql($id, '1100', '2300', 100)] as [$sql, $args]) {
                $other->prepare($sql)->execute($args);
            }
            $other->commit();

            $this->assertRefused(fn () => DB::table('accounting_accounts')->where('code', '2300')->where('ledger_id', $this->ledger->getKey())
                ->update(['contra' => true]), 'rules changed under REPEATABLE READ', 'under READ COMMITTED');
        } finally {
            DB::rollBack();
        }

        foreach ([
            'account' => fn () => tap(Account::query()->whereKey($this->ledger->account('2300')->getKey())->first())->update(['contra' => true]),
            'ledger' => fn () => tap(Ledger::query()->find($this->ledger->getKey()))->update(['starts_on' => '2026-04-01']),
            'raw ledger' => fn () => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['starts_on' => '2026-04-01']),
        ] as $what => $change) {
            DB::beginTransaction();
            DB::statement('set transaction isolation level repeatable read');
            try {
                $change();
                $this->fail("{$what} changed under REPEATABLE READ");
            } catch (\LogicException|PDOException $e) {
                $this->assertStringContainsString('READ COMMITTED', $e->getMessage(), $what);
            } finally {
                DB::rollBack();
            }
        }
        $this->assertFalse($this->ledger->account('2300')->contra);
    }

    public function test_a_period_is_created_under_read_committed_only(): void
    {
        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        try {
            // Its overlap check would miss a period committed after the snapshot.
            $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));
            $this->fail('created a period under REPEATABLE READ');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('READ COMMITTED', $e->getMessage());
        } finally {
            DB::rollBack();
        }

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        try {
            $this->assertRefused(fn () => DB::table('accounting_periods')->insert([
                'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(), 'key' => '2027-01', 'fiscal_year' => '2027',
                'starts_on' => '2027-01-01', 'ends_before' => '2027-02-01', 'status' => 'open',
            ]), 'raw period under REPEATABLE READ', 'under READ COMMITTED');
        } finally {
            DB::rollBack();
        }
    }

    public function test_an_entry_records_the_time_it_was_written_not_its_transaction_start(): void
    {
        DB::beginTransaction();
        $start = (float) DB::selectOne('select extract(epoch from now()) as t')->t;
        usleep(1_500_000);
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 100));
        DB::commit();

        $stored = DB::table('accounting_entries')->where('id', $entry->getKey())->value('created_at');
        $this->assertGreaterThanOrEqual(1.5, (float) \Carbon\CarbonImmutable::parse($stored, 'UTC')->format('U.u') - $start);
    }

    public function test_recorded_times_keep_microseconds_so_later_numbers_get_later_times(): void
    {
        config(['accounting.numbering.enabled' => true]);
        foreach (['accounting_entries.created_at', 'accounting_periods.soft_closed_at', 'accounting_periods.reopened_at', 'accounting_periods.closed_at', 'accounting_periods.created_at'] as $column) {
            [$table, $name] = explode('.', $column);
            $this->assertSame('timestamp(6) without time zone', DB::selectOne(
                'select format_type(atttypid, atttypmod) as t from pg_attribute where attrelid = ?::regclass and attname = ?', [$table, $name])->t, $column);
        }
        $entries = array_map(fn ($i) => $this->accounting->post($this->ledger, $this->sale("S{$i}", 100)), range(1, 3));
        $times = array_map(fn ($e) => DB::table('accounting_entries')->where('id', $e->getKey())->value('created_at'), $entries);
        $this->assertSame(['JE-2026-000001', 'JE-2026-000002', 'JE-2026-000003'], array_map(fn ($e) => $e->number, $entries));
        $this->assertSame($times, array_values(array_unique($times)), 'three entries in one second share a time');
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
    }

    public function test_every_guard_function_pins_its_search_path(): void
    {
        // Found by name, not from the migration's own list: a function added later is covered too.
        $unpinned = DB::select("select p.proname from pg_proc p join pg_namespace n on n.oid = p.pronamespace
            where n.nspname = current_schema() and p.proname like 'accounting\\_%'
              and not coalesce(array_to_string(p.proconfig, ',') like '%search_path=pg_catalog, public, pg_temp%', false)");

        $this->assertSame([], array_map(fn ($r) => $r->proname, $unpinned));
        $this->assertGreaterThanOrEqual(15, DB::selectOne("select count(*) as n from pg_proc where proname like 'accounting\\_%'")->n);
    }

    public function test_ledger_settings_are_guarded_by_the_database_too(): void
    {
        $ledger = fn (array $change) => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update($change);
        $ledger(['exchange_account' => '7900', 'fiscal_year_start_month' => 4]);      // nothing used yet
        $ledger(['fiscal_year_start_month' => 1]);
        $this->useExchangeAccount('7900');
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
            ['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue'],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('fx', '1', 'buy', '2026-02-10', 'Buy USDT')
            ->increase('1150', 1_000000, currency: 'USDT', baseAmount: 100)->decrease('1100', 100));
        $ledger(['starts_on' => '2025-06-01']);                                        // earlier: allowed
        $ledger(['starts_on' => '2026-01-01']);

        $this->assertRefused(fn () => $ledger(['starts_on' => '2026-02-11']), 'start past an entry', 'never past an entry');
        $this->assertRefused(fn () => $ledger(['fiscal_year_start_month' => 4]), 'fiscal year start', 'keeps its calendar');
        $this->assertRefused(fn () => $ledger(['calendar' => 'Other\\Calendar']), 'calendar', 'keeps its calendar');
        $this->assertRefused(fn () => $ledger(['exchange_account' => '7950']), 'used exchange account', 'stays the exchange account');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertRefused(fn () => $ledger(['starts_on' => '2025-06-01']), 'start after a hard close', 'never past an entry');
    }

    public function test_never_negative_turns_on_after_use_but_not_off(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $cash = fn (bool $on) => DB::table('accounting_accounts')->where('id', $this->ledger->account('1100')->getKey())->update(['never_negative' => $on]);

        $this->assertSame(1, $cash(true));
        $this->assertRefused(fn () => $cash(false), 'never_negative turned off', 'posting rules are fixed');

        $this->accounting->seedChart($this->ledger, [['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue']]);
        $this->assertRefused(
            fn () => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['exchange_account' => '1100']),
            'used account as exchange account', 'only an unused account',
        );
        $this->useExchangeAccount('7900');
        $this->assertRefused(
            fn () => DB::table('accounting_accounts')->where('id', $this->ledger->account('7900')->getKey())->update(['never_negative' => true]),
            'never_negative on the exchange account', 'never never_negative',
        );
    }

    public function test_preparing_periods_waits_for_the_ledger_before_the_period_lock(): void
    {
        // A close holds the ledger, then creates a period (the period lock).
        DB::beginTransaction();
        try {
            Ledger::query()->whereKey($this->ledger->getKey())->lockForUpdate()->first();
            app(PeriodManager::class)->ensure($this->ledger, '2026-02');
            // Taking the period lock first, then waiting for the ledger, would deadlock with it.
            $error = $this->onSecondConnection(fn () => $this->accounting->preparePeriods($this->ledger, '2026-05-01', '2026-06-30'));
        } finally {
            DB::rollBack();
        }
        $this->assertStringContainsString('55P03', (string) $error);
        $this->assertStringNotContainsString('accounting_periods_guard', (string) $error);
    }

    public function test_verify_finds_breaches_planted_past_the_triggers(): void
    {
        config(['accounting.numbering.enabled' => true]);
        $this->startBooksOn('2026-02-01');
        $this->accounting->post($this->ledger, $this->sale('S1', 300, '2026-02-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-03-10'));
        $original = $this->accounting->post($this->ledger, $this->sale('S3', 50, '2026-03-11'));
        $reversal = $this->accounting->reverse($this->ledger, $original, 'typo');

        // A superuser session with triggers off, as the docs warn about.
        DB::transaction(function () use ($reversal) {
            DB::statement('set local session_replication_role = replica');
            DB::table('accounting_transfers')->where('entry_date', '2026-02-10')->update(['amount' => 200, 'base_amount' => 200]);
            DB::table('accounting_entries')->where('number', 'JE-2026-000002')->update(['number' => 'JE-2026-000009']);
            DB::table('accounting_transfers')->where('entry_id', $reversal->getKey())->update(['amount' => 40, 'base_amount' => 40]);
            DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['starts_on' => '2026-03-01']);
        });

        $breaches = $this->accounting->verify([$this->ledger->fresh()])->breaches;
        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $breaches);
        foreach (['closed_periods_unchanged: closed period 2026-02 changed since its close',
            'numbers_are_gapless: JE-2026-* has 4 entries numbered 1..9 for 4 issued numbers',
            "reversals_mirror_originals: reversal {$reversal->getKey()} is not the mirror of its original"] as $expected) {
            $this->assertContains($expected, $messages);
        }
        $this->assertContains('entries_within_their_period', array_map(fn ($b) => $b->invariant, $breaches));
    }
}
