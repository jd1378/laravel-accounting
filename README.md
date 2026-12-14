# laravel-accounting

A double-entry accounting core for Laravel. It is designed so that the books cannot silently go wrong:

- **Append-only journal**: entries with signed integer lines in minor units. Corrections are reversals.
- **Balanced by the database**: a deferred PostgreSQL constraint checks every entry at commit.
- **Idempotent posting**: one entry per `(source document, posting role)`. A retry returns the existing entry; a conflicting replay is refused.
- **Soft and hard period close**: a soft close lets only adjustments in and can be reopened. A hard close is final and stores a certificate. A lock protocol prevents posting into a period that is closing, and nothing can be dated behind the last close.
- **Multi-currency on integers**: each line holds its units in its own currency and its value in the ledger's functional currency. Exchanges are netted through a currency trading account automatically, and there is a revaluation operation. Your code does the converting; the ledger never sees a decimal.
- **Year-end close** into retained earnings, plus an income statement that leaves the closing entries out.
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

// Currencies: code + decimals of the smallest booked unit (at most 8).
Accounting::defineCurrency('USD', 2);

// One ledger per set of books (tenant, company...), in its functional currency.
$ledger = Accounting::createLedger('Acme Ltd', 'USD', 'America/Toronto', owner: $team);

Accounting::seedChart($ledger, [
    ['code' => '1000', 'name' => 'Assets',       'type' => 'asset', 'postable' => false],
    ['code' => '1100', 'name' => 'Bank',         'type' => 'asset', 'parent' => '1000'],
    ['code' => '1200', 'name' => 'Receivables',  'type' => 'asset', 'parent' => '1000', 'requires_party' => true],
    ['code' => '2100', 'name' => 'Accrued expenses', 'type' => 'liability'],
    ['code' => '2300', 'name' => 'Sales tax payable', 'type' => 'liability'],
    ['code' => '3900', 'name' => 'Retained earnings', 'type' => 'equity'],
    ['code' => '4000', 'name' => 'Sales',        'type' => 'revenue'],
    ['code' => '5000', 'name' => 'Rent',         'type' => 'expense'],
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

// Month end: soft close (only ->asAdjustment() drafts post), then hard close when final.
Accounting::softClosePeriod($ledger, '2026-11');
Accounting::post($ledger, EntryDraft::forRef('accrual', 'nov-rent', 'accrue', '2026-11-30', 'Accrued rent')
    ->debit('5000', 90_000)->credit('2100', 90_000)->asAdjustment());
Accounting::closePeriod($ledger, '2026-11', auth()->user());   // final

// Year end: revenue and expenses into retained earnings (re-runnable).
Accounting::closeYear($ledger, '2026', '3900', auth()->user());
Accounting::incomeStatement($ledger, '2026-01-01', '2026-12-31')->netIncome();

// Read
Accounting::balance($ledger->account('1200'));                       // all time
Accounting::balance($ledger->account('1200'), '2026-11-30', $customer); // one customer, as of a date
Accounting::trialBalance($ledger)->isBalanced();
foreach (Accounting::statement($ledger->account('1100'), '2026-11-01', '2026-11-30') as $line) { /* ... */ }

// Gapless numbers for your own documents (inside the saving transaction)
$seq = Accounting::nextNumber($ledger, 'INV', '2026');
```

Amounts are **integers in the currency's smallest booked unit** (cents for USD, rials for IRR). `debit()` and `credit()` take positive amounts. Lines are stored signed: debit positive, credit negative.

### Multiple currencies

```php
// config/accounting.php: 'fx' => ['trading_account' => '7900'],   // revenue-type "FX gains and losses"
Accounting::defineCurrency('USDT', 6);
Accounting::seedChart($ledger, [
    ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'currency' => 'USDT', 'revalue' => true],
    ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'currency' => 'USDT',
     'requires_party' => true, 'revalue' => true],
    ['code' => '7900', 'name' => 'FX gains and losses', 'type' => 'revenue'],
]);

// You convert (with the rate source you trust) and post units + value.
Accounting::post($ledger, EntryDraft::for($deposit, 'deposit', $deposit->date, 'USDT deposit')
    ->debit('1150', 100_000000, currency: 'USDT', functional: 10_000)              // 100 USDT = $100.00
    ->credit('2150', 100_000000, $user, currency: 'USDT', functional: 10_000));

// An exchange: the trading lines are added for you.
Accounting::post($ledger, EntryDraft::for($swap, 'convert', $swap->date, 'Buy USDT')
    ->debit('1150', 100_000000, currency: 'USDT', functional: 10_000)
    ->credit('1100', 10_000));

// Month end: bring foreign monetary balances to the closing rate (your rate, your rounding).
Accounting::revalue($ledger, '2026-11-30', fn (Account $a, string $currency, int $units): int
    => $rates->toUsdCents($currency, $units, '2026-11-30'));

Accounting::balanceIn($ledger->account('2150'), 'USDT', party: $user);   // units
Accounting::balance($ledger->account('7900'));                           // FX result
```

Every entry balances in value and in each currency's units. Your own lines must balance in value (conversion rounding of 1 unit per foreign line is absorbed onto the trading account); a mistyped value is refused rather than booked as FX profit. A realized difference at settlement is explicit:

```php
// Invoiced 100 USDT at $100, paid when worth $110:
EntryDraft::for($payment, 'payment', $payment->date, 'USDT payment')
    ->debit('1150', 100_000000, currency: 'USDT', functional: 11_000)
    ->credit('1250', 100_000000, $customer, currency: 'USDT', functional: 10_000)
    ->fxResult('USDT', 1_000);   // realized gain, on the trading account
```

Years close in order (`closeYear` refuses a year whose predecessor is unclosed), and a year-end close is never reversed: post the adjustment and run `closeYear` again.

### Errors

Every refusal extends `Jd1378\Accounting\Exceptions\AccountingException`:

| Exception | When |
|---|---|
| `InvalidEntry` | Unbalanced (in value or units), fewer than 2 lines, unknown/group/archived account, wrong currency for the account, undefined currency, foreign line without its value, missing party on a control account, amount over the cap, date too far ahead |
| `PeriodClosed` | Date inside or behind a closed period (or a soft-closed one, unless an adjustment), or before the books start |
| `PeriodNotClosable` | Period not ended yet, an earlier period still open, or reopening behind a hard close |
| `IdempotencyConflict` | Same source and role already posted with different lines |
| `CannotReverse` | Reversing a reversal, no reason given, already reversed, or a hand-built "reversal" that does not mirror its original |
| `ImmutableRecord` | Updating or deleting an entry, line or closed period; changing an account's identity, a currency's scale, or a used ledger's currency, timezone or start date |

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
