<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\LedgerNotFound;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\JalaliMonthlyCalendar;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\Fixtures\Invoice;
use Jd1378\Accounting\Tests\TestCase;
use PDO;
use RuntimeException;

/** Situations around the books: an archived account, a lagging replica, a purge elsewhere, strict models, very large charts. */
class RobustnessTest extends TestCase
{
    public function test_a_hold_ends_though_its_accounts_were_archived_or_its_value_passed_the_cap(): void
    {
        foreach (['release', 'settle'] as $outcome) {
            $hold = $this->foreignHold("WD-{$outcome}");
            $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units, 5_000));
            config(['accounting.posting.max_line_amount' => 15_000]);
            $this->ledger->account('2160')->update(['archived_at' => now()]);
            $this->ledger->account('2150')->update(['archived_at' => now()]);

            $holds = $this->accounting->holds($this->ledger);
            $outcome === 'release' ? $holds->release($hold) : $holds->settle($hold, '1150', paidBaseAmount: 20_000);

            $this->assertSame('ended', $holds->status($hold));
            $this->assertSame(0, $this->accounting->balance($this->ledger->account('2160'), currency: 'USDT')->amount);
            config(['accounting.posting.max_line_amount' => null]);
            $this->ledger->account('2160')->update(['archived_at' => null]);
            $this->ledger->account('2150')->update(['archived_at' => null]);
        }
    }

    public function test_a_settlement_keeps_the_checks_on_what_the_caller_chose(): void
    {
        $hold = $this->foreignHold('WD-1');
        $holds = $this->accounting->holds($this->ledger);
        config(['accounting.posting.max_line_amount' => 15_000]);
        try {
            $holds->settle($hold, '1150', paidBaseAmount: 1_000_000);
            $this->fail('a mistyped paidBaseAmount passed');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('exceeds the configured maximum', $e->getMessage());
        }
        $this->ledger->account('1150')->update(['archived_at' => now()]);
        $this->expectExceptionMessage('1150 is archived');
        $holds->settle($hold, '1150', paidBaseAmount: 10_000);
    }

    public function test_a_hold_that_could_never_end_is_not_placed(): void
    {
        $this->wallet();
        $party = (new class extends Customer
        {
            public function getMorphClass(): string
            {
                return 'no-such-alias';
            }
        })->newFromBuilder(['id' => 1]);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('names no model');
        $this->accounting->holds($this->ledger)->place(Invoice::query()->create(['number' => 'WD']), '2150', '2160', 1, $party);
    }

    public function test_reopening_a_period_that_was_never_closed_writes_nothing(): void
    {
        try {
            $this->accounting->reopenPeriod($this->ledger, '2099-01');
            $this->fail('reopened');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('never closed', $e->getMessage());
        }
        $this->assertSame(0, $this->ledger->periods()->count());
        $this->ledger->update(['fiscal_year_start_month' => 4]); // still free to change
    }

    public function test_every_run_of_a_year_closes_into_one_account_even_after_one_that_nets_to_zero(): void
    {
        $this->startBooksOn('2025-01-01');
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2025-05-01'));
        $this->accounting->post($this->ledger, $this->expense('E1', 100, '2025-05-01'));
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->accounting->post($this->ledger, $this->sale('late', 500, '2025-06-01'));

        try {
            $this->accounting->postYearEndClose($this->ledger, '2025', '3000');
            $this->fail('the year closed into two accounts');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('was closed into 3900', $e->getMessage());
        }
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
        $this->assertSame(500, $this->bal('3900'));
    }

    public function test_retained_earnings_must_be_able_to_take_a_loss(): void
    {
        $this->startBooksOn('2025-01-01');
        $this->accounting->post($this->ledger, $this->expense('E1', 100, '2025-05-01'));
        $this->ledger->account('3900')->update(['never_negative' => true]);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('may go negative');
        $this->accounting->postYearEndClose($this->ledger, '2025', '3900');
    }

    public function test_an_unchanged_rerun_returns_the_latest_run_whatever_the_writers_clock(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL stamps created_at itself.');
        }
        $this->foreignHold('WD-1');
        $this->freezeAt('2026-03-15 10:10:00'); // a server ten minutes ahead
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units, 5_000));
        $this->freezeAt('2026-03-15 10:00:00');
        $second = $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units, 8_000));
        $again = $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units, 8_000));

        $this->assertSame($second->getKey(), $again->getKey());
    }

    public function test_balances_work_with_lazy_loading_prevented(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 100));
        Model::preventLazyLoading();
        try {
            $cash = Account::query()->where('ledger_id', $this->ledger->getKey())->get()->firstWhere('code', '1100');
            $this->assertSame(100, $this->accounting->balance($cash)->amount);
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_retries_and_reversals_do_not_read_a_lagging_replica(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 100));
        $hold = $this->foreignHold('WD-1');
        $holds = $this->accounting->holds($this->ledger);
        $db = DB::connection();
        $primary = $db->getPdo();
        // A replica that has received nothing yet.
        $db->setReadPdo(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        try {
            $this->assertSame($entry->getKey(), $this->accounting->post($this->ledger, $this->sale('S1', 100))->getKey());
            $this->assertSame(2, (new CurrencyBook)->decimals('USD'));
            $this->assertSame('held', $holds->status($hold));
            $this->accounting->reverse($this->ledger, $entry, 'test');
        } finally {
            $db->setReadPdo($primary);
        }
        $this->assertSame(0, $this->bal('1100'));
    }

    public function test_a_currency_known_in_one_database_is_looked_up_again_in_another(): void
    {
        $book = new CurrencyBook;
        $this->assertSame(2, $book->decimals('USD'));
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'accounting.connection' => 'tenant']);
        try {
            DB::connection('tenant')->statement('create table accounting_currencies (code text, decimals integer, name text)');
            $this->expectException(InvalidEntry::class);
            $book->decimals('USD');
        } finally {
            config(['accounting.connection' => null]);
            DB::purge('tenant');
        }
    }

    public function test_a_purge_that_rolls_back_leaves_the_model_saved(): void
    {
        try {
            DB::transaction(function () {
                $this->accounting->purgeLedger($this->ledger);
                throw new RuntimeException('the application failed');
            });
        } catch (RuntimeException) {
        }
        $this->assertTrue($this->ledger->exists);
        $this->accounting->purgeLedger($this->ledger);
        $this->assertFalse($this->ledger->exists);
    }

    public function test_every_operation_on_a_purged_ledger_names_the_reason(): void
    {
        $this->accounting->purgeLedger(Ledger::query()->findOrFail($this->ledger->getKey()));
        foreach ([
            fn () => $this->accounting->post($this->ledger, $this->sale('S1')),
            fn () => $this->accounting->softClosePeriod($this->ledger, '2026-01'),
            fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-01'),
            fn () => $this->accounting->reopenPeriod($this->ledger, '2026-01'),
            fn () => $this->accounting->preparePeriods($this->ledger, '2026-01-01', '2026-02-01'),
            fn () => $this->accounting->postYearEndClose($this->ledger, '2026', '3900'),
            fn () => $this->accounting->holds($this->ledger)->release($this->customer),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("call {$i} passed");
            } catch (LedgerNotFound) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unknown_account_is_an_invalid_entry_wherever_it_is_named(): void
    {
        foreach ([
            fn () => $this->ledger->account('9999'),
            fn () => $this->accounting->seedChart($this->ledger, [['code' => '1', 'name' => 'x', 'type' => 'asset', 'parent' => '9999']]),
            fn () => $this->accounting->postYearEndClose($this->ledger, '2026', '9999'),
            fn () => $this->accounting->holds($this->ledger)->place($this->customer, '9999', '9999', 1),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("call {$i} passed");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('Unknown account 9999', $e->getMessage());
            }
        }
    }

    public function test_verify_is_not_ok_when_it_checked_nothing(): void
    {
        $this->assertSame(Severity::Unchecked, $this->accounting->verify([])->worst());
        $this->accounting->purgeLedger(Ledger::query()->findOrFail($this->ledger->getKey()));
        $this->assertSame(Severity::Unchecked, $this->accounting->verify([$this->ledger])->worst());
    }

    public function test_verify_reads_the_ledgers_current_settings(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '7900', 'name' => 'FX', 'type' => 'revenue'], ['code' => '7950', 'name' => 'FX 2', 'type' => 'revenue']]);
        $this->useExchangeAccount('7900');
        $stale = Ledger::query()->findOrFail($this->ledger->getKey());
        $this->useExchangeAccount('7950');
        $this->accounting->post($this->ledger, EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'Fee')->increase('1100', 5)->increase('7900', 5));

        $this->assertSame([], $this->accounting->verify([$stale])->breaches);
    }

    public function test_a_verify_command_that_cannot_read_exits_unchecked(): void
    {
        config(['database.connections.gone' => ['driver' => 'sqlite', 'database' => '/no/such/file.sqlite', 'prefix' => ''], 'accounting.connection' => 'gone']);
        try {
            $this->assertSame(3, Artisan::call('accounting:verify'));
        } finally {
            config(['accounting.connection' => null]);
        }
    }

    public function test_verify_sees_what_only_postgresql_constrains(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL refuses these writes itself.');
        }
        $this->accounting->post($this->ledger, $this->sale('S1', 100));
        foreach ([
            'unknown status' => fn () => DB::table('accounting_periods')->update(['status' => 'bogus']),
            'numbered outside 1..1' => fn () => DB::table('accounting_transfers')->update(['seq' => 9]),
            'malformed' => fn () => DB::table('accounting_transfers')->update(['amount' => 10.5, 'base_amount' => 10.5]),
        ] as $expect => $tamper) {
            DB::beginTransaction();
            $tamper();
            $messages = implode(' | ', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
            DB::rollBack();
            $this->assertStringContainsString($expect, $messages);
        }
    }

    public function test_a_document_counter_is_not_read_as_a_gap_once_its_series_numbers_the_journal(): void
    {
        DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', 'main'));
        config(['accounting.numbering.enabled' => true, 'accounting.numbering.series' => 'INV']);
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertSame([], $this->accounting->verify()->breaches);
    }

    public function test_an_error_message_shows_the_start_of_a_large_draft(): void
    {
        $draft = EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'Large');
        for ($i = 0; $i < 500; $i++) {
            $draft->increase('1100', 1);
        }
        try {
            $this->accounting->post($this->ledger, $draft);
            $this->fail('posted');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('... and 480 more lines', $e->getMessage());
            $this->assertLessThan(2_000, strlen($e->getMessage()));
        }
    }

    public function test_a_date_before_the_persian_calendar_is_named_as_the_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('starts on 0622-03-22');
        $this->accounting->createLedger('Old', 'USD', '0600-01-01', 'UTC', calendar: JalaliMonthlyCalendar::class);
    }

    public function test_a_chart_larger_than_the_parameter_limit_closes_reports_and_purges(): void
    {
        if (! self::usingPgsql()) {
            $this->markTestSkipped('The limit that matters is PostgreSQL\'s; SQLite\'s depends on its build.');
        }
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        DB::unprepared("set session_replication_role = replica;
            insert into accounting_accounts (id, ledger_id, code, name, type)
            select lpad(g::text, 26, '0'), '{$this->ledger->getKey()}', 'x' || g, 'x', 'revenue' from generate_series(1, 66000) g;
            set session_replication_role = origin");

        $this->assertSame(100, $this->accounting->incomeStatement($this->ledger, '2026-01-01', '2026-01-31')->netIncome());
        $this->assertTrue($this->accounting->hardClosePeriod($this->ledger, '2026-01')->isClosed());
        $this->accounting->purgeLedger($this->ledger);
        $this->assertSame(0, DB::table('accounting_accounts')->count());
    }

    private function wallet(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'Hot wallet', 'type' => 'asset'],
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2160', 'name' => 'Withdrawals pending', 'type' => 'liability', 'parties' => 'required', 'revaluable' => true],
            ['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue'],
        ]);
        if ($this->ledger->exchange_account === null) {
            $this->useExchangeAccount('7900');
        }
    }

    /** 100 USDT, carried at 10,000, held for a withdrawal. */
    private function foreignHold(string $number): Invoice
    {
        $this->wallet();
        $this->accounting->post($this->ledger, EntryDraft::forRef('deposit', $number, 'in', '2026-03-10', 'Deposit')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2150', 100_000000, $this->customer, 'USDT', 10_000));
        $hold = Invoice::query()->create(['number' => $number]);
        $this->accounting->holds($this->ledger)->place($hold, '2150', '2160', 100_000000, $this->customer, 'USDT', 10_000);

        return $hold;
    }
}
