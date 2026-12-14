<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\EntryDraft;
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

        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', $entry->getKey())->update(['description' => 'x']));
        $this->assertRefused(fn () => DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->update(['amount' => 1]));
        $this->assertRefused(fn () => DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete());
    }

    public function test_every_row_is_balanced_by_construction(): void
    {
        foreach ([
            'negative amount' => ['amount' => -100, 'base_amount' => -100],
            'base differs in the base currency' => ['amount' => 100, 'base_amount' => 101],
            'both zero' => ['amount' => 0, 'base_amount' => 0],
        ] as $what => $amounts) {
            $this->assertRefused(fn () => DB::transaction(function () use ($amounts) {
                $id = $this->rawEntry('2026-03-10', 1);
                $this->rawTransfer($id, 1, '1100', '4000', $amounts);
            }), $what);
        }
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '1100');
        }), 'same account on both sides');
        $this->assertSame(0, $this->entryCount());
    }

    public function test_an_entry_missing_a_transfer_fails_at_commit(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawTransfer($id, 1, '1100', '4000');
        }));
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

        $this->assertRefused(fn () => $this->rawTransfer($entry->getKey(), 2, '1100', '4000'));
    }

    public function test_rows_stay_in_their_ledger_and_on_their_entry_date(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD');
        $this->accounting->seedChart($other, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);

        $this->assertRefused(fn () => DB::transaction(function () use ($other) {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '4000', ['debit_account_id' => $other->account('1100')->getKey()]);
        }), 'cross-ledger account');
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 1);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-03-11']);
        }), 'transfer dated off its entry');
    }

    public function test_account_rules_are_enforced_on_raw_transfers(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
        ]);
        foreach ([
            'party on a no-party account' => ['1100', '4000', ['debit_party_type' => 'x', 'debit_party_id' => '1']],
            'control account without party' => ['1200', '4000', []],
            'group account' => ['1000', '4000', []],
            'wrong fixed currency' => ['1150', '4000', []],
        ] as $what => [$debit, $credit, $extra]) {
            $this->assertRefused(fn () => DB::transaction(function () use ($debit, $credit, $extra) {
                $id = $this->rawEntry('2026-03-10', 1);
                $this->rawTransfer($id, 1, $debit, $credit, $extra);
            }), $what);
        }
    }

    public function test_a_reversal_of_a_reversal_is_impossible(): void
    {
        $reversal = $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S1')), 'typo');

        $this->assertRefused(fn () => DB::transaction(function () use ($reversal) {
            $id = $this->rawEntry('2026-03-10', 1, null, [
                'reverses_entry_id' => $reversal->getKey(), 'is_reversal' => true, 'reversed_is_reversal' => false,
            ]);
            $this->rawTransfer($id, 1, '1100', '4000');
        }));
    }

    public function test_nothing_is_written_behind_a_close(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $march = $this->accounting->post($this->ledger, $this->sale('S1'))->period_id;
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();

        $this->assertRefused(fn () => DB::transaction(function () use ($march) {
            $id = $this->rawEntry('2026-01-15', 1, $march);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-01-15']);
        }), 'behind a hard close');
        $this->assertRefused(fn () => DB::transaction(function () use ($feb) {
            $id = $this->rawEntry('2026-02-10', 1, $feb);
            $this->rawTransfer($id, 1, '1100', '4000', ['entry_date' => '2026-02-10']);
        }), 'ordinary entry in a soft-closed period');
    }

    public function test_a_closed_period_never_reopens(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->update(['status' => 'open']));
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->delete());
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
        ]), 'certificate row added to a closed period');

        // Closing by hand without a matching certificate would drop the period's rows from balances.
        $this->accounting->post($this->ledger, $this->sale('S2', 300, '2026-02-10'));
        $feb = app(PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $feb)
            ->update(['status' => 'closed', 'checksum' => str_repeat('0', 64), 'entry_count' => 1, 'closed_at' => now()]),
            'closed without a certificate');
        $this->assertRefused(fn () => DB::table('accounting_periods')->insert([
            'id' => (string) Str::ulid(), 'ledger_id' => $this->ledger->getKey(), 'key' => '2026-09', 'fiscal_year' => '2026',
            'starts_on' => '2026-09-01', 'ends_before' => '2026-10-01', 'status' => 'closed',
        ]), 'period created closed');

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
        $this->accounting->reverse(\Jd1378\Accounting\Models\Entry::query()->where('source_id', 'warm')->firstOrFail(), 'warm-up');

        DB::beginTransaction();
        DB::statement('set transaction isolation level repeatable read');
        DB::select('select 1 from accounting_ledgers limit 1');          // the snapshot starts here

        // Another session withdraws the whole balance and commits.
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
            ->where('id', $this->ledger->account('4000')->getKey())->update(['type' => 'expense']));
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('1100')->getKey())->update(['parties' => 'required']));
        $this->assertRefused(fn () => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['timezone' => 'Asia/Tehran']));
        $this->assertRefused(fn () => DB::table('accounting_currencies')->where('code', 'USDT')->update(['decimals' => 8]));

        $this->accounting->seedChart($this->ledger, [
            ['code' => '1900', 'name' => 'Sub group', 'type' => 'asset', 'parent' => '1000', 'postable' => false],
        ]);
        $assets = $this->ledger->account('1000')->getKey();
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $assets)
            ->update(['parent_id' => $this->ledger->account('1900')->getKey()]), 'cycle');
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('2300')->getKey())->update(['parent_id' => $assets]), 'parent of another type');
    }

    public function test_purge_erases_a_whole_ledger_and_nothing_else(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S2')), 'dup');

        // The purge flag of one ledger does not unlock another, and cannot rewrite history.
        $other = $this->accounting->createLedger('Other', 'USD');
        $entry = $this->accounting->post($this->ledger, $this->sale('S3'));
        $this->assertRefused(fn () => DB::transaction(function () use ($other, $entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$other->getKey()]);
            DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete();
        }));
        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);
            DB::table('accounting_transfers')->where('entry_id', $entry->getKey())->delete();
            $this->rawTransfer($entry->getKey(), 1, '1100', '4000', ['amount' => 9, 'base_amount' => 9]);
        }));

        $this->accounting->purgeLedger($this->ledger);
        $this->assertSame(0, DB::table('accounting_entries')->where('ledger_id', $this->ledger->getKey())->count());
        $this->assertSame(1, DB::table('accounting_ledgers')->count());
    }

    public function test_an_open_posting_blocks_a_close_until_it_commits(): void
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
        DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->lockForUpdate()->first();

        $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
            "insert into accounting_entries (id, ledger_id, period_id, entry_date, description, source_type, source_id, purpose, fingerprint, transfer_count, created_at)
             values ('".Str::ulid()."', '{$this->ledger->getKey()}', '{$period->getKey()}', '2026-02-10', 'raw', 'raw', 'r1', 'raw', '".str_repeat('0', 64)."', 1, now())",
        )));

        DB::rollBack();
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
        }

        DB::beginTransaction();
        $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdraw')
            ->decrease('2150', 600, $this->customer)->decrease('1100', 600));

        $account = $this->ledger->account('2150')->getKey();
        // Exactly what the poster does: claim the lock row, then lock it.
        // The claim waits on another session's uncommitted claim of the same key.
        $lockOf = fn ($user) => function (\PDO $pdo) use ($account, $user) {
            $key = $user->getMorphClass().':'.$user->getKey();
            $pdo->exec("insert into accounting_balance_locks (account_id, currency, party_key)
                values ('{$account}', 'USD', '{$key}') on conflict do nothing");
            $pdo->exec("select 1 from accounting_balance_locks where account_id = '{$account}'
                and currency = 'USD' and party_key = '{$key}' for update");
        };
        $this->assertSame('55P03', $this->otherSession($lockOf($this->customer)), 'same wallet must wait');
        $this->assertNull($this->otherSession($lockOf($other)), 'another wallet must not wait');

        DB::commit();
    }

    private function assertRefused(callable $write, string $what = ''): void
    {
        try {
            $write();
        } catch (PDOException) {
            // QueryException (a PDOException) for statement-time guards; a
            // bare PDOException for the deferred check, which fails at COMMIT.
            $this->addToAssertionCount(1);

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
}
