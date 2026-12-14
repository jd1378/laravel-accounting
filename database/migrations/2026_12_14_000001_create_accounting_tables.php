<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('accounting.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        // Currencies a ledger may use. Amounts are integers in each
        // currency's smallest booked unit; scale only records how many
        // decimals that unit is (USD 2, IRR 0, USDT 6) for display and
        // exports. The ledger never does decimal arithmetic. At most 8, so a
        // 64-bit integer still holds 92 billion units: book crypto in a unit
        // like 1e-8, not wei, and round dust off where it enters.
        $schema->create('accounting_currencies', function (Blueprint $t) {
            $t->string('code', 10)->primary();
            $t->unsignedTinyInteger('scale');
            $t->string('name')->nullable();
        });

        // A ledger is one set of books: a tenant, a company, a branch.
        // Every other table is scoped by ledger_id, and every unique key
        // includes it, so two ledgers can never see or collide with each other.
        $schema->create('accounting_ledgers', function (Blueprint $t) {
            $t->ulid('id')->primary();
            // String ids: works for int, UUID and ULID keys alike.
            $t->string('owner_type', 100)->nullable();
            $t->string('owner_id', 64)->nullable();
            $t->index(['owner_type', 'owner_id']);
            $t->string('name');
            // The base currency (IAS 21 "functional currency"): every line's
            // base_amount is in it, and the books balance in it.
            $t->string('base_currency', 10);
            $t->string('timezone', 64);
            // Nothing may be posted before this date (books start).
            $t->date('starts_on')->nullable();
            $t->timestamps();

            $t->foreign('base_currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
        });

        $schema->create('accounting_accounts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            // Stable business identifier (e.g. "1100"). Immutable.
            $t->string('code', 32);
            $t->string('name');
            // asset | liability | equity | revenue | expense. Immutable.
            $t->string('type', 16);
            $t->ulid('parent_id')->nullable();
            // false = a grouping (header) account: reports roll up into it,
            // nothing posts to it.
            $t->boolean('is_postable')->default(true);
            // true = a control account: every line must name a party, so the
            // subledger (per customer / supplier) is the lines themselves.
            $t->boolean('requires_party')->default(false);
            // Set = only lines in this currency (a USDT wallet, a USD bank).
            $t->string('fixed_currency', 10)->nullable();
            // Foreign balances re-measured at period end (cash, wallets,
            // receivables, payables; crypto if your policy says fair value):
            // revalue() brings its base value to what you say it is worth.
            $t->boolean('revaluable')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();

            $t->unique(['ledger_id', 'code']);
            $t->index(['ledger_id', 'type']);
            $t->foreign('fixed_currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
        });
        // Self-references go in a second statement: the primary key must exist first.
        $schema->table('accounting_accounts', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('accounting_accounts')->restrictOnDelete();
        });

        // One row per period that has ever been posted to or closed.
        // Absent = never used (and open).
        $schema->create('accounting_periods', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->string('key', 16);            // e.g. "2026-12" or "1405-09"
            $t->string('fiscal_year', 16);    // e.g. "2026" or "1405"
            $t->date('starts_on');            // inclusive
            $t->date('ends_before');          // exclusive: the next period's start
            // open -> soft_closed (adjustments only) -> closed (final).
            $t->string('status', 12)->default('open');
            $t->timestamp('soft_closed_at')->nullable();
            $t->string('soft_closed_by_type', 100)->nullable();
            $t->string('soft_closed_by_id', 64)->nullable();
            // The last reopen of a soft close, for the audit trail.
            $t->timestamp('reopened_at')->nullable();
            $t->string('reopened_by_type', 100)->nullable();
            $t->string('reopened_by_id', 64)->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('closed_by_type', 100)->nullable();
            $t->string('closed_by_id', 64)->nullable();
            // The certificate written at close: what the period contained.
            $t->unsignedInteger('entry_count')->nullable();
            $t->char('checksum', 64)->nullable();
            $t->timestamp('created_at')->nullable();

            $t->unique(['ledger_id', 'key']);
            $t->index(['ledger_id', 'starts_on']);
            $t->index(['ledger_id', 'status', 'ends_before']);
        });

        // A journal entry: the header of one balanced, atomic accounting event.
        $schema->create('accounting_entries', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->foreignUlid('period_id')->constrained('accounting_periods')->restrictOnDelete();
            $t->string('number', 32)->nullable();
            // The accounting (effective) date, in the ledger's timezone.
            $t->date('entry_date');
            $t->string('description', 500);
            // Idempotency key: one entry per (source document, purpose), e.g.
            // (invoice 42, 'issue') and (invoice 42, 'payment').
            $t->string('source_type', 100);
            $t->string('source_id', 64);
            $t->string('purpose', 64);
            // sha256 of the canonical lines, to tell a replay from a conflict.
            $t->char('fingerprint', 64);
            $t->unsignedSmallInteger('line_count');
            // Allowed into a soft-closed period (accruals, audit adjustments,
            // revaluation, year-end close).
            $t->boolean('is_adjustment')->default(false);
            $t->ulid('reverses_entry_id')->nullable();
            $t->string('actor_type', 100)->nullable();
            $t->string('actor_id', 64)->nullable();
            $t->json('meta')->nullable();
            // System (recorded) time. Entries are never updated: no updated_at.
            $t->timestamp('created_at');

            $t->unique(['ledger_id', 'source_type', 'source_id', 'purpose'], 'accounting_entries_source_unique');
            $t->unique(['ledger_id', 'number']);
            // An entry is reversed at most once.
            $t->unique('reverses_entry_id');
            $t->index(['ledger_id', 'entry_date', 'id']);
        });
        $schema->table('accounting_entries', function (Blueprint $t) {
            $t->foreign('reverses_entry_id')->references('id')->on('accounting_entries')->restrictOnDelete();
        });

        // A journal line. amount is signed, in minor units:
        // positive = debit, negative = credit. An entry's lines sum to zero.
        $schema->create('accounting_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('entry_id')->constrained('accounting_entries')->restrictOnDelete();
            // Denormalized from the entry (verified by trigger on pgsql) so that
            // balances and statements are single-table index range scans.
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->date('entry_date');
            $t->unsignedSmallInteger('line_no');
            $t->foreignUlid('account_id')->constrained('accounting_accounts')->restrictOnDelete();
            // Two numbers per line, both signed (debit > 0, credit < 0), both
            // integers in minor units:
            //   amount       how much of `currency` (100 USDT = 100000000);
            //                each entry balances on it per currency.
            //   base_amount  this line's effect on the books in the ledger's
            //                base currency: what `amount` was worth when
            //                posted, or, on a line with amount 0, a
            //                revaluation, exchange-result or rounding
            //                adjustment. Each entry balances on it in total.
            //                An account's base balance (the sum) is its
            //                carrying value; no single line is "what it is
            //                worth now".
            // For a base-currency line the two are equal.
            $t->string('currency', 10);
            $t->bigInteger('amount');
            $t->bigInteger('base_amount');
            $t->string('party_type', 100)->nullable();
            $t->string('party_id', 64)->nullable();
            $t->string('memo', 500)->nullable();

            $t->unique(['entry_id', 'line_no']);
            $t->index(['account_id', 'entry_date']);
            $t->index(['account_id', 'currency', 'entry_date']);
            $t->foreign('currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
            $t->index(['account_id', 'party_type', 'party_id', 'entry_date'], 'accounting_lines_subledger_idx');
            $t->index(['ledger_id', 'entry_date']);
            // A party's statement across all accounts.
            $t->index(['ledger_id', 'party_type', 'party_id', 'entry_date'], 'accounting_lines_party_idx');
        });

        // Per-account totals of a closed period, written once at close.
        // Closed periods are immutable, so this is a cache that can never go
        // stale; balances roll forward from it instead of rescanning history.
        $schema->create('accounting_period_balances', function (Blueprint $t) {
            $t->foreignUlid('period_id')->constrained('accounting_periods')->restrictOnDelete();
            $t->foreignUlid('account_id')->constrained('accounting_accounts')->restrictOnDelete();
            $t->string('currency', 10);
            // Net amount in `currency`, and base-currency debit and credit turnover.
            $t->bigInteger('net_amount');
            $t->unsignedBigInteger('base_debit');
            $t->unsignedBigInteger('base_credit');

            $t->primary(['period_id', 'account_id', 'currency']);
            $t->foreign('currency')->references('code')->on('accounting_currencies')->restrictOnDelete();
        });

        // Gapless counters (entry numbers, invoice numbers, ...).
        $schema->create('accounting_sequences', function (Blueprint $t) {
            $t->foreignUlid('ledger_id')->constrained('accounting_ledgers')->restrictOnDelete();
            $t->string('series', 32);
            $t->string('scope', 32);
            $t->unsignedBigInteger('next_value');

            $t->primary(['ledger_id', 'series', 'scope']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        // Self-references (account parents, reversals) block a plain drop.
        $schema->disableForeignKeyConstraints();
        $schema->dropIfExists('accounting_sequences');
        $schema->dropIfExists('accounting_period_balances');
        $schema->dropIfExists('accounting_lines');
        $schema->dropIfExists('accounting_entries');
        $schema->dropIfExists('accounting_periods');
        $schema->dropIfExists('accounting_accounts');
        $schema->dropIfExists('accounting_ledgers');
        $schema->dropIfExists('accounting_currencies');
        $schema->enableForeignKeyConstraints();
    }
};
