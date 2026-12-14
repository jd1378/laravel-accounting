# laravel-accounting

A double-entry accounting core for Laravel. It is designed so that the books cannot silently go wrong:

- **Append-only journal**: entries with signed integer lines in minor units. Corrections are reversals.
- **Balanced by the database**: a deferred PostgreSQL constraint checks every entry at commit.
- **Idempotent posting**: one entry per `(source document, posting role)`. A retry returns the existing entry; a conflicting replay is refused.
- **Period close (hard)**: a lock protocol prevents posting into a period that is closing. Each close stores a certificate, and nothing can be dated behind the last close. Close a period only once its adjustments are done.
- **Derived balances**: balances roll forward from certified closed-period totals.
- **Invariant checker** (`php artisan accounting:verify`), extensible with your own domain checks.
- **Gapless numbering** for entries and for your own documents.
- **Pluggable fiscal calendars**: Gregorian months with any fiscal-year start, or Jalali (Persian).

Read [docs/BEST_PRACTICES.md](docs/BEST_PRACTICES.md) for the reasoning behind every rule, and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for how the package implements them.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- **PostgreSQL** for the full guarantees. On MySQL and SQLite the application guards and the invariant checker still work, but the database-level triggers are not installed (see ARCHITECTURE.md, "Driver support").
- `ext-intl` for `JalaliMonthlyCalendar`

## Install

```bash
composer require jd1378/laravel-accounting
php artisan vendor:publish --tag=accounting-config      # optional
php artisan migrate
```

To customize the migrations, set `run_migrations` to `false` and publish them with `--tag=accounting-migrations`.

## Use

```php
use Jd1378\Accounting\Facades\Accounting;
use Jd1378\Accounting\Posting\EntryDraft;

// One ledger per set of books (tenant, company...).
$ledger = Accounting::createLedger('Acme Ltd', 'USD', 2, 'America/Toronto', owner: $team);

Accounting::seedChart($ledger, [
    ['code' => '1000', 'name' => 'Assets',       'type' => 'asset', 'postable' => false],
    ['code' => '1100', 'name' => 'Bank',         'type' => 'asset', 'parent' => '1000'],
    ['code' => '1200', 'name' => 'Receivables',  'type' => 'asset', 'parent' => '1000', 'requires_party' => true],
    ['code' => '2300', 'name' => 'Sales tax payable', 'type' => 'liability'],
    ['code' => '4000', 'name' => 'Sales',        'type' => 'revenue'],
]);

// Post inside the transaction that saves the document.
DB::transaction(function () use ($ledger, $invoice) {
    $invoice->save();

    Accounting::post($ledger,
        EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
            ->debit('1200', $invoice->total, party: $invoice->customer)
            ->credit('4000', $invoice->net)
            ->credit('2300', $invoice->tax)
            ->by(auth()->user()));
});

// Payment: same document, another role.
Accounting::post($ledger, EntryDraft::for($invoice, 'payment', today(), "Payment {$invoice->number}")
    ->debit('1100', $invoice->total)
    ->credit('1200', $invoice->total, party: $invoice->customer));

// Correct a mistake (never edit): a mirrored entry, dated on the original's
// date while its period is open, else today.
Accounting::reverse($entry, 'Wrong customer', auth()->user());

// Pre-create period rows from a monthly scheduled job (avoids lock contention).
Accounting::openPeriods($ledger, now(), now()->addMonths(2));

// Close last month (refuses if it has not ended or an earlier month is open).
Accounting::closePeriod($ledger, '2026-11', auth()->user());

// Read
Accounting::balance($ledger->account('1200'));                       // all time
Accounting::balance($ledger->account('1200'), '2026-11-30', $customer); // one customer, as of a date
Accounting::trialBalance($ledger)->isBalanced();
foreach (Accounting::statement($ledger->account('1100'), '2026-11-01', '2026-11-30') as $line) { /* ... */ }

// Gapless numbers for your own documents (inside the saving transaction)
$seq = Accounting::nextNumber($ledger, 'INV', '2026');
```

Amounts are **integers in the currency's minor unit** (cents for USD, rials for IRR). `debit()` and `credit()` take positive amounts. Lines are stored signed: debit positive, credit negative.

### Errors

Every refusal extends `Jd1378\Accounting\Exceptions\AccountingException`:

| Exception | When |
|---|---|
| `InvalidEntry` | Unbalanced, fewer than 2 lines, unknown/group/archived account, missing party on a control account, amount over the cap, date too far ahead |
| `PeriodClosed` | Date inside or behind a closed period, or before the books start |
| `PeriodNotClosable` | Period not ended yet, or an earlier period still open |
| `IdempotencyConflict` | Same source and role already posted with different lines |
| `CannotReverse` | Reversing a reversal, no reason given, already reversed, or a hand-built "reversal" that does not mirror its original |
| `ImmutableRecord` | Updating or deleting an entry, line or closed period; changing an account's identity, or a used ledger's currency, scale, timezone or start date |

On PostgreSQL, a write that bypasses the package and breaks a rule fails with a `QueryException`. The deferred balance check fails at COMMIT, which Laravel raises as a bare `PDOException`.

Run posting transactions under **READ COMMITTED** (the PostgreSQL default). Retry the whole transaction on `DeadlockException`, or on a `UniqueConstraintViolationException` raised under REPEATABLE READ. See ARCHITECTURE.md.

### Fiscal calendar

```php
// config/accounting.php
'calendar' => \Jd1378\Accounting\Periods\MonthlyCalendar::class,
'fiscal_year_start_month' => 7,   // FY "2026" = 2026-07 .. 2027-06

// or Persian months, FY from 1 Farvardin, keys like "1405-01"
'calendar' => \Jd1378\Accounting\Periods\JalaliMonthlyCalendar::class,
```

Pick the calendar before the first posting and never change it: period rows store the bounds it computed.

### Invariants

```bash
php artisan accounting:verify            # all ledgers; exit code 1 on any breach
php artisan accounting:verify --ledger=01J...
```

Schedule it daily. Add domain checks (for example "the receivables balance per customer equals that customer's open invoices") by implementing `Jd1378\Accounting\Invariants\Invariant` and listing the class under `accounting.invariants`.

## Develop

```bash
composer install
vendor/bin/phpunit                                    # SQLite, application guards
ACCOUNTING_TEST_DB=pgsql PGHOST=127.0.0.1 PGPORT=5432 \
  PGUSER=postgres PGDATABASE=accounting_test vendor/bin/phpunit   # + database guards, lock races
```
