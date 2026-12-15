# laravel-accounting

A double-entry accounting core for Laravel. It is designed so that the books cannot silently go wrong:

- **One way to write**: each line says an account goes **up** or **down**. The ledger knows each account's type, decides debit or credit, and refuses an entry that does not balance, showing you the journal it would have made.
- **Balanced rows**: entries are stored as transfers, each moving one positive amount from one account to another, so every stored row balances by construction (TigerBeetle's model, with an entry header). Row CHECKs (PostgreSQL, MySQL) and composite foreign keys (every database) enforce it; on SQLite the invariant checker covers the transfer CHECKs. PostgreSQL triggers add completeness at commit, append-only and account rules.
- **Idempotent posting**: one entry per `(source document, purpose)`. A retry returns the existing entry; a conflicting replay is refused.
- **Soft and hard period close**: a soft close lets only adjusting entries in and can be reopened. A hard close is final and stores a certificate. A lock protocol keeps postings and closes from racing, and nothing can be dated behind the last close.
- **Several currencies, integers only**: each row records how much of its currency it moves and what that is worth in the ledger's base currency. Exchanges go through an exchange account automatically. Your code converts; the ledger never sees a decimal or a rate.
- **Balances that never go negative** (user wallets) without a stored balance, and **withdrawal holds**.
- **Period-end operations**: revaluation, and the year-end close into retained earnings. Both can be re-run safely.
- **Reports and checks**: derived balances (rolled forward from closed periods), trial balance, income statement, statements with counter-accounts, and an invariant checker (`php artisan accounting:verify`).
- **Gapless numbering**, **pluggable fiscal calendars** (Gregorian with any fiscal-year start, or Jalali) and an exact **allocation** helper.

Read [docs/BEST_PRACTICES.md](docs/BEST_PRACTICES.md) for the reasoning behind every rule, and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for how the package implements them.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- **PostgreSQL** for the full guarantees. On MySQL 8.0.16+ and MariaDB the row CHECKs and composite foreign keys apply but the triggers are not installed; on SQLite the composite foreign keys apply (keep the connection's `foreign_key_constraints` on: a posting refuses one without it), and the application guards and invariant checker cover the rest (see ARCHITECTURE.md, "Driver support"). Only PostgreSQL and SQLite are tested.
- `ext-intl` for `JalaliMonthlyCalendar`

## Install

```bash
composer require jd1378/laravel-accounting
php artisan vendor:publish --tag=accounting-config      # optional
php artisan migrate
```

To customize the migrations, set `run_migrations` to `false` and publish them with `--tag=accounting-migrations`. The accounting connection must have no table prefix: the migrations refuse one (the view, CHECKs and triggers name the tables in raw SQL). Outside tests (`APP_ENV=testing`), rolling these migrations back is refused while any ledger exists, so `migrate:rollback` cannot erase the books: purge each ledger with `Accounting::purgeLedger()` first. `migrate:fresh` and `db:wipe` drop the tables without running any rollback, so nothing in the package stops them: call `DB::prohibitDestructiveCommands()` in production and keep `DROP` away from the application's database role (see ARCHITECTURE.md, Database roles).

## Use

```php
use Jd1378\Accounting\Allocation;
use Jd1378\Accounting\Facades\Accounting;
use Jd1378\Accounting\Posting\EntryDraft;

// Currencies: code + decimals of the minor unit amounts are stored in (at most 8).
Accounting::defineCurrency('USD', 2);

// One ledger per set of books (tenant, company...). Its base currency is the
// one it balances and reports in; its start date (required) is the first day
// an entry may be dated, usually the opening balances' date.
$ledger = Accounting::createLedger('Acme Ltd', 'USD', '2026-01-01', 'America/Toronto', owner: $team);

Accounting::seedChart($ledger, [
    ['code' => '1000', 'name' => 'Assets',            'type' => 'asset', 'postable' => false],
    ['code' => '1100', 'name' => 'Bank',              'type' => 'asset', 'parent' => '1000'],
    ['code' => '1200', 'name' => 'Receivables',       'type' => 'asset', 'parent' => '1000', 'parties' => 'required'],
    ['code' => '2100', 'name' => 'Accrued expenses',  'type' => 'liability'],
    ['code' => '2300', 'name' => 'Sales tax payable', 'type' => 'liability'],
    ['code' => '3900', 'name' => 'Retained earnings', 'type' => 'equity'],
    ['code' => '4000', 'name' => 'Sales',             'type' => 'revenue'],
    ['code' => '4100', 'name' => 'Sales returns',     'type' => 'revenue', 'contra' => true],
    ['code' => '5000', 'name' => 'Rent',              'type' => 'expense'],
]);

// Post inside the transaction that saves the document.
DB::transaction(function () use ($ledger, $invoice) {
    $invoice->save();

    Accounting::post($ledger,
        EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
            ->increase('1200', $invoice->total, party: $invoice->customer)   // the customer owes more
            ->increase('4000', $invoice->net)                                // sales up
            ->increase('2300', $invoice->tax)                                // tax owed up
            ->by(auth()->user()));
});

// A payment is its own document: its entry's source is the Payment, not the
// Invoice it pays (an invoice can be paid more than once). Dated in the ledger's timezone.
Accounting::post($ledger, EntryDraft::for($payment, 'receive', $ledger->today(), "Payment for {$invoice->number}")
    ->increase('1100', $payment->amount)
    ->decrease('1200', $payment->amount, party: $invoice->customer));

// Not sure which way a line goes? Preview the journal without writing.
Accounting::preview($ledger, $draft)->journal();   // ['Dr 1200 11000 USD (base 11000) [customer:7]', 'Cr 4000 ...']

// Correct a mistake (never edit): the exact mirror, dated on the original's
// date while its period is open, else today. The original keeps its key:
// post the corrected entry under another purpose (e.g. 'issue-2').
Accounting::reverse($entry, 'Wrong customer', auth()->user());

// Read
Accounting::balance($ledger->account('1200'));                          // Balance {currency, amount, baseAmount}
Accounting::balance($ledger->account('1200'), '2026-11-30', $customer)->amount;   // one customer, as of a date
Accounting::baseBalance($ledger->account('1100'));                      // int, in the base currency
Accounting::trialBalance($ledger)->isBalanced();
Accounting::incomeStatement($ledger, '2026-01-01', '2026-12-31')->netIncome();
foreach (Accounting::statement($ledger->account('1100'), '2026-11-01', '2026-11-30') as $line) {
    // one line per entry: $line->date, ->description, ->counterAccounts, ->debit, ->credit, ->balance
}

// Gapless numbers for your own documents (inside the saving transaction)
$seq = Accounting::nextNumber($ledger, 'INV', '2026');

// Split exactly: the parts always add up (largest remainder).
Allocation::split(1_000, [3, 3, 3]);   // [334, 333, 333]
```

Amounts are **positive integers in minor units** (cents for USD, rials for IRR); `increase()` and `decrease()` give them their direction. "Up" means what it says for every account type: an asset you have more of, a liability you owe more of, revenue you earned more of. A contra account (`'contra' => true`, e.g. sales returns or accumulated depreciation) goes up on the opposite side of its type. Amount parameters are PHP `int`s: in a file without `declare(strict_types=1)`, PHP silently truncates a float such as `1.9` to `1`, so declare strict types in your posting code (a float then throws `TypeError`) and convert form input to integers yourself.

There is no `debit()` / `credit()`: one way to write leaves one way to be wrong, and an unbalanced entry is refused with its journal in the message. An account cannot go both up and down in one entry for the same currency and party (net it into one line); moving money between two parties of one account is fine.

The source is the document that causes the entry, and the purpose tells apart the entries that one document causes (`issue`, `cogs`). An event that can happen more than once (a payment, an instalment, a payment made again after the first bounced and was reversed) needs a document of its own: under one `(source, purpose)` a second post with the same lines is a replay that writes nothing, and a key stays taken after its entry is reversed.

`post()` returns the entry with `wasRecentlyCreated` true when it was just written and false for a replay. A replay keeps what the first post recorded (date, description, memos, meta and actor are not part of the comparison), and returns the entry even if it was reversed since: check `$entry->reversal()->exists()` where that matters. An entry is atomic on its own; when it belongs to a document, post it inside the transaction that saves the document.

Source, party and actor types are stored as morph class strings. Set up your morph map (`Relation::enforceMorphMap()`) before the first posting and never change an alias afterwards: a changed alias is a different idempotency key (a retry would post twice) and a different party. `preview()` checks the draft, its accounts and `max_line_amount`: the period, `never_negative` balances and an existing entry under the same key are checked by `post()`.

A `DateTimeInterface` date counts by its own wall date, in its own timezone: convert it to the ledger's timezone first (or pass a `Y-m-d` string). Near midnight this decides the period, and on the first or last day of a year the fiscal year. A sale at 01:00 on 1 Farvardin in Tehran is still 29 Esfand in UTC, so a UTC timestamp would book it in the previous year:

```php
$ledger = Accounting::createLedger('Shop', 'IRR', '2026-03-21', 'Asia/Tehran');
$date = $order->paid_at->setTimezone($ledger->timezone);   // not the UTC instant
```

For today in the ledger's timezone, pass `$ledger->today()`.

Run posting transactions under **READ COMMITTED** (the PostgreSQL default). Retry the whole transaction on `DeadlockException` (also a serialization failure under REPEATABLE READ, for example a posting whose snapshot predates a close of any period, a revaluation or a year-end close, or two transactions that each post several entries touching the same `never_negative` balances in opposite order), or on a `UniqueConstraintViolationException` raised under REPEATABLE READ. Soft close, reopen, hard close, revaluation, the year-end close, ending a hold, reversing a revaluation, creating a period row, changing an account's posting rules and changing a ledger's base currency, timezone or start date refuse to run under any other level (so a REPEATABLE READ posting needs its period created beforehand, see `preparePeriods()`). **On MySQL and MariaDB**, which default to REPEATABLE READ, set the accounting connection to READ COMMITTED (`'isolation_level' => 'READ COMMITTED'` in its `config/database.php` entry); every posting and close refuses to run otherwise, because there a stale snapshot (a period closed meanwhile, a balance spent meanwhile) would pass silently. The check reads the session's level, which a one-shot `SET TRANSACTION ISOLATION LEVEL ...` (without `SESSION`) may leave unchanged: set the level on the connection, never for one transaction. See ARCHITECTURE.md.

### Testing your application

The ledger tables are append-only and, on PostgreSQL, refuse `TRUNCATE` (the gapless counters too). Reset them between tests with `RefreshDatabase` (transactions) or `DatabaseMigrations`, not `DatabaseTruncation`. To erase one ledger on purpose, use `Accounting::purgeLedger()`.

### Closing periods and years

```php
// Create period rows ahead of time, from a monthly scheduled job (avoids lock contention).
Accounting::preparePeriods($ledger, now(), now()->addMonths(2));

// Month end: soft close. Only adjusting entries post now; reopenPeriod() undoes it.
Accounting::softClosePeriod($ledger, '2026-11', auth()->user());
Accounting::post($ledger, EntryDraft::forRef('accrual', 'nov-rent', 'accrue', '2026-11-30', 'Accrued rent')
    ->increase('5000', 90_000)->increase('2100', 90_000)
    ->asAdjustingEntry());                       // authorize who may do this

// Year end: move revenue and expenses into retained earnings (re-runnable).
Accounting::postYearEndClose($ledger, '2026', retainedEarnings: '3900', actor: auth()->user());

// When final (e.g. after the audit): hard close, irreversible.
Accounting::hardClosePeriod($ledger, '2026-11', auth()->user());
```

A year closes only after it ends, years close in order (`postYearEndClose` refuses a year while an earlier one is unclosed), and a year-end close is never reversed: post the adjustment and run `postYearEndClose` again. No period that ends on or after a fiscal year's end is hard-closed before that year's year-end close (the closing entry is dated on the year's last day), whatever order periods close in. Periods close in order too: a month nobody posted in still has to be closed before a later one, and a period before the books start is never closed. Reversing an adjusting entry posts an adjusting entry, dated inside the soft-closed period when it is the original's, so gate `reverse()` of adjustments with the same permission as `asAdjustingEntry()`. Closes, reopens, reversals and revaluations record an actor only when you pass one: pass it for every human action.

The close sweeps revenue and expense accounts only. Dividends declared and owner drawings are not swept: debit them straight to retained earnings (or to a capital account), or keep them on an equity sub-account and close it into retained earnings with your own entry dated on or before the year's last day. The close moves each balance's base value per currency; a base-currency row's units are its value, so they move with it. Read retained earnings, and any revenue or expense account after a close, with `baseBalance()`: `balance()` of one currency there is not a result.

### Several currencies

Every row records **two numbers**:

- `amount`: how much of the row's own currency it moves, e.g. 100 USDT;
- `base_amount`: its effect on the books in the ledger's base currency. Usually what `amount` was worth when posted, e.g. $100.00. On revaluation, exchange-result and rounding rows, `amount` is 0 and `base_amount` is the adjustment. Within one entry, lines of one currency at different rates can also be stored as a row that moves units at base 0 plus a `normal` row with `amount` 0 (the pairing carries no meaning; each line's totals are exact).

The USDT stays USDT. `balance($wallet)->amount` is exactly the USDT held, whatever the rate does; `->baseAmount` is what it is carried at in the books. The base amount exists because double entry, P&L, the balance sheet and tax all need one measuring currency (see BEST_PRACTICES 4.5).

```php
// config/accounting.php:
//   'exchange' => ['account' => '7900'],   // a revenue-type "Exchange gains and losses" account
Accounting::defineCurrency('USDT', 6);
Accounting::defineCurrency('EUR', 2);
Accounting::seedChart($ledger, [
    // Revalued through P&L: right for a broker-trader or a fair-value policy, not for crypto held at cost (see below).
    ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
    ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT',
     'parties' => 'required', 'revaluable' => true, 'never_negative' => true],
    ['code' => '2160', 'name' => 'USDT withdrawals pending', 'type' => 'liability', 'fixed_currency' => 'USDT',
     'parties' => 'required', 'revaluable' => true, 'never_negative' => true],
    ['code' => '1110', 'name' => 'EUR bank', 'type' => 'asset', 'fixed_currency' => 'EUR', 'revaluable' => true],
    ['code' => '1260', 'name' => 'EUR receivables', 'type' => 'asset', 'fixed_currency' => 'EUR',
     'parties' => 'required', 'revaluable' => true],
    ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
]);

// You convert (with the rate source you trust) and post both numbers.
Accounting::post($ledger, EntryDraft::for($deposit, 'deposit', $deposit->date, 'USDT deposit')
    ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)          // 100 USDT, worth $100.00
    ->increase('2150', 100_000000, $user, currency: 'USDT', baseAmount: 10_000));

// An exchange: the exchange-account rows are added for you.
Accounting::post($ledger, EntryDraft::for($swap, 'convert', $swap->date, 'Buy USDT')
    ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
    ->decrease('1100', 10_000));

// A realized exchange difference at settlement is explicit. Invoiced 100 EUR at $110 (not revalued since),
// paid when worth $112: the receivable leaves at its carrying value, the difference is the result.
Accounting::post($ledger, EntryDraft::for($payment, 'payment', $payment->date, 'EUR payment')
    ->increase('1110', 100_00, currency: 'EUR', baseAmount: 11_200)
    ->decrease('1260', 100_00, $customer, currency: 'EUR', baseAmount: 11_000)
    ->exchangeGain('EUR', 200));

// The same for a sale of currency: 100 EUR carried at $110, sold for $112.
Accounting::post($ledger, EntryDraft::for($sale, 'convert', $sale->date, 'Sell EUR')
    ->decrease('1110', 100_00, currency: 'EUR', baseAmount: 11_000)   // its carrying value
    ->increase('1100', 11_200)
    ->exchangeGain('EUR', 200));

// Period end, on or after the date (a later date's rate is not known yet): re-measure revaluable
// balances (your rate, your rounding). $amount is signed debit-positive (negative for a liability
// such as 2150) and the result keeps its sign: a linear conversion does, a magnitude is refused.
// A balance with neither units nor base value (an ended hold) is not passed to the callback.
Accounting::revalue($ledger, '2026-11-30', fn (Account $account, string $currency, int $amount): int
    => $rates->toUsdCents($currency, $amount, '2026-11-30'));

Accounting::balance($ledger->account('2150'), party: $user)->amount;   // USDT owed to the user
Accounting::baseBalance($ledger->account('7900'));                     // exchange result in USD since the last year-end close (see below for crypto)
```

Every entry balances in the base currency and in each currency on its own. Your lines must balance in base amounts (conversion rounding of up to 1 per foreign line that moves units, pooled over the entry, exchanges included, is absorbed onto the exchange account; an exchange result earns no tolerance and must be carried exactly, and when one is declared in a currency whose units the entry also exchanges, the whole entry must balance exactly), so a mistyped base amount beyond that tolerance is refused rather than booked as exchange profit. The ledger cannot tell a typo within the tolerance from rounding. Units unbalanced in two currencies whose base amounts balance are an exchange at the rate those amounts state: check `preview()` when that is not what you meant. The exchange account is never written directly. Only asset and liability accounts can be `revaluable`: mark every monetary item in a real currency (cash, bank, receivables, payables, user balances, pending withdrawals). A revaluation books every difference in profit or loss, so mark a crypto holding revaluable only where it is measured at fair value through profit or loss (a broker-trader, US GAAP ASC 350-60, a financial asset at fair value); a crypto holding at cost (usually IAS 38) is not revaluable. See BEST_PRACTICES 4.5.

A line that takes a holding out (a sale, a payment, a settled receivable) carries the **carrying value** it removes, not today's value: `balance($account)->baseAmount` for all of it, or its share under your cost formula for part of it. Today's value goes on the other side, and the difference on `exchangeGain()` / `exchangeLoss()`. Otherwise the gain stays on the balance sheet: on a revaluable account until the next revaluation, on any other for good (`accounting:verify` reports a non-revaluable foreign balance left with no units but a base value).

That difference is an exchange difference (IAS 21) only for a monetary item in a real currency. A gain or loss on disposing of a non-currency holding (crypto at cost under IAS 38, crypto at fair value, inventory) is not one (IAS 38.113, ASC 350-60): book it on its own base-currency revenue or expense line instead of `exchangeGain()` / `exchangeLoss()`. Selling 1 BTC carried at $60,000 (on `1160`) for $70,000, with a revenue account `7910` for disposal gains: `->decrease('1160', 100_000000, currency: 'BTC', baseAmount: 6_000_000)->increase('1100', 7_000_000)->increase('7910', 1_000_000)`. The entry is then an exchange at the carrying value, and its exchange rows net to zero in base. That works while the holding's units are exchanged for base currency. Where the entry would move the same crypto in and out (paying a BTC-denominated payable carried at $65,000 with 1 BTC carried at $60,000), its units net to zero, and a base gap with no units can only be declared with `exchangeGain()`; book it in two entries through a base-currency clearing account `1190` instead: `->decrease('2170', 100_000000, currency: 'BTC', baseAmount: 6_500_000)->decrease('1190', 6_500_000)`, then `->decrease('1160', 100_000000, currency: 'BTC', baseAmount: 6_000_000)->increase('1190', 6_500_000)->increase('7910', 500_000)`. An impairment of a holding at cost (IAS 36) moves no units either: post it in the base currency to an accumulated impairment account, a contra asset next to the holding (`->increase('6900', 1_000_000)->increase('1169', 1_000_000)` with `1169` contra), which keeps the cost and the impairment apart as IAS 38.118(c) discloses them. The holding's carrying value is then its own base balance less its share of that contra balance: relieve both on disposal.

The exchange account still takes what the package books there by design: a revaluation of a fair-valued crypto holding and the carrying-value difference `Holds::settle()` declares on a crypto hold. Its base balance per currency is not a result and does not separate them: an exchange puts each leg's gross base value on that currency's row (buying 1 BTC for $60,000 books a BTC row and a USD row of $60,000 each, with opposite signs), and only the sum of one entry's rows across currencies is a result. For an IAS 21.52(a) disclosure, start from the exchange account's rows of the period, leaving out the year-end close's `closing` rows (as `incomeStatement()` does). Take out the `revaluation` rows of crypto currencies (a revaluation row carries the revalued currency and no units, so its currency is its cause) and, for every other entry that moves a crypto currency, the base sum of that entry's rows on the exchange account (that entry's crypto result, zero for an exchange at carrying value). What remains is the exchange difference. This holds only while no entry that moves crypto also carries a real-currency result, since the recipe takes that result out with the crypto: settle a crypto hold in its own entry, apart from real-currency exchanges, and settle a foreign-currency item paid in crypto in two entries through a base-currency clearing account (the EUR receivable out at its carrying value against the clearing account at today's value, with its `exchangeGain()` / `exchangeLoss()` in EUR; then the crypto in against the clearing account).

### Wallets: never negative, and withdrawal holds

An account with `'never_negative' => true` refuses an ordinary posting that would take any of its balances (per currency and party) below zero, on the posting's date or on any later date, with `InsufficientBalance`: a future-dated deposit does not fund a withdrawal today, and a backdated withdrawal cannot overdraw the days after it. Two concurrent withdrawals from one user's balance wait for each other; withdrawals of different users do not wait on each other's balance (with gapless numbering on, every posting of a ledger-year still serializes on the entry counter). No balance is stored: a small lock row per (account, currency, party) serializes the check.

A **reversal may go below zero**: a deposit charged back after the user spent it really did leave them owing. The books say so, and `accounting:verify` lists every such balance that is below zero today or on a later date.

```php
$holds = Accounting::holds($ledger);

// Requested: move the amount aside (refused beyond what the user has, as `from` is never_negative),
// at what those 70 USDT carry on the user's balance.
$holds->place($withdrawal, from: '2150', heldIn: '2160', amount: 70_000000,
    party: $user, currency: 'USDT', baseAmount: 7_000);

$holds->settle($withdrawal, paidFrom: '1150', actor: $approver,   // sent: out of pending and out of the wallet,
    paidBaseAmount: 6_650);                                         // at the wallet's carrying value of those 70 USDT
// or
$holds->release($withdrawal, actor: $approver);                    // cancelled: back to the user's balance

$holds->status($withdrawal);                     // 'held', 'ended' or null
```

Settle and release share one idempotency key, so a hold ends exactly once, even when two requests race. Retrying the same outcome returns the same entry. **A hold's entries are never reversed** (`CannotReverse`): undoing a placement or reopening an ended hold would have to account for every revaluation and backdated row since, and each such rule was a source of wrong books. Cancel a hold with `release()`. A payout that failed after `settle()` (the chain transaction never confirmed) is an event of its own: post it as an ordinary entry that puts the units back into the paying account and onto the user's balance, at the values the settle took them out at, and place a new hold on a new document to try again. Retrying `place()` while the hold stands returns the placement; once the hold has ended, `place()` on that document is refused (a document holds money once). The purposes `hold` and `hold_end` belong to holds: a draft that uses them is refused. `place()`, `settle()` and `release()` take an optional `actor` (who requested or approved it), stored on the entry like `->by()`.

`place()` writes `baseAmount` on both sides, so give the carrying value the held units have on `from`, like any line that takes a holding out (above): `balance()->baseAmount` of the user's balance when the whole of it is held, else its share under your cost formula, not today's value. On the held account the party is the held document (`$withdrawal`), not the user: every hold is a balance of its own, which a revaluation re-measures on its own, and settle and release take that balance out whole, at whatever value the revaluations left it. So the held account needs parties (`'parties' => 'required'` or `'optional'`), the held document must fit a party (a key of at most 64 characters, a morph type without `:`), and how much one user has pending is the sum of their open withdrawals, not a party balance of the held account. Post nothing else under a held document on the held account: an outcome is refused when the hold's balance there is not exactly its units, in the base currency too, or holds anything in another currency. The outcome reads the hold's balance without locking the held account, so a posting under the document that commits while an outcome is in flight can slip past that check. Prevent it in the application: post under a held document only through `Holds`, and if you must post something else under it (a fee, a correction), lock the document row (`Withdrawal::query()->lockForUpdate()->find($id)`) in the same transaction as that posting and as every `settle()` / `release()` of it, so the two run one after the other. Run a period's revaluation before ending holds in the next period, or reverse the run on the next day: a run dated before an outcome that was already written measures the hold as still open and leaves its re-measurement on the document with no units (and the outcome's exchange result measured against the older value) until that reversal or the next run clears it. A release gives the hold's value back to `from`, under the user. For a foreign-currency hold, `settle()` takes `paidBaseAmount`: what the paid units carry on the paying account under your cost formula. The asset leaves at that value and the difference to the hold's carrying value is posted as an exchange gain or loss in the same entry. Without it the asset leaves at the hold's carrying value, which misstates an asset carried at another value (for good on one that is not revaluable).

### Errors

Every refusal of an entry or operation extends `Jd1378\Accounting\Exceptions\AccountingException`. Malformed arguments are programming errors and throw `InvalidArgumentException` instead (a non-positive amount, a date that is not a real Y-m-d day, a date range that starts after it ends, an unsaved model, a group account given to `balance()`, `baseBalance()` or `statement()` (reports do not roll up into it), a key, code or name longer than its column, text that is not UTF-8 (a reversal reason included), a currency code on a draft that is not 2 to 10 upper-case letters or digits, meta that cannot be stored as JSON, a reserved source type or purpose, a series containing `-` (or an entry series too long for a 32-character number), an unknown timezone, account type or parties rule, a code listed twice in one chart, purging a ledger that no longer exists); `Ledger::account()` throws `ModelNotFoundException` for an unknown code. Running under the wrong isolation level (see above), posting on SQLite without `foreign_key_constraints`, or allocating a number outside a transaction is a configuration error and throws `LogicException`. A read whose sum does not fit 64 bits throws `OverflowException`.

| Exception | When |
|---|---|
| `InvalidEntry` | Unbalanced (in base amounts or in a currency), fewer than 2 lines, unknown/group/archived account, an account up and down in one entry, a line on the exchange account, wrong currency for the account, undefined currency, foreign line without its base amount, missing or stray party, a line's base amount over `max_line_amount`, an Account model of another ledger, an exchange result the entry's base amounts do not carry exactly, an exchange account that is not a usable revenue or expense account, date too far ahead, a sum past 64 bits, a fiscal year closed before it ends, a revaluation dated after today, a revaluation callback result whose sign differs from the units' (or a value for no units), a fiscal year's first entry whose series counter already numbered documents, a revaluation dated before a later one that stands (a revaluation stands from its date until its reversal's date, so one reversed on a later date stood in between) or before a later reversal of an earlier one, settling a base-currency hold with another `paidBaseAmount`, `place()` on a document whose hold has ended, a held account that takes no party, a held document whose key is longer than 64 characters or whose morph type contains `:`, ending a hold whose balance under its document is not exactly its units (or that holds another currency there), ending a hold whose party's morph alias no longer names a model |
| `InsufficientBalance` | An ordinary posting would take a `never_negative` balance below zero on its date or a later one |
| `PeriodClosed` | Date inside or behind a hard-closed period (or a soft-closed one, unless an adjusting entry), or before the books start |
| `PeriodNotClosable` | Period not ended yet, an earlier period still open, before the books start, soft-closing a hard-closed period, hard-closing a period that ends on or after a fiscal year's end before that year's year-end close, or reopening behind a hard close |
| `IdempotencyConflict` | Same source and purpose already posted with different lines |
| `CannotReverse` | Reversing a reversal or a year-end close, no reason given, a reason too long, an explicit date before the original's, any entry of a hold (placement, settle or release), or a revaluation under a later one that stands on or after the reversal's date. Reversing twice returns the first reversal; an explicit date other than its date is refused |
| `ImmutableRecord` | Creating, updating or deleting an entry, transfer or certificate row through Eloquent (the package writes them; post through `post()`); changing a period's ledger, key, fiscal year or bounds; deleting an account (archive it); updating a hard-closed period or deleting one that is not open or has a soft close or reopen on record; changing an account's identity or posting rules once used, or making a parent with children postable; a currency's decimals, or a used ledger's base currency, timezone or start date |

Exception messages are for your logs and developers, not for end users: they name entries, source documents, parties, account codes and amounts (an unbalanced entry carries its whole journal). Map the exception classes to your own user-facing text.

A write that bypasses the package and breaks a row rule fails with a `QueryException` on any database with CHECK constraints. On PostgreSQL the deferred completeness check fails at COMMIT, which Laravel raises as a bare `PDOException`.

### Fiscal calendar

```php
// config/accounting.php
'calendar' => \Jd1378\Accounting\Periods\MonthlyCalendar::class,
'fiscal_year_start_month' => 7,   // FY "2026" = 2026-07 .. 2027-06

// or Persian months, keys like "1405-01"
'calendar' => \Jd1378\Accounting\Periods\JalaliMonthlyCalendar::class,
'fiscal_year_start_month' => 1,   // FY "1405" from 1 Farvardin; 7 makes FY "1405" = 1405-07 .. 1406-06
```

A fiscal year is named after the year it starts in. `JalaliMonthlyCalendar` takes its dates from ICU (`ext-intl`); the tests compare it with the official (astronomical) calendar for 1300 to 1500, so run them on the server's PHP build. Ledger dates and the database stay Gregorian.

Pick the calendar before the first posting and never change it: period rows store the bounds it computed.

### Invariants

```bash
php artisan accounting:verify            # all ledgers; exit code 1 on any breach
php artisan accounting:verify --ledger=01J...
```

Schedule it daily, once the first ledger exists. An unknown `--ledger` id fails the run, and so does a connection with no ledger at all or an empty `accounting.invariants` list (nothing was checked: an empty or wrong database, or no check, must not pass). A check lists at most 1000 entries, transfers or balances of one kind and then says the list was cut (checks of period rows report each period). Add domain checks (for example "the receivables balance per customer equals that customer's open invoices") by implementing `Jd1378\Accounting\Invariants\Invariant` and adding the class to `accounting.invariants`. A published config replaces the package's list as a whole, so keep the built-in checks in it: a check left out never runs.

## Develop

```bash
composer install
vendor/bin/phpunit                                    # SQLite, application guards
ACCOUNTING_TEST_DB=pgsql PGHOST=127.0.0.1 PGPORT=5432 \
  PGUSER=postgres PGDATABASE=accounting_test vendor/bin/phpunit   # + database guards, lock races
```

Every PostgreSQL test runs `migrate:fresh`, which drops every table: the suite refuses a database whose name does not contain `test`.

CI (`.github/workflows/ci.yml`) runs the suite on SQLite with PHP 8.2 and the lowest allowed dependencies, on PHP 8.3 and 8.4 with the highest, and on PostgreSQL 17, where the database guard tests run. Its actions are pinned to commit hashes; bump them on purpose.
