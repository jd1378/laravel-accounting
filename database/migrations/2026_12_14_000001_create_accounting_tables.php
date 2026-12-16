<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Storage follows the transfer model (TigerBeetle-style): every stored row is
 * one balanced transfer from a credit account to a debit account, in one
 * currency. The row CHECKs below make each row, and so every entry, balanced
 * in its currency and in the base currency without any trigger. Composite
 * foreign keys keep rows inside their ledger and on their entry's date.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('accounting.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (DB::connection($this->getConnection())->getTablePrefix() !== '') {
            // The view, CHECKs and triggers name the tables in raw SQL.
            throw new \RuntimeException('The accounting tables do not support a table prefix; use a connection without one.');
        }
        // MySQL's default collation is case-insensitive and ignores trailing
        // spaces: idempotency keys and party ids must compare byte for byte,
        // as elsewhere ('Ali' and 'ali', 'abc' and 'abc ' are two). utf8mb4_bin
        // is not enough: it pads with spaces. The NO PAD binary collation is
        // utf8mb4_0900_bin on MySQL 8 and utf8mb4_nopad_bin on MariaDB.
        $db = DB::connection($this->getConnection());
        $binary = match (true) {
            $db->getDriverName() === 'mariadb', $db->getDriverName() === 'mysql' && $db->isMaria() => 'utf8mb4_nopad_bin',
            $db->getDriverName() === 'mysql' => 'utf8mb4_0900_bin',
            default => null,
        };

        // Currencies a ledger may use. Amounts are integers in each currency's
        // minor unit; `decimals` only records how many decimals that unit is
        // (USD 2, IRR 0, USDT 6) for display and exports. The ledger never
        // does decimal arithmetic. At most 8, so a 64-bit integer still holds
        // 92 billion units: book crypto in a unit like 1e-8, not wei.
        $schema->create('accounting_currencies', function (Blueprint $t) {
            $t->string('code', 10)->primary();
            $t->unsignedTinyInteger('decimals');
            $t->string('name')->nullable();
        });

        // A ledger is one set of books: a tenant, a company, a branch. Every
        // setting that gives its rows their meaning is stored here, so two
        // ledgers can differ and a config change cannot split one's history.
        $schema->create('accounting_ledgers', function (Blueprint $t) use ($binary) {
            $t->ulid('id')->primary();
            $t->string('owner_type', 100)->nullable();
            $t->string('owner_id', 64)->nullable();
            $t->index(['owner_type', 'owner_id']);
            $t->string('name');
            // The one currency the books balance and report in (IAS 21
            // "functional currency"). Every row's base_amount is in it.
            $t->string('base_currency', 10);
            $t->string('timezone', 64);
            // Nothing may be posted before this date (books start).
            $t->date('starts_on');
            // The PeriodCalendar class and the month its fiscal year starts in.
            $t->string('calendar');
            $t->unsignedTinyInteger('fiscal_year_start_month');
            // Code of the exchange account (null: entries cannot mix currencies).
            $t->string('exchange_account', 32)->nullable()->collation($binary);
            $t->datetimes();

            $t->foreign('base_currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
            $t->unique(['id', 'base_currency']); // target of transfers' base-currency FK
        });

        $schema->create('accounting_accounts', function (Blueprint $t) use ($binary) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            // Stable business identifier (e.g. "1100"). Immutable. Byte for
            // byte too: the configured exchange account is compared to codes
            // in PHP, so the lookup must not find '7900' for '7900 '.
            $t->string('code', 32)->collation($binary);
            $t->string('name');
            // asset | liability | equity | revenue | expense. Immutable.
            $t->string('type', 16);
            // Contra account (accumulated depreciation, sales returns): keeps
            // its parent type but normally carries the opposite balance, so
            // "increase" posts to the other side. Frozen once used.
            $t->boolean('contra')->default(false);
            $t->ulid('parent_id')->nullable();
            // false = a group (header) account: nothing posts to it. It
            // groups the chart for your own reports; the package's balance
            // reads refuse it rather than roll up into it.
            $t->boolean('is_postable')->default(true);
            // Parties (the customer, user or supplier a row belongs to):
            // none = refused, optional, required (control accounts such as
            // receivables or user balances). Frozen once used.
            $t->string('parties', 8)->default('none');
            // Set = only rows in this currency (a USDT wallet, a USD bank).
            $t->string('fixed_currency', 10)->nullable();
            // Re-measured by revalue() at period end.
            $t->boolean('revaluable')->default(false);
            // The balance (per currency and party) may not go below zero
            // through ordinary postings; reversals may, and are reported.
            $t->boolean('never_negative')->default(false);
            $t->dateTime('archived_at', 6)->nullable();
            $t->json('meta')->nullable();
            $t->datetimes();

            $t->unique(['ledger_id', 'code']);
            $t->unique(['ledger_id', 'id']); // target of transfers' account FKs
            $t->index(['ledger_id', 'type']);
            // Child lookups: the parent guard, the parent key's delete check, children().
            $t->index('parent_id');
            $t->foreign('fixed_currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
            // Declared with the table: SQLite cannot add a foreign key later,
            // and older Laravel versions silently skip it there.
            $t->foreign(['ledger_id', 'parent_id'], 'accounting_accounts_parent_fk')
                ->references(['ledger_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
        });

        // One row per period that has ever been posted to or closed.
        $schema->create('accounting_periods', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->string('key', 16);            // e.g. "2026-12" or "1405-09"
            $t->string('fiscal_year', 16);    // e.g. "2026" or "1405"
            $t->date('starts_on');            // inclusive
            $t->date('ends_before');          // exclusive: the next period's start
            // open -> soft_closed (adjusting entries only) -> closed (final).
            $t->string('status', 12)->default('open');
            $t->dateTime('soft_closed_at', 6)->nullable();
            $t->string('soft_closed_by_type', 100)->nullable();
            $t->string('soft_closed_by_id', 64)->nullable();
            $t->dateTime('reopened_at', 6)->nullable();
            $t->string('reopened_by_type', 100)->nullable();
            $t->string('reopened_by_id', 64)->nullable();
            $t->dateTime('closed_at', 6)->nullable();
            $t->string('closed_by_type', 100)->nullable();
            $t->string('closed_by_id', 64)->nullable();
            // The certificate written at hard close: what the period contained.
            $t->unsignedInteger('entry_count')->nullable();
            $t->char('checksum', 64)->nullable();
            $t->dateTime('created_at', 6)->nullable();

            $t->unique(['ledger_id', 'key']);
            $t->unique(['id', 'ledger_id']); // target of entries' period FK
            $t->index(['ledger_id', 'starts_on']);
            $t->index(['ledger_id', 'status', 'ends_before']);
        });

        // An entry: one business event, posted atomically and idempotently.
        // Entry numbers sort byte for byte, so one counter's numbers are an
        // index range of the (ledger, number) key (NumbersAreGapless).
        $numbers = $db->getDriverName() === 'pgsql' ? 'C' : $binary;
        $schema->create('accounting_entries', function (Blueprint $t) use ($binary, $numbers) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->ulid('period_id');
            $t->string('number', 32)->nullable()->collation($numbers);
            // The accounting date, in the ledger's timezone.
            $t->date('entry_date');
            $t->string('description', 500);
            // Idempotency key: one entry per (source document, purpose).
            $t->string('source_type', 100)->collation($binary);
            $t->string('source_id', 128)->collation($binary);     // fits a 0x-prefixed 32-byte hash
            $t->string('purpose', 64)->collation($binary);
            // sha256 of the lines as written, to tell a replay from a conflict.
            $t->char('fingerprint', 64);
            // How many transfer rows the entry has: none may be added or lost.
            $t->unsignedInteger('transfer_count');
            // Allowed into a soft-closed period.
            $t->boolean('is_adjustment')->default(false);
            $t->ulid('reverses_entry_id')->nullable();
            // is_reversal mirrors reverses_entry_id; reversed_is_reversal is
            // the reversed entry's is_reversal, forced to false by a composite
            // FK + CHECK: a reversal reverses an entry of its own ledger and
            // can never itself be reversed.
            $t->boolean('is_reversal')->default(false);
            $t->boolean('reversed_is_reversal')->nullable();
            $t->string('actor_type', 100)->nullable();
            $t->string('actor_id', 64)->nullable();
            $t->json('meta')->nullable();
            // System (recorded) time, UTC, to the microsecond so later numbers
            // do not share a second. Entries are never updated: no updated_at.
            $t->dateTime('created_at', 6);

            $t->unique(['ledger_id', 'source_type', 'source_id', 'purpose'], 'accounting_entries_source_unique');
            $t->unique(['ledger_id', 'number']);
            $t->unique('reverses_entry_id'); // reversed at most once
            $t->unique(['id', 'ledger_id', 'entry_date']); // target of transfers' entry FK
            $t->unique(['id', 'ledger_id', 'is_reversal']); // target of the reversal FK
            $t->index(['ledger_id', 'entry_date', 'id']);
            $t->index('period_id');                        // close certificates, roll-forward checks
            $t->foreign(['period_id', 'ledger_id'], 'accounting_entries_period_fk')
                ->references(['id', 'ledger_id'])->on('accounting_periods')->restrictOnDelete();
            // With the table, as for the accounts' parent key.
            $t->foreign(['reverses_entry_id', 'ledger_id', 'reversed_is_reversal'], 'accounting_entries_reverses_fk')
                ->references(['id', 'ledger_id', 'is_reversal'])->on('accounting_entries')->restrictOnDelete();
        });

        // One balanced transfer: `amount` of `currency` (and `base_amount` of
        // the base currency) moves onto the debit side of one account and the
        // credit side of another. Both numbers are >= 0; the sides give the
        // direction. base_amount is the row's effect on the books in the base
        // currency: usually what `amount` was worth when posted, or, with
        // amount 0, a revaluation, exchange-result or rounding adjustment.
        $schema->create('accounting_transfers', function (Blueprint $t) use ($binary) {
            $t->id();
            $t->ulid('entry_id');
            $t->ulid('ledger_id');
            $t->date('entry_date');
            $t->unsignedInteger('seq');
            $t->ulid('debit_account_id');
            $t->string('debit_party_type', 100)->nullable()->collation($binary);
            $t->string('debit_party_id', 64)->nullable()->collation($binary);
            $t->ulid('credit_account_id');
            $t->string('credit_party_type', 100)->nullable()->collation($binary);
            $t->string('credit_party_id', 64)->nullable()->collation($binary);
            $t->string('currency', 10);
            $t->string('base_currency', 10);
            $t->unsignedBigInteger('amount');
            $t->unsignedBigInteger('base_amount');
            // normal | exchange | rounding | exchange_result | revaluation | closing
            $t->string('kind', 16);
            $t->string('debit_memo', 500)->nullable();
            $t->string('credit_memo', 500)->nullable();

            $t->unique(['entry_id', 'seq']);
            $t->foreign(['entry_id', 'ledger_id', 'entry_date'], 'accounting_transfers_entry_fk')
                ->references(['id', 'ledger_id', 'entry_date'])->on('accounting_entries')->restrictOnDelete();
            $t->foreign(['ledger_id', 'debit_account_id'], 'accounting_transfers_debit_fk')
                ->references(['ledger_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $t->foreign(['ledger_id', 'credit_account_id'], 'accounting_transfers_credit_fk')
                ->references(['ledger_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $t->foreign(['ledger_id', 'base_currency'], 'accounting_transfers_base_currency_fk')
                ->references(['id', 'base_currency'])->on('accounting_ledgers')->restrictOnDelete();
            $t->foreign('currency')->references('code')->on('accounting_currencies')->restrictOnDelete();

            // Balances and statements per account, in (date, entry) order so a
            // statement page reads its rows along the index and stops early.
            $t->index(['debit_account_id', 'entry_date', 'entry_id'], 'accounting_transfers_debit_idx');
            $t->index(['credit_account_id', 'entry_date', 'entry_id'], 'accounting_transfers_credit_idx');
            $t->index(['debit_account_id', 'currency', 'entry_date', 'entry_id'], 'accounting_transfers_debit_currency_idx');
            $t->index(['credit_account_id', 'currency', 'entry_date', 'entry_id'], 'accounting_transfers_credit_currency_idx');
            $t->index(['debit_account_id', 'debit_party_type', 'debit_party_id', 'entry_date', 'entry_id'], 'accounting_transfers_debit_party_idx');
            $t->index(['credit_account_id', 'credit_party_type', 'credit_party_id', 'entry_date', 'entry_id'], 'accounting_transfers_credit_party_idx');
            // No ledger-wide party index: every party read also names the
            // account, and each index is paid for on every posting.
            $t->index(['ledger_id', 'entry_date']);
        });

        $db = DB::connection($this->getConnection());
        if (in_array($db->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            // Plain CHECKs on transfers, entries and accounts, for PostgreSQL
            // and MySQL. (SQLite cannot add constraints to an
            // existing table; there the same rules are enforced by the
            // application and the invariants.) The other CHECKs (account
            // type, period status and range, currency format) come with the
            // PostgreSQL triggers in the next migration: on MySQL nothing runs
            // them in CI, and its DDL is not transactional.
            $db->statement('ALTER TABLE accounting_transfers
                ADD CONSTRAINT accounting_transfers_amounts_check
                    CHECK (amount >= 0 AND base_amount >= 0 AND (amount > 0 OR base_amount > 0)),
                ADD CONSTRAINT accounting_transfers_base_check
                    CHECK (currency <> base_currency OR amount = base_amount),
                ADD CONSTRAINT accounting_transfers_parties_check
                    CHECK ((debit_party_type IS NULL) = (debit_party_id IS NULL)
                       AND (credit_party_type IS NULL) = (credit_party_id IS NULL)),
                ADD CONSTRAINT accounting_transfers_sides_check
                    CHECK (NOT (debit_account_id = credit_account_id
                       AND COALESCE(debit_party_type, \'\') = COALESCE(credit_party_type, \'\')
                       AND COALESCE(debit_party_id, \'\') = COALESCE(credit_party_id, \'\'))),
                ADD CONSTRAINT accounting_transfers_kind_check
                    CHECK (kind IN (\'normal\', \'exchange\', \'rounding\', \'exchange_result\', \'revaluation\', \'closing\'))');
            $db->statement('ALTER TABLE accounting_entries
                ADD CONSTRAINT accounting_entries_reversal_check CHECK (
                    (reverses_entry_id IS NULL AND NOT is_reversal AND reversed_is_reversal IS NULL)
                    OR (reverses_entry_id IS NOT NULL AND is_reversal AND reversed_is_reversal IS FALSE)),
                ADD CONSTRAINT accounting_entries_transfer_count_check CHECK (transfer_count >= 1)');
            $db->statement("ALTER TABLE accounting_accounts
                ADD CONSTRAINT accounting_accounts_parties_check CHECK (parties IN ('none', 'optional', 'required')),
                ADD CONSTRAINT accounting_accounts_revaluable_check CHECK (NOT revaluable OR type IN ('asset', 'liability'))");
            $db->statement('ALTER TABLE accounting_ledgers
                ADD CONSTRAINT accounting_ledgers_fiscal_year_check CHECK (fiscal_year_start_month BETWEEN 1 AND 12)');
        }

        // Each transfer seen from each side: the signed, debit-positive view
        // every reader uses (balances, statements, certificates, invariants).
        // A row's pairing partner carries no meaning, so the view has none:
        // sum sides per entry, account, party and currency.
        $db->statement(<<<'SQL'
CREATE VIEW accounting_transfer_sides AS
SELECT t.id AS transfer_id, t.entry_id, t.ledger_id, t.entry_date, t.seq, 'debit' AS side,
       t.debit_account_id AS account_id, t.debit_party_type AS party_type, t.debit_party_id AS party_id,
       t.currency, t.amount AS amount, t.base_amount AS base_amount, t.debit_memo AS memo, t.kind
FROM accounting_transfers t
UNION ALL
SELECT t.id, t.entry_id, t.ledger_id, t.entry_date, t.seq, 'credit',
       t.credit_account_id, t.credit_party_type, t.credit_party_id,
       t.currency, -t.amount, -t.base_amount, t.credit_memo, t.kind
FROM accounting_transfers t
SQL);

        // Totals of a hard-closed period, written once at close, per account,
        // currency and party. Closed periods are immutable, so this is a
        // cache that can never go stale; balances roll forward from it.
        $schema->create('accounting_period_balances', function (Blueprint $t) use ($binary) {
            $t->foreignUlid('period_id')->constrained('accounting_periods')->restrictOnDelete();
            $t->foreignUlid('account_id')->constrained('accounting_accounts')->restrictOnDelete();
            $t->string('currency', 10);
            // '' for no party, else "type:id".
            $t->string('party_key', 170)->default('')->collation($binary);
            $t->bigInteger('net_amount');
            $t->unsignedBigInteger('base_debit');
            $t->unsignedBigInteger('base_credit');

            $t->primary(['period_id', 'account_id', 'currency', 'party_key']);
            // One balance's rows across the closed periods (and the account
            // key's delete check): the primary key leads with the period.
            // Named: the default name is past MySQL's 64 characters.
            $t->index(['account_id', 'party_key', 'currency', 'period_id'], 'accounting_period_balances_account_idx');
            $t->foreign('currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
        });

        // Lock rows for never_negative balances: one per (account, currency,
        // party). They hold no balance; posting locks them so two withdrawals
        // from one wallet run one after the other, while other wallets
        // proceed in parallel. The balance itself is always derived.
        $schema->create('accounting_balance_locks', function (Blueprint $t) use ($binary) {
            $t->ulid('account_id');
            $t->string('currency', 10);
            $t->string('party_key', 170)->default('')->collation($binary);
            $t->unsignedBigInteger('version')->default(0);

            $t->primary(['account_id', 'currency', 'party_key']);
            $t->foreign('account_id')->references('id')->on('accounting_accounts')->restrictOnDelete();
            $t->foreign('currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
        });

        // Gapless counters (entry numbers, invoice numbers, ...).
        $schema->create('accounting_sequences', function (Blueprint $t) use ($binary) {
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->string('series', 32)->collation($binary);
            $t->string('scope', 32)->collation($binary);
            $t->unsignedBigInteger('next_value');

            $t->primary(['ledger_id', 'series', 'scope']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        // A rollback must not be a second, unguarded way to erase the books.
        // Test suites (DatabaseMigrations) roll back after every test.
        if (! app()->runningUnitTests() && $schema->hasTable('accounting_ledgers')
            && DB::connection($this->getConnection())->table('accounting_ledgers')->exists()) {
            throw new \RuntimeException('The accounting tables hold ledgers: erase each one with Accounting::purgeLedger() before rolling back.');
        }
        DB::connection($this->getConnection())->statement('DROP VIEW IF EXISTS accounting_transfer_sides');
        // Self-references (account parents, reversals) block a plain drop.
        $schema->disableForeignKeyConstraints();
        foreach (['accounting_sequences', 'accounting_balance_locks', 'accounting_period_balances', 'accounting_transfers',
            'accounting_entries', 'accounting_periods', 'accounting_accounts', 'accounting_ledgers', 'accounting_currencies'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->enableForeignKeyConstraints();
    }
};
