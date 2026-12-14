# laravel-accounting

A double-entry accounting core for Laravel. It is designed so that the books cannot silently go wrong:

- **Append-only journal**: entries with signed integer lines in minor units. Corrections are reversals, never edits.
- **Balanced by the database**: a deferred PostgreSQL constraint checks every entry at commit.
- **Idempotent posting**: one entry per `(source document, purpose)`. A retry returns the existing entry; a conflicting replay is refused.
- **Soft and hard period close**: a soft close lets only adjusting entries in and can be reopened. A hard close is final and stores a certificate. A lock protocol keeps postings and closes from racing, and nothing can be dated behind the last close.
- **Several currencies, integers only**: each line records how much of its currency it moves and what that is worth in the ledger's base currency. Exchanges are netted through a currency trading account automatically. Your code converts; the ledger never sees a decimal or a rate.
- **Period-end operations**: revaluation, and the year-end close into retained earnings. Both can be re-run safely.
- **Reports and checks**: derived balances (rolled forward from closed periods), trial balance, income statement, statements, and an invariant checker (`php artisan accounting:verify`).
- **Gapless numbering** and **pluggable fiscal calendars** (Gregorian with any fiscal-year start, or Jalali).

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

// Currencies: code + decimals of the minor unit amounts are stored in (at most 8).
Accounting::defineCurrency('USD', 2);

// One ledger per set of books (tenant, company...). Its base currency is the
// one it balances and reports in.
$ledger = Accounting::createLedger('Acme Ltd', 'USD', 'America/Toronto', owner: $team);

Accounting::seedChart($ledger, [
    ['code' => '1000', 'name' => 'Assets',            'type' => 'asset', 'postable' => false],
    ['code' => '1100', 'name' => 'Bank',              'type' => 'asset', 'parent' => '1000'],
    ['code' => '1200', 'name' => 'Receivables',       'type' => 'asset', 'parent' => '1000', 'requires_party' => true],
    ['code' => '2100', 'name' => 'Accrued expenses',  'type' => 'liability'],
    ['code' => '2300', 'name' => 'Sales tax payable', 'type' => 'liability'],
    ['code' => '3900', 'name' => 'Retained earnings', 'type' => 'equity'],
    ['code' => '4000', 'name' => 'Sales',             'type' => 'revenue'],
    ['code' => '5000', 'name' => 'Rent',              'type' => 'expense'],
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

// Payment: same document, another purpose.
Accounting::post($ledger, EntryDraft::for($invoice, 'payment', today(), "Payment {$invoice->number}")
    ->debit('1100', $invoice->total)
    ->credit('1200', $invoice->total, party: $invoice->customer));

// Correct a mistake (never edit): a mirrored entry, dated on the original's
// date while its period is open, else today.
Accounting::reverse($entry, 'Wrong customer', auth()->user());

// Read
Accounting::balance($ledger->account('1200'));                                // all time
Accounting::balance($ledger->account('1200'), '2026-11-30', $customer);        // one customer, as of a date
Accounting::trialBalance($ledger)->isBalanced();
Accounting::incomeStatement($ledger, '2026-01-01', '2026-12-31')->netIncome();
foreach (Accounting::statement($ledger->account('1100'), '2026-11-01', '2026-11-30') as $line) { /* ... */ }

// Gapless numbers for your own documents (inside the saving transaction)
$seq = Accounting::nextNumber($ledger, 'INV', '2026');
```

Amounts are **integers in minor units** (cents for USD, rials for IRR). `debit()` and `credit()` take positive amounts. Lines are stored signed: debit positive, credit negative.

Run posting transactions under **READ COMMITTED** (the PostgreSQL default). Retry the whole transaction on `DeadlockException`, or on a `UniqueConstraintViolationException` raised under REPEATABLE READ. See ARCHITECTURE.md.

### Closing periods and years

```php
// Create period rows ahead of time, from a monthly scheduled job (avoids lock contention).
Accounting::preparePeriods($ledger, now(), now()->addMonths(2));

// Month end: soft close. Only adjusting entries post now; reopenPeriod() undoes it.
Accounting::softClosePeriod($ledger, '2026-11', auth()->user());
Accounting::post($ledger, EntryDraft::forRef('accrual', 'nov-rent', 'accrue', '2026-11-30', 'Accrued rent')
    ->debit('5000', 90_000)->credit('2100', 90_000)
    ->asAdjustingEntry());                       // authorize who may do this

// Year end: move revenue and expenses into retained earnings (re-runnable).
Accounting::postYearEndClose($ledger, '2026', retainedEarnings: '3900', actor: auth()->user());

// When final (e.g. after the audit): hard close, irreversible.
Accounting::hardClosePeriod($ledger, '2026-11', auth()->user());
```

Years close in order (`postYearEndClose` refuses a year whose predecessor is unclosed), and a year-end close is never reversed: post the adjustment and run `postYearEndClose` again.

### Several currencies

Every line records **two numbers**:

- `amount`: how much of the line's own currency it moves, e.g. 100 USDT;
- `base_amount`: the line's effect on the books in the ledger's base currency. Usually what `amount` was worth when posted, e.g. $100.00. On revaluation, exchange-result and rounding lines, `amount` is 0 and `base_amount` is the adjustment.

The USDT stays USDT. `balance($wallet, currency: 'USDT')` returns exactly the USDT held, whatever the rate does. `balance($wallet)` without a currency returns what it is worth in the books. The base amount exists because double entry, P&L, the balance sheet and tax all need one measuring currency (see BEST_PRACTICES 4.5).

```php
// config/accounting.php:
//   'exchange' => ['trading_account' => '7900'],   // a revenue-type "Exchange gains and losses" account
Accounting::defineCurrency('USDT', 6);
Accounting::seedChart($ledger, [
    ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
    ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT',
     'requires_party' => true, 'revaluable' => true],
    ['code' => '1250', 'name' => 'USDT receivables', 'type' => 'asset', 'fixed_currency' => 'USDT', 'requires_party' => true],
    ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
]);

// You convert (with the rate source you trust) and post both numbers.
Accounting::post($ledger, EntryDraft::for($deposit, 'deposit', $deposit->date, 'USDT deposit')
    ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)          // 100 USDT, worth $100.00
    ->credit('2150', 100_000000, $user, currency: 'USDT', baseAmount: 10_000));

// An exchange: the trading lines are added for you.
Accounting::post($ledger, EntryDraft::for($swap, 'convert', $swap->date, 'Buy USDT')
    ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
    ->credit('1100', 10_000));

// A realized difference at settlement is explicit. Invoiced 100 USDT at $100, paid when worth $110:
Accounting::post($ledger, EntryDraft::for($payment, 'payment', $payment->date, 'USDT payment')
    ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 11_000)
    ->credit('1250', 100_000000, $customer, currency: 'USDT', baseAmount: 10_000)
    ->exchangeGain('USDT', 1_000));

// Period end: re-measure revaluable balances (your rate, your rounding).
Accounting::revalue($ledger, '2026-11-30', fn (Account $account, string $currency, int $amount): int
    => $rates->toUsdCents($currency, $amount, '2026-11-30'));

Accounting::balance($ledger->account('2150'), party: $user, currency: 'USDT');   // USDT owed to the user
Accounting::balance($ledger->account('7900'));                                     // exchange result in USD
```

Every entry balances in the base currency and in each currency on its own. Your lines must balance in base amounts (conversion rounding of 1 per foreign line is absorbed onto the trading account), so a mistyped base amount is refused rather than booked as exchange profit.

### Errors

Every refusal extends `Jd1378\Accounting\Exceptions\AccountingException`:

| Exception | When |
|---|---|
| `InvalidEntry` | Unbalanced (in base amounts or in a currency), fewer than 2 lines, unknown/group/archived account, wrong currency for the account, undefined currency, foreign line without its base amount, missing party on a control account, amount over the cap, date too far ahead |
| `PeriodClosed` | Date inside or behind a hard-closed period (or a soft-closed one, unless an adjusting entry), or before the books start |
| `PeriodNotClosable` | Period not ended yet, an earlier period still open, or reopening behind a hard close |
| `IdempotencyConflict` | Same source and purpose already posted with different lines |
| `CannotReverse` | Reversing a reversal or a year-end close, no reason given, already reversed, or a hand-built "reversal" that does not mirror its original |
| `ImmutableRecord` | Updating or deleting an entry, line or hard-closed period; changing an account's identity, a currency's scale, or a used ledger's base currency, timezone or start date |

On PostgreSQL, a write that bypasses the package and breaks a rule fails with a `QueryException`. The deferred balance check fails at COMMIT, which Laravel raises as a bare `PDOException`.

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
