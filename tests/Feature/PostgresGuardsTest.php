<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;

/** The database-level guards. PostgreSQL only. */
class PostgresGuardsTest extends TestCase
{
    protected function setUp(): void
    {
        if (! self::usingPgsql()) {
            $this->markTestSkipped('Set ACCOUNTING_TEST_DB=pgsql to test the database guards.');
        }
        parent::setUp();
    }

    public function test_entries_and_lines_are_append_only(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', $entry->getKey())->update(['description' => 'x']));
        $this->assertRefused(fn () => DB::table('accounting_lines')->where('entry_id', $entry->getKey())->update(['amount' => 1]));
        $this->assertRefused(fn () => DB::table('accounting_lines')->where('entry_id', $entry->getKey())->delete());
    }

    public function test_an_unbalanced_raw_entry_fails_at_commit(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawLine($id, 1, '1100', 100, '2026-03-10');
            $this->rawLine($id, 2, '4000', -99, '2026-03-10');
        }));
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_balanced_raw_entry_is_accepted(): void
    {
        DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawLine($id, 1, '1100', 100, '2026-03-10');
            $this->rawLine($id, 2, '4000', -100, '2026-03-10');
        });

        $this->assertSame(1, $this->entryCount());
    }

    public function test_lines_cannot_be_added_to_a_committed_entry(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            $this->rawLine($entry->getKey(), 3, '1100', 5, '2026-03-10');
            $this->rawLine($entry->getKey(), 4, '4000', -5, '2026-03-10');
        }));
    }

    public function test_a_raw_entry_behind_a_close_is_refused(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $march = $this->accounting->post($this->ledger, $this->sale('S1'))->period_id;

        // Even pointing at an open period row, a date behind the close is refused.
        $this->assertRefused(fn () => DB::transaction(function () use ($march) {
            $id = $this->rawEntry('2026-01-15', 2, $march);
            $this->rawLine($id, 1, '1100', 100, '2026-01-15');
            $this->rawLine($id, 2, '4000', -100, '2026-01-15');
        }));
    }

    public function test_a_closed_period_never_reopens(): void
    {
        $period = $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->update(['status' => 'open']));
        $this->assertRefused(fn () => DB::table('accounting_periods')->where('id', $period->getKey())->delete());
    }

    public function test_cross_ledger_lines_are_refused(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD');
        $this->accounting->seedChart($other, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);

        $this->assertRefused(fn () => DB::transaction(function () use ($other) {
            $id = $this->rawEntry('2026-03-10', 2);
            DB::table('accounting_lines')->insert([
                'entry_id' => $id, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'line_no' => 1,
                'account_id' => $other->account('1100')->getKey(), 'amount' => 100,
                'currency' => 'USD', 'base_amount' => 100,
            ]);
            $this->rawLine($id, 2, '4000', -100, '2026-03-10');
        }));
    }

    public function test_an_account_type_never_changes(): void
    {
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('4000')->getKey())->update(['type' => 'expense']));
    }

    public function test_an_open_posting_blocks_a_close_until_it_commits(): void
    {
        DB::beginTransaction();
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-10'));

        // Another session tries to take the close lock while the posting is
        // uncommitted: it must wait, not slip in between.
        $this->assertSame('55P03', $this->otherSession(
            fn (\PDO $pdo) => $pdo->exec("select 1 from accounting_ledgers where id = '{$this->ledger->getKey()}' for update"),
        ));

        DB::commit();
    }

    public function test_a_running_close_blocks_a_raw_backdated_insert(): void
    {
        DB::beginTransaction();
        DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->lockForUpdate()->first();

        // The entry trigger takes the ledger FOR SHARE, so even a raw writer waits.
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-02');
        $this->assertSame('55P03', $this->otherSession(fn (\PDO $pdo) => $pdo->exec(
            "insert into accounting_entries (id, ledger_id, period_id, entry_date, description, source_type, source_id, purpose, fingerprint, line_count, created_at)
             values ('".Str::ulid()."', '{$this->ledger->getKey()}', '{$period->getKey()}', '2026-02-10', 'raw', 'raw', 'r1', 'raw', '".str_repeat('0', 64)."', 2, now())",
        )));

        DB::rollBack();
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

    public function test_purge_erases_a_whole_ledger(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S2')), 'dup');

        $this->accounting->purgeLedger($this->ledger);

        $this->assertSame(0, $this->entryCount());
        $this->assertSame(0, DB::table('accounting_ledgers')->count());
    }

    public function test_purge_cannot_rewrite_history(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$this->ledger->getKey()]);
            DB::table('accounting_lines')->where('entry_id', $entry->getKey())->where('line_no', 2)->delete();
            $this->rawLine($entry->getKey(), 2, '4000', -999, '2026-01-10');
        }));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_purge_of_one_ledger_does_not_unlock_another(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertRefused(fn () => DB::transaction(function () use ($other, $entry) {
            DB::select("select set_config('accounting.purge_ledger', ?, true)", [$other->getKey()]);
            DB::table('accounting_lines')->where('entry_id', $entry->getKey())->delete();
        }));
    }

    public function test_a_raw_line_without_party_type_on_a_control_account_is_refused(): void
    {
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            DB::table('accounting_lines')->insert([
                'entry_id' => $id, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10', 'line_no' => 1,
                'account_id' => $this->ledger->account('1200')->getKey(), 'amount' => 100, 'party_id' => '1',
            ]);
            $this->rawLine($id, 2, '4000', -100, '2026-03-10');
        }));
    }

    public function test_ledger_identity_and_account_hierarchy_are_guarded(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $this->assertRefused(fn () => DB::table('accounting_ledgers')->where('id', $this->ledger->getKey())->update(['timezone' => 'Asia/Tehran']));

        $assets = $this->ledger->account('1000')->getKey();
        // A group pointing at its own descendant... via a raw update that skips the model.
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1900', 'name' => 'Sub group', 'type' => 'asset', 'parent' => '1000', 'postable' => false],
        ]);
        $sub = $this->ledger->account('1900')->getKey();
        $this->assertRefused(fn () => DB::table('accounting_accounts')->where('id', $assets)->update(['parent_id' => $sub]));
        $this->assertRefused(fn () => DB::table('accounting_accounts')
            ->where('id', $this->ledger->account('2300')->getKey())->update(['parent_id' => $assets]));
    }

    public function test_currency_rules_are_enforced_by_the_database(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
        ]);

        // Balanced in value but not in USDT units: refused at commit.
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawFxLine($id, 1, '1150', 100, 'USDT', 1_000000);
            $this->rawFxLine($id, 2, '1100', -100, 'USDT', -2_000000);
        }));
        // A base-currency line whose amount differs from its base amount.
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawFxLine($id, 1, '1100', 100, 'USD', 101);
            $this->rawFxLine($id, 2, '4000', -100, 'USD', -101);
        }));
        // A fixed-currency account taking another currency.
        $this->assertRefused(fn () => DB::transaction(function () {
            $id = $this->rawEntry('2026-03-10', 2);
            $this->rawFxLine($id, 1, '1150', 100, 'USD', 100);
            $this->rawFxLine($id, 2, '4000', -100, 'USD', -100);
        }));
        // A currency's scale never changes.
        $this->assertRefused(fn () => DB::table('accounting_currencies')->where('code', 'USDT')->update(['scale' => 8]));
    }

    public function test_only_adjustments_enter_a_soft_closed_period(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $feb = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-02')->getKey();

        $this->assertRefused(fn () => DB::transaction(function () use ($feb) {
            $id = $this->rawEntry('2026-02-10', 2, $feb);
            $this->rawLine($id, 1, '1100', 100, '2026-02-10');
            $this->rawLine($id, 2, '4000', -100, '2026-02-10');
        }));
    }

    private function rawFxLine(string $entryId, int $no, string $code, int $amount, string $currency, int $fx): void
    {
        DB::table('accounting_lines')->insert([
            'entry_id' => $entryId, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-10',
            'line_no' => $no, 'account_id' => $this->ledger->account($code)->getKey(),
            'currency' => $currency, 'amount' => $fx, 'base_amount' => $amount,
        ]);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
        } catch (PDOException $e) {
            // QueryException for statement-time guards; a bare PDOException for
            // the deferred balance check, which fails at COMMIT.
            $this->assertStringContainsString('accounting', $e->getMessage());

            return;
        }
        $this->fail('The database accepted a write it must refuse.');
    }

    private function rawEntry(string $date, int $lineCount, ?string $periodId = null): string
    {
        $id = (string) Str::ulid();
        $periodId ??= app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, substr($date, 0, 7))->getKey();
        DB::table('accounting_entries')->insert([
            'id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $periodId,
            'entry_date' => $date, 'description' => 'raw', 'source_type' => 'raw', 'source_id' => $id,
            'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'line_count' => $lineCount,
            'created_at' => now(),
        ]);

        return $id;
    }

    private function rawLine(string $entryId, int $no, string $code, int $amount, string $date): void
    {
        DB::table('accounting_lines')->insert([
            'entry_id' => $entryId, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => $date,
            'line_no' => $no, 'account_id' => $this->ledger->account($code)->getKey(), 'amount' => $amount,
            'currency' => 'USD', 'base_amount' => $amount,
        ]);
    }
}
