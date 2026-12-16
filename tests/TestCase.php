<?php

namespace Jd1378\Accounting\Tests;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jd1378\Accounting\Accounting;
use Jd1378\Accounting\AccountingServiceProvider;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Runs on in-memory SQLite by default (application guards only). Set
 * ACCOUNTING_TEST_DB=pgsql (+ PG* env) to run the same suite against
 * PostgreSQL with the database guards. No test wraps itself in a
 * transaction: deferred constraint triggers only fire at a real commit.
 */
abstract class TestCase extends Orchestra
{
    use DatabaseMigrations;

    protected Accounting $accounting;

    protected Ledger $ledger;

    protected Customer $customer;

    protected function getPackageProviders($app): array
    {
        return [AccountingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        if (self::usingPgsql()) {
            // Every test runs migrate:fresh, which drops every table: never on a database that is not a test one.
            $database = getenv('PGDATABASE') ?: 'accounting_test';
            if (! str_contains($database, 'test')) {
                throw new \RuntimeException("Refusing to run the suite against PostgreSQL database {$database}: it drops every table, so its name must contain 'test'.");
            }
            $app['config']->set('database.default', 'pgsql');
            $app['config']->set('database.connections.pgsql', [
                'driver' => 'pgsql',
                'host' => getenv('PGHOST') ?: '127.0.0.1',
                'port' => getenv('PGPORT') ?: '5432',
                'database' => $database,
                'username' => getenv('PGUSER') ?: 'postgres',
                'password' => getenv('PGPASSWORD') ?: '',
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'disable',
            ]);
        } else {
            $app['config']->set('database.default', 'testing');
            $app['config']->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // migrate:fresh (DatabaseMigrations) drops these before every test.
        Schema::create('test_customers', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('test_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number');
        });

        $this->freezeAt('2026-03-15 10:00:00');
        $this->accounting = $this->app->make(Accounting::class);
        $this->accounting->defineCurrency('USD', 2);
        $this->accounting->defineCurrency('USDT', 6);
        $this->accounting->defineCurrency('EUR', 2);
        $this->ledger = $this->accounting->createLedger('Test books', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1000', 'name' => 'Assets', 'type' => 'asset', 'postable' => false],
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset', 'parent' => '1000'],
            ['code' => '1200', 'name' => 'Receivables', 'type' => 'asset', 'parent' => '1000', 'parties' => 'required'],
            ['code' => '2300', 'name' => 'VAT payable', 'type' => 'liability'],
            ['code' => '3000', 'name' => 'Owner equity', 'type' => 'equity'],
            ['code' => '3900', 'name' => 'Retained earnings', 'type' => 'equity'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
            ['code' => '5000', 'name' => 'Expenses', 'type' => 'expense'],
        ]);
        $this->customer = Customer::query()->create(['name' => 'Acme']);
    }

    protected function tearDown(): void
    {
        // A test that failed inside DB::beginTransaction() would otherwise
        // leave its locks held, and the next migrate:fresh would wait forever.
        if (isset($this->app)) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        $connections = isset($this->app) ? DB::getConnections() : [];
        parent::tearDown(); // rolls the migrations back on them
        foreach ($connections as $connection) {
            // Not left to PHP's cycle collector: one large test makes it run
            // so rarely that the suite runs out of database connections.
            $connection->disconnect();
        }
    }

    protected static function usingPgsql(): bool
    {
        // A typo would otherwise turn a PostgreSQL run into a green SQLite one.
        $db = getenv('ACCOUNTING_TEST_DB');
        if (! in_array($db, [false, '', 'sqlite', 'pgsql'], true)) {
            throw new \RuntimeException("ACCOUNTING_TEST_DB is 'sqlite' or 'pgsql' (got '{$db}').");
        }

        return $db === 'pgsql';
    }

    /** Point the test ledger at another exchange account; allowed while its exchange account holds no transfer. */
    protected function useExchangeAccount(?string $code): void
    {
        $this->ledger->update(['exchange_account' => $code]);
        $this->ledger->refresh();
    }

    /** Move the test ledger's books start; allowed while no period is hard-closed and no entry would fall before it. */
    protected function startBooksOn(string $day): void
    {
        $this->ledger->update(['starts_on' => $day]);
        $this->ledger->refresh();
    }

    protected function freezeAt(string $now): void
    {
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    /** A cash sale of $amount on $date. */
    protected function sale(string $ref, int $amount = 10_000, string $date = '2026-03-10'): EntryDraft
    {
        return EntryDraft::forRef('test_sale', $ref, 'issue', $date, "Sale {$ref}")
            ->increase('1100', $amount)
            ->increase('4000', $amount);
    }

    /** An expense paid in cash. */
    protected function expense(string $ref, int $amount, string $date = '2026-03-10'): EntryDraft
    {
        return EntryDraft::forRef('test_expense', $ref, 'pay', $date, "Expense {$ref}")
            ->increase('5000', $amount)
            ->decrease('1100', $amount);
    }

    protected function entryCount(): int
    {
        return DB::table('accounting_entries')->count();
    }

    /** Natural balance of an account in the base currency, as an int. */
    protected function bal(string $code, ?string $asOf = null, ?\Illuminate\Database\Eloquent\Model $party = null): int
    {
        return $this->accounting->baseBalance($this->ledger->account($code), $asOf, $party);
    }
}
