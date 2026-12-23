# laravel-accounting

A double-entry accounting core for Laravel. It is designed to make the common ways books go wrong impossible, or loud:

- **One way to write**: each line says an account goes **up** or **down**. The ledger knows each account's type, decides debit or credit, and refuses an entry that does not balance, showing you the journal it would have made.
- **Balanced rows**: entries are stored as transfers, each moving one positive amount from one account to another, so every stored row balances by construction (TigerBeetle's model, with an entry header). Row CHECKs (PostgreSQL, MySQL) and composite foreign keys (every database) enforce it; on SQLite the invariant checker covers the transfer CHECKs. PostgreSQL triggers add completeness at commit, append-only and account rules.
- **Idempotent posting**: one entry per `(source document, purpose)`. A retry returns the existing entry; a conflicting replay is refused.
- **Soft and hard period close**: a soft close lets only adjusting entries in and can be reopened. A hard close is final and stores a certificate. A lock protocol keeps postings and closes from racing, and nothing can be dated behind the last close.
- **Several currencies, integers only**: each row records how much of its currency it moves and what that is worth in the ledger's base currency. Exchanges go through an exchange account automatically. Your code converts; the ledger never sees a decimal or a rate.
- **Balances that never go negative** (user wallets) without a stored balance, and **withdrawal holds**.
- **Period-end operations**: revaluation, and the year-end close into retained earnings. Both can be re-run safely.
- **Reports and checks**: derived balances (rolled forward from closed periods), trial balance, income statement, statements with counter-accounts, and an invariant checker (`php artisan accounting:verify`).
- **Gapless numbering** of entries where the law asks for it (off by default, see "Numbering entries"), **pluggable fiscal calendars** per ledger (Gregorian with any fiscal-year start, or Jalali) and an exact **allocation** helper.

Read [docs/BEST_PRACTICES.md](docs/BEST_PRACTICES.md) for the reasoning behind every rule, and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for how the package implements them.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13. Laravel 11 no longer gets security fixes: current Composer versions refuse a new install of it, so prefer 12 or 13
- **PostgreSQL 14+** for the full guarantees. On SQLite the composite foreign keys apply (keep the connection's `foreign_key_constraints` on: a posting or a currency delete refuses one without it), and the application guards and invariant checker cover the rest. Use SQLite for tests and development, not for real books: it can cut a sum past 64 bits short without an error, and lose track of a transaction it rolled back itself (ARCHITECTURE.md, "Driver support"). MySQL 8.0.17+ (older versions lack the collation the keys use) and MariaDB are **experimental**: the row CHECKs and composite foreign keys apply but the triggers are not installed, and nothing in CI runs on them, not even the migrations (see ARCHITECTURE.md, "Driver support").
- `ext-intl` for `JalaliMonthlyCalendar`

## Install

```bash
composer require jd1378/laravel-accounting
php artisan vendor:publish --tag=accounting-config      # optional
php artisan migrate
```

For production on PostgreSQL, run the migrations as a separate role that owns the tables and give the application role only the grants it needs: ARCHITECTURE.md, "Production database setup", has the recipe. Without it the application role owns the tables and can switch the triggers off.

To customize the migrations, set `run_migrations` to `false` and publish them with `--tag=accounting-migrations`. The accounting connection must have no table prefix: the migrations refuse one (the view, CHECKs and triggers name the tables in raw SQL). Outside tests (`APP_ENV=testing`), rolling these migrations back is refused while any ledger exists, so `migrate:rollback` cannot erase the books: purge each ledger with `Accounting::purgeLedger()` first. `migrate:fresh` and `db:wipe` drop the tables without running any rollback, so nothing in the package stops them: call `DB::prohibitDestructiveCommands()` in production.

## Use

```php
use Jd1378\Accounting\Allocation;
use Jd1378\Accounting\Facades\Accounting;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Sequences\SequenceAllocator;

// Currencies: code + decimals of the minor unit amounts are stored in (at most 8).
Accounting::defineCurrency('USD', 2);

// One ledger per set of books (tenant, company...). Its base currency is the one it balances
// and reports in; its start date is the first day an entry may be dated (usually the opening
// balances' date); its timezone decides what "today" is for it.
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

// Correct a mistake (never edit): the exact mirror, dated on the original's date while its
// period is open, else today. The ledger is named, like for every write: an entry of another
// ledger is refused. The original keeps its key: post the corrected entry under another purpose.
Accounting::reverse($ledger, $entry, 'Wrong customer', auth()->user());

// Read
Accounting::balance($ledger->account('1200'));                          // Balance {currency, amount, baseAmount}
Accounting::balance($ledger->account('1200'), '2026-11-30', $customer)->amount;   // one customer, as of a date
Accounting::balances($ledger->account('1100'));                         // one Balance per currency it holds
Accounting::baseBalance($ledger->account('1100'));                      // int, in the base currency
Accounting::trialBalance($ledger)->isBalanced();
Accounting::incomeStatement($ledger, '2026-01-01', '2026-12-31')->netIncome();
foreach (Accounting::statement($ledger->account('1100'), '2026-11-01', '2026-11-30') as $line) {
    // one line per entry: $line->date, ->description, ->counterAccounts, ->debit, ->credit, ->balance
    // (detailed: true gives one line per line as written, with its memo)
}

// Gapless numbers for your own documents (inside the saving transaction)
$seq = Accounting::nextNumber($ledger, 'INV', '2026');
SequenceAllocator::format('INV', '2026', $seq);   // 'INV-2026-000042'

// Split exactly: the parts always add up (largest remainder).
Allocation::split(1_000, [3, 3, 3]);   // [334, 333, 333]
```

Amounts are **positive integers in minor units** (cents for USD, rials for IRR); `increase()` and `decrease()` give them their direction. "Up" means what it says for every account type: an asset you have more of, a liability you owe more of, revenue you earned more of. A contra account (`'contra' => true`, e.g. sales returns or accumulated depreciation) goes up on the opposite side of its type and reports its balance with that sign. An amount is an `int`: anything else is refused (a numeric string from a form, a bool, a float). A whole float is refused too, because `19.99 * 100` is `1998.9999999999998`. Round it yourself, then cast: `(int) round($price * 100)`.

There is no `debit()` / `credit()`: one way to write leaves one way to be wrong, and an unbalanced entry is refused with its journal in the message. An account cannot go both up and down in one entry for the same currency and party (net it into one line); moving money between two parties of one account is fine.

The source is the document that causes the entry, and the purpose tells apart the entries that one document causes (`issue`, `cogs`). An event that can happen more than once (a payment, an instalment, a monthly fee, a payment made again after the first bounced and was reversed) needs a document of its own, or the occurrence in its purpose (`fee-2026-02`): the date is not part of the key, so under one `(source, purpose)` a second post with the same lines is a replay that writes nothing, and a key stays taken after its entry is reversed.

`post()` returns the entry with `wasRecentlyCreated` true when it was just written and false for a replay. A replay keeps what the first post recorded (date, description, memos, meta and actor are not part of the comparison), and returns the entry even if it was reversed since: check `$entry->reversal()->exists()` where that matters. An entry is atomic on its own; when it belongs to a document, post it inside the transaction that saves the document.

Source, party and actor types are stored as morph class strings. Set up your morph map (`Relation::enforceMorphMap()`) before the first posting and never change an alias afterwards: a changed alias is a different idempotency key (a retry would post twice) and a different party. Nothing checks this for you. `preview()` checks the draft, its accounts and `max_line_amount`: the period, `never_negative` balances and an existing entry under the same key are checked by `post()`.

A `DateTimeInterface` date counts by its own wall date, in its own timezone: convert it to the ledger's timezone first (or pass a `Y-m-d` string). Near midnight this decides the period, and on the first or last day of a year the fiscal year. A sale at 01:00 on 1 Farvardin in Tehran is still 29 Esfand in UTC, so a UTC timestamp would book it in the previous year:

```php
$ledger = Accounting::createLedger('Shop', 'IRR', '2026-03-21', 'Asia/Tehran');
$date = $order->paid_at->setTimezone($ledger->timezone);   // not the UTC instant
```

For today in the ledger's timezone, pass `$ledger->today()`. Models serialize accounting dates (`entry_date`, `starts_on`, `ends_before`) as `Y-m-d`.

### Transactions, isolation and retries

Run posting transactions under **READ COMMITTED** (the PostgreSQL default). Closes, reopens, revaluation, the year-end close, ending a hold, reversing a revaluation, creating a period row and changing an account's posting rules or a ledger's settings refuse to run under any other level, so a REPEATABLE READ posting needs its period created beforehand (`preparePeriods()`). **On MySQL and MariaDB**, which default to REPEATABLE READ, set the accounting connection to READ COMMITTED (`'isolation_level' => 'READ COMMITTED'` in its `config/database.php` entry): every posting refuses to run otherwise, because there a stale snapshot (a period closed meanwhile, a balance spent meanwhile) would pass silently. Set it on the connection, never for one transaction: the check reads the session's level.

Retry the whole transaction on a concurrency failure: a `QueryException` with SQLSTATE `40001` (serialization failure, for example a posting under REPEATABLE READ whose snapshot predates a close) or `40P01` (deadlock, for example two transactions that each post several entries touching the same `never_negative` balances in opposite order), which Laravel raises as `DeadlockException` inside a nested transaction; and a `UniqueConstraintViolationException` raised under REPEATABLE READ. `DB::transaction($callback, attempts: 3)` retries a deadlock for you. It does not retry a serialization failure raised inside a package call (Laravel does not recognize it there), so if you post under REPEATABLE READ, retry around the transaction:

```php
retry(3, fn () => DB::transaction($callback), 100, fn (Throwable $e) => str_contains($e->getMessage(), 'SQLSTATE[40001]'));
```

See ARCHITECTURE.md, "Isolation" and "Idempotency and retries".

### Testing your application

On PostgreSQL the ledger tables are append-only by trigger and refuse `TRUNCATE` (the gapless counters too); elsewhere the models refuse Eloquent writes and the invariant checker reports raw ones. Reset them between tests with `RefreshDatabase` (transactions) or `DatabaseMigrations`, not `DatabaseTruncation`. To erase one ledger on purpose, use `Accounting::purgeLedger()`. The `Accounting` facade can be faked with `Accounting::shouldReceive(...)`.

### Closing periods and years

```php
// Create period rows ahead of time, from a monthly scheduled job (avoids lock contention).
Accounting::preparePeriods($ledger, now(), now()->addMonths(2));

// Month end: soft close. Only adjusting entries post now; reopenPeriod() undoes it.
// Periods close in order: January to October must be closed first.
Accounting::softClosePeriod($ledger, '2026-11', auth()->user());
Accounting::post($ledger, EntryDraft::forRef('accrual', 'nov-rent', 'accrue', '2026-11-30', 'Accrued rent')
    ->increase('5000', 90_000)->increase('2100', 90_000)
    ->asAdjustingEntry());                       // authorize who may do this

// Year end: move revenue and expenses into retained earnings (re-runnable).
Accounting::postYearEndClose($ledger, '2026', retainedEarnings: '3900', actor: auth()->user());

// When final (e.g. after the audit): hard close, irreversible.
Accounting::hardClosePeriod($ledger, '2026-11', auth()->user());
```

Periods close in order: every month since the books start must be closed before a later one, a month nobody posted in included, and a period before the books start is never closed. A books start set years too early can be moved while no period is hard-closed. A year closes only after it ends, years close in order (`postYearEndClose` refuses a year while an earlier one is unclosed), every run of a year closes into the same account, and a year-end close is never reversed: post the adjustment and run `postYearEndClose` again. No period that ends on or after a fiscal year's end is hard-closed before that year's year-end close (the closing entry is dated on the year's last day), whatever order periods close in. Reversing an adjusting entry posts an adjusting entry, dated inside the soft-closed period when it is the original's, so gate `reverse()` of adjustments with the same permission as `asAdjustingEntry()`. Closes, reopens, reversals and revaluations record an actor only when you pass one: pass it for every human action, and log why in your application.

The close sweeps revenue and expense accounts only. Dividends declared and owner drawings are not swept: debit them straight to retained earnings (or to a capital account), or keep them on an equity sub-account and close it into retained earnings with your own entry dated on or before the year's last day. The close moves each balance's base value per currency; a base-currency row's units are its value, so they move with it. Read retained earnings, and any revenue or expense account after a close, with `baseBalance()`: `balance()` of one currency there is not a result.

### Several currencies

Every row records **two numbers**:

- `amount`: how much of the row's own currency it moves, e.g. 100 USDT;
- `base_amount`: its effect on the books in the ledger's base currency. Usually what `amount` was worth when posted, e.g. $100.00. On revaluation, exchange-result and rounding rows, `amount` is 0 and `base_amount` is the adjustment. Within one entry, lines of one currency at different rates can also be stored as a row that moves units at base 0 plus a `normal` row with `amount` 0 (the pairing carries no meaning; each line's totals are exact).

The USDT stays USDT. `balance($wallet)->amount` is exactly the USDT held, whatever the rate does; `->baseAmount` is what it is carried at in the books. The base amount exists because double entry, P&L, the balance sheet and tax all need one measuring currency (see BEST_PRACTICES 4.5). Currencies are one registry per database, and a currency's decimals are permanent once used: the package never formats amounts, so read `Currency::decimals` to display them.

```php
// Mixing currencies needs an exchange account: a revenue-type "Exchange gains and losses" account.
$ledger = Accounting::createLedger('Exchange', 'USD', '2026-01-01', 'UTC', exchangeAccount: '7900');
// (or config/accounting.php: 'exchange' => ['account' => '7900'], the default for new ledgers)
Accounting::defineCurrency('USDT', 6);
Accounting::defineCurrency('EUR', 2);
Accounting::seedChart($ledger, [
    // Revalued through P&L: right for a broker-trader or a fair-value policy, not for crypto held at cost (see below).
    ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
    ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT',
     'parties' => 'required', 'revaluable' => true, 'never_negative' => true],
    ['code' => '2160', 'name' => 'USDT withdrawals pending', 'type' => 'liability', 'fixed_currency' => 'USDT',
     'parties' => 'required', 'revaluable' => true],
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

Every entry balances in the base currency and in each currency on its own. Your lines must balance in base amounts within the conversion rounding the ledger absorbs onto the exchange account, two rules both of which must hold:

- the whole entry: at most 1 per foreign line that moves units, pooled over the entry, exchanges included;
- each currency whose units net to zero: at most 1 per line of that currency that moves units.

An exchange result earns no tolerance and must be carried exactly, and when one is declared in a currency whose units the entry also exchanges, the whole entry must balance exactly. So a mistyped base amount beyond the tolerance is refused rather than booked as exchange profit; the ledger cannot tell a typo within it from rounding. Units unbalanced in two currencies whose base amounts balance are an exchange at the rate those amounts state: check `preview()` when that is not what you meant. The exchange account is never written directly. To spread one base amount over several foreign lines, split it with `Allocation` weighted by their units, once per side, so each side's parts add up exactly:

```php
$bases = Allocation::split(10_000, [70_000000, 30_000000]);   // [7_000, 3_000]: two lines, $100.00 in total
```

`Allocation::split()` keeps the total's sign and can return 0 for a zero weight: pass absolute values to `increase()` / `decrease()` and leave zero parts out.

Only asset and liability accounts can be `revaluable`: mark every monetary item in a real currency (cash, bank, receivables, payables, user balances, pending withdrawals). A revaluation books every difference in profit or loss, so mark a crypto holding revaluable only where it is measured at fair value through profit or loss (a broker-trader, US GAAP ASC 350-60, a financial asset at fair value); a crypto holding at cost (usually IAS 38) is not revaluable. Doing so also means the exchange account's balance is no longer the IAS 21 exchange difference without the extraction in BEST_PRACTICES 4.5.

A line that takes a holding out (a sale, a payment, a settled receivable) carries the **carrying value** it removes, not today's value: `balance($account, currency: 'USDT')->baseAmount` for all of it (pass the currency on an account without a fixed one, or read every currency with `balances()`), or its share under your cost formula for part of it. Today's value goes on the other side, and the difference on `exchangeGain()` / `exchangeLoss()`. Otherwise the gain stays on the balance sheet: on a revaluable account until the next revaluation, on any other for good (`accounting:verify` reports a non-revaluable foreign balance left with no units but a base value).

That difference is an exchange difference (IAS 21) only for a monetary item in a real currency. A gain or loss on disposing of a non-currency holding (crypto at cost under IAS 38, crypto at fair value, inventory) is not one (IAS 38.113, ASC 350-60): book it on its own base-currency revenue or expense line instead of `exchangeGain()` / `exchangeLoss()`. Selling 1 BTC carried at $60,000 (on `1160`) for $70,000, with a revenue account `7910` for disposal gains: `->decrease('1160', 100_000000, currency: 'BTC', baseAmount: 6_000_000)->increase('1100', 7_000_000)->increase('7910', 1_000_000)`. The entry is then an exchange at the carrying value, and its exchange rows net to zero in base. That works while the holding's units are exchanged for base currency. Where the entry would move the same crypto in and out (paying a BTC-denominated payable carried at $65,000 with 1 BTC carried at $60,000), its units net to zero, and a base gap with no units can only be declared with `exchangeGain()`; book it in two entries through a base-currency clearing account `1190` instead: `->decrease('2170', 100_000000, currency: 'BTC', baseAmount: 6_500_000)->decrease('1190', 6_500_000)`, then `->decrease('1160', 100_000000, currency: 'BTC', baseAmount: 6_000_000)->increase('1190', 6_500_000)->increase('7910', 500_000)`. An impairment of a holding at cost (IAS 36) moves no units either: post it in the base currency to an accumulated impairment account, a contra asset next to the holding (`->increase('6900', 1_000_000)->increase('1169', 1_000_000)` with `1169` contra), which keeps the cost and the impairment apart as IAS 38.118(c) discloses them. The holding's carrying value is then its own base balance less its share of that contra balance: relieve both on disposal.

The exchange account's base balance per currency is not a result: an exchange puts each leg's gross base value on that currency's row (buying 1 BTC for $60,000 books a BTC row and a USD row of $60,000 each, with opposite signs), and only the sum of one entry's rows across currencies is a result. It also takes what the package books there by design: a revaluation of a fair-valued crypto holding and the carrying-value difference `Holds::settle()` declares on a crypto hold. For an IAS 21.52(a) disclosure follow BEST_PRACTICES 4.5, "Disclosing the exchange difference", and settle a crypto hold in its own entry, apart from real-currency exchanges.

### Numbering entries

Entries have no number by default (`$entry->number` is null); their id and source document identify them. Where the law or your auditor asks for a gapless journal, set `accounting.numbering.enabled` to `true` **before the first posting**: entries are then numbered per ledger and fiscal year (`JE-2026-000001`). A year keeps what its first posting had, so turning it on later applies from the next fiscal year with no posting.

It is off because a number without gaps can only be given to one posting at a time: every posting of the ledger and year waits until the one before it commits. Numbering your documents with `nextNumber()` does not need it.

Off also means no gap to notice: on SQLite and MySQL, an entry deleted with raw SQL from a period that is not hard-closed leaves nothing for `accounting:verify` to find. PostgreSQL refuses the delete. On the other two, hard-close regularly, or turn numbering on. A gap is only left by a writer who cannot also lower the counter.

### Wallets: never negative, and withdrawal holds

An account with `'never_negative' => true` refuses an ordinary posting that would take any of its balances (per currency and party) below zero, on the posting's date or on any later date, with `InsufficientBalance` (its `accountCode`, `currency`, `partyType`, `partyId`, `lowest` and `date` say which balance and by how much, without parsing the message): a future-dated deposit does not fund a withdrawal today, and a backdated withdrawal cannot overdraw the days after it. Two concurrent withdrawals from one user's balance wait for each other; withdrawals of different users do not wait on each other's balance. With gapless numbering on (it is off by default), every posting of a ledger and fiscal year waits on the entry counter, so all withdrawals of a ledger run one after another. No balance is stored: a small lock row per (account, currency, party) serializes the check. Each check re-sums that balance's rows since the last hard close, so hard-close regularly, and keep shared or pooled balances (rows without a party on a payout or fee account) off `never_negative`: they are one balance, checked one posting at a time, each check slower than the last (about 80 ms at a million rows). Watch such an account with an alert on `balance()` instead, or split it by party. Set the flag when you create the account: it can be turned on later (it then guards postings from that moment; update its `seedChart()` row too, or the next seed refuses the difference), never off, and never on the exchange account.

`balance()` without a date includes future-dated entries; for what a user can withdraw today, pass `asOf: $ledger->today()`. `party: null` reads every party and the rows without a party together, while the limit treats the rows without a party as a balance of their own.

A **reversal may go below zero**: a deposit charged back after the user spent it really did leave them owing. The books say so, and `accounting:verify` lists every such balance that is below zero today or on a later date.

```php
$holds = Accounting::holds($ledger);

// Requested: move the amount aside (refused beyond what the user has: `from` must be never_negative),
// at what those 70 USDT carry on the user's balance.
$holds->place($withdrawal, from: '2150', heldIn: '2160', amount: 70_000000,
    party: $user, currency: 'USDT', baseAmount: 7_000);

$holds->settle($withdrawal, paidFrom: '1150', actor: $approver,   // sent: out of pending and out of the wallet,
    paidBaseAmount: 6_650);                                         // at the wallet's carrying value of those 70 USDT
// or
$holds->release($withdrawal, actor: $approver);                    // cancelled: back to the user's balance

$holds->status($withdrawal);                     // 'held', 'ended' or null
```

- **One outcome.** Settle and release share one idempotency key, so a hold ends exactly once, even when two requests race. Retrying the same outcome with the same values returns the same entry; `baseAmount` and `paidBaseAmount` are part of the comparison, so keep them with the withdrawal and pass the same ones on a retry. Retrying `place()` while the hold stands returns the placement; once the hold has ended, `place()` on that document is refused (a document holds money once). Every hold entry is dated today in the ledger's timezone, and an outcome never before its placement (a server whose clock is behind could otherwise end a hold the day before it began). `place()`, `settle()` and `release()` take an optional `actor`, stored on the entry like `->by()`. The purposes `hold` and `hold_end` belong to holds: a draft that uses them is refused.
- **Never reversed.** A hold's entries are never reversed (`CannotReverse`): undoing a placement or reopening an ended hold would have to account for every revaluation and backdated row since. Cancel a hold with `release()`. A payout that failed after `settle()` (the chain transaction never confirmed) is an event of its own: post it as an ordinary entry that puts the units back into the paying account and onto the user's balance, at the values the settle took them out at, and place a new hold on a new document to try again.
- **Base values.** `place()` writes `baseAmount` on both sides, so give the carrying value the held units have on `from`, like any line that takes a holding out (above): `balance()->baseAmount` of the user's balance when the whole of it is held, else its share under your cost formula, not today's value. A foreign-currency `settle()` requires `paidBaseAmount`: what the paid units carry on the paying account under your cost formula. The asset leaves at that value and the difference to the hold's carrying value is posted as an exchange gain or loss in the same entry. A release gives the hold's value back to `from`, under the user.
- **One balance per hold.** On the held account the party is the held document (`$withdrawal`), not the user: every hold is a balance of its own, which a revaluation re-measures on its own, and settle and release take that balance out whole, at whatever value the revaluations left it. So the held account needs parties (`'parties' => 'required'` or `'optional'`) and should not be `never_negative` (outcomes are exact anyway, and every hold would leave a lock row behind), the held document must fit a party (a key of at most 64 characters, a morph type without `:`), and how much one user has pending is the sum of their open withdrawals, not a party balance of the held account.
- **Nothing else under a held document.** An outcome is refused when the hold's balance on the held account is not exactly its units, in the base currency too, or holds anything in another currency. The outcome reads that balance without locking the held account, so a posting under the document that commits while an outcome is in flight can slip past the check. Post under a held document only through `Holds`; if you must post something else under it (a fee, a correction), lock the document row (`Withdrawal::query()->lockForUpdate()->find($id)`) in the same transaction as that posting and as every `settle()` / `release()` of it, so the two run one after the other.
- **Revaluation timing.** Run a period's revaluation before ending holds in the next period, or reverse the run on the next day: a run dated before an outcome that was already written measures the hold as still open and leaves its re-measurement on the document with no units (and the outcome's exchange result measured against the older value) until that reversal or the next run clears it.

### Errors

Every refusal of an entry or operation extends `Jd1378\Accounting\Exceptions\AccountingException`. Malformed arguments are programming errors and throw `InvalidArgumentException` instead (a non-positive amount, a date that is not a real Y-m-d day, a date range that starts after it ends, an unsaved model, a group account given to `balance()`, `balances()`, `baseBalance()` or `statement()` (reports do not roll up into it), a key, code or name longer than its column, text that is not UTF-8 (a reversal reason included), a currency code that is not 2 to 10 upper-case letters or digits, meta that cannot be stored as JSON, a reserved source type or purpose, a series containing `-` (or an entry series too long for a 32-character number), an unknown timezone, calendar class, fiscal year start month, account type or parties rule, a chart row with an unknown key, a non-boolean flag, a code listed twice or rules that differ from the existing account's, text with a NUL byte, an amount that is not an `int`, a model loaded without its key column, periods prepared more than 10 years ahead or a fiscal year outside 0001 to 9999, a `starts_on` before the Persian calendar's first day, an empty ledger name, account code or account name). Running under the wrong isolation level (see above), posting or deleting a currency on SQLite without `foreign_key_constraints`, a calendar whose bounds disagree with its own `key()`, or allocating a number outside a transaction is a configuration error and throws `LogicException`. A read whose sum does not fit 64 bits throws `OverflowException`.

| Exception | When |
|---|---|
| `InvalidEntry` | Unbalanced (in base amounts or in a currency), fewer than 2 lines, unknown/group/archived account (an unknown code given to `Ledger::account()`, `seedChart()`, a hold or the year-end close too), an account up and down in one entry, a line on the exchange account, wrong currency for the account, undefined currency, foreign line without its base amount, missing or stray party, a line's base amount over `max_line_amount`, an Account model of another ledger, an exchange result the entry's base amounts do not carry exactly, a ledger without an exchange account (or one that is not a usable revenue or expense account) for an entry that needs it, date too far ahead, a sum past 64 bits, a fiscal year closed before it ends or into another account than its earlier runs, a retained earnings account that is `never_negative`, a revaluation dated after today, a revaluation callback result whose sign differs from the units' (or a value for no units, or one of 2^62 or more in size), a fiscal year's first entry whose series counter already numbered documents, a revaluation dated before a later one that stands (a revaluation stands from its date until its reversal's date, so one reversed on a later date stood in between) or before a later reversal of an earlier one; for holds: `place()` from an account that is not `never_negative` or on a document whose hold has ended, a held account that takes no party, a held document whose key is longer than 64 characters or whose morph type contains `:`, settling a foreign-currency hold without `paidBaseAmount` (or a base-currency hold with another one), ending a hold whose balance under its document is not exactly its units (or that holds another currency there), and a second outcome, or a retry with other amounts, of a hold that has ended |
| `InsufficientBalance` | An ordinary posting would take a `never_negative` balance below zero on its date or a later one |
| `PeriodClosed` | Date inside or behind a hard-closed period (or a soft-closed one, unless an adjusting entry), or before the books start |
| `PeriodNotClosable` | Period not ended yet, an earlier period not closed yet, before the books start, soft-closing a hard-closed period, hard-closing a period that ends on or after a fiscal year's end before that year's year-end close, reopening behind a hard close, or reopening a period that has no row yet and no soft close after it (an open period is returned as it is) |
| `LedgerNotFound` | The ledger was purged, perhaps while the call waited for it; a report of a purged ledger or of one of its accounts (not an empty balance) |
| `IdempotencyConflict` | Same source and purpose already posted with different lines |
| `CannotReverse` | Reversing an entry of another ledger, a reversal or a year-end close, no reason given, a reason too long, an explicit date before the original's, any entry of a hold (placement, settle or release), or a revaluation under a later one that stands on or after the reversal's date. Reversing twice returns the first reversal; an explicit date other than its date is refused |
| `ImmutableRecord` | Creating, updating or deleting an entry, transfer, certificate row or period through Eloquent (the package writes them); deleting an account (archive it); changing an account's identity or posting rules once used (`never_negative` may still be turned on, except on the exchange account and on an account a fiscal year was closed into), or making a parent with children postable; a currency's decimals; a ledger's base currency or timezone once it has an entry, its calendar or fiscal year start once it has a period, its exchange account once that holds a transfer (or to an account with transfers), or its books start past an entry or after a hard close |

Exception messages are for your logs and developers, not for end users: they name entries, source documents, parties, account codes and amounts (an unbalanced entry carries its first 20 lines). Map the exception classes to your own user-facing text.

A write that bypasses the package and breaks a row rule fails with a `QueryException` on any database with CHECK constraints. On PostgreSQL the deferred completeness check fails at COMMIT, which Laravel raises as a bare `PDOException`.

### Fiscal calendar

```php
// config/accounting.php: the default for new ledgers
'calendar' => \Jd1378\Accounting\Periods\MonthlyCalendar::class,
'fiscal_year_start_month' => 7,   // FY "2026" = 2026-07 .. 2027-06

// or Persian months, keys like "1405-01"
'calendar' => \Jd1378\Accounting\Periods\JalaliMonthlyCalendar::class,
'fiscal_year_start_month' => 1,   // FY "1405" from 1 Farvardin; 7 makes FY "1405" = 1405-07 .. 1406-06

// or per ledger
Accounting::createLedger('Shop', 'IRR', '2026-03-21', 'Asia/Tehran', calendar: JalaliMonthlyCalendar::class, fiscalYearStartMonth: 1);
Accounting::periodKey($ledger, '2026-04-01');   // '1405-01'
```

A calendar of your own implements `PeriodCalendar` (see ARCHITECTURE.md, "Extending"). Its `bounds()` and `fiscalYearBounds()` return the first day and the day after the last: a ledger checks this against `key()` and refuses a calendar that returns the last day itself.

A fiscal year is named after the year it starts in. Each ledger stores its calendar and fiscal year start when it is created, so ledgers can differ and a later config change touches no existing ledger; both are fixed once the ledger has a period row. `JalaliMonthlyCalendar` takes its dates from ICU (`ext-intl`); the tests compare it with the official (astronomical) calendar for 1300 to 1500, so run them on the server's PHP build. Ledger dates and the database stay Gregorian.

### Invariants

```bash
php artisan accounting:verify            # all ledgers
php artisan accounting:verify --ledger=01j...
```

Schedule it daily, once the first ledger exists, off-peak: its work grows with the ledger's history. Every breach has a severity (`Breach::$severity`), and the worst one decides the exit code, so a scheduler can page on one and open a ticket on another:

| Exit | Severity | Means | Example |
|---|---|---|---|
| 0 | | every check passed | |
| 1 | `integrity` | rows that break a rule or changed after a close: a bypass, a bug or tampering; investigate now | a transfer added to a closed period |
| 3 | `unchecked` | a check could not run, the database could not be read, an unknown `--ledger` id, or no ledger on the connection (`Accounting::verify()` reports an empty selection this way too): the books are not known to be sound | an invariant class that does not exist |
| 4 | `attention` | a state the package allows that someone must act on | a `never_negative` balance a chargeback took below zero |

A breach your own invariant yields is `integrity` unless it passes another severity. A check lists at most 1000 entries, transfers or balances of one kind and then says the list was cut (checks of period rows report each period). A check that cannot run is reported as a breach (`check failed: ...`) without hiding the others.

| Check | Reports |
|---|---|
| `entries_well_formed` | entries missing transfers (one moved to another ledger included); malformed transfers (negative or empty amounts, wrong base currency, a base-currency row whose amounts differ, half a party, an account and party on both sides, an unknown kind); a year-end close or revaluation not keyed and dated as the package writes one (an ordinary entry relabelled as a year-end close would leave the income statement) |
| `ledger_balances` | the signed view not summing to zero per currency and in base |
| `transfers_match_their_accounts` | rows that break their account's rules (ledger, postable, fixed currency, party rule), a direct row on the exchange account, accounts with an invalid type, parties rule or revaluable flag |
| `entries_within_their_period` | period rows the ledger's calendar disagrees with, entries outside their period, in no period, or before the books start |
| `reversals_mirror_originals` | reversals that do not mirror their original, are dated before it, reverse a reversal, an entry of another ledger, a year-end close or a hold entry, or carry inconsistent flags |
| `closed_periods_unchanged` | a closed period whose entry count or totals changed since its certificate, or that was un-closed; a period hard-closed before it ended, which refuses every posting up to its end (`attention` when `allow_early_close` let it close before it began) |
| `ledger_exists` | a ledger given to `verify()` that does not exist, or none given; when every ledger is checked, accounts or periods whose ledger row is gone (`unchecked` for the first two) |
| `numbers_are_gapless` | in years that are numbered: gaps, duplicates and non-canonical entry numbers, unnumbered entries in a numbered year, a year in two series |
| `never_negative_balances` | `never_negative` balances below zero today or later (a reversal can cause one: settle it with the user); `attention` |
| `empty_holdings_carry_no_value` | non-revaluable foreign balances with no units but a base value (a holding relieved at other than its carrying value); `attention` |
| `balances_fit` | accounts past half of what a 64-bit integer holds, in units or base value, warned of while they can still be read; `attention` |

The built-in checks always run. Add domain checks (for example "the receivables balance per customer equals that customer's open invoices") by implementing `Jd1378\Accounting\Invariants\Invariant` and listing the class in `accounting.invariants`.

### What your application still owns

- **No personal data in journal text.** Descriptions, memos, reversal reasons and meta are append-only, and the only erasure is a whole-ledger purge: keep names, phone numbers and emails on your party records, which you can anonymize (BEST_PRACTICES 19.1).
- **A morph map** set up before the first posting, never changed (see "Use").
- **`declare(strict_types=1)`** in posting code, and integers from form input.
- **READ COMMITTED and retries** (see "Transactions, isolation and retries").
- **Authorization**: who may post adjusting entries, reverse entries (adjustments especially), close, reopen and purge, and that a ledger belongs to the user's tenant (models take no request input).
- **Close readiness**: a close checks that the period ended, that earlier ones are closed and that a year's close is posted. It cannot see what you have not posted yet (a queue, an open register day, an unfinished bank reconciliation): check that first, since a hard close is final (BEST_PRACTICES 8.5).
- **An audit log**, written in the same transaction as each privileged call, with the reason: the package records actors, not why (BEST_PRACTICES 19.2).
- **Retention and erasure**: check the law before `purgeLedger()`, and log who ran it.
- **The database roles** of ARCHITECTURE.md, "Production database setup".

## Develop

```bash
composer install
vendor/bin/phpunit                                    # SQLite, application guards
ACCOUNTING_TEST_DB=pgsql PGHOST=127.0.0.1 PGPORT=5432 \
  PGUSER=postgres PGDATABASE=accounting_test vendor/bin/phpunit   # + database guards, lock races
```

Every PostgreSQL test runs `migrate:fresh`, which drops every table: the suite refuses a database whose name does not contain `test`. `ACCOUNTING_TEST_DB` takes `sqlite` or `pgsql` only, so a typo cannot turn a PostgreSQL run into a green SQLite one. Some PostgreSQL tests plant breaches with `session_replication_role`, which needs a superuser test role.

CI (`.github/workflows/ci.yml`) runs the suite on SQLite with PHP 8.2 and the lowest allowed dependencies, with Laravel 11 and 12 pinned, and on PHP 8.4 with the highest (Laravel 13), and on PostgreSQL 14 and 17, where the database guard tests run. PHPUnit fails on warnings, notices, deprecations and risky tests. The actions are pinned to commit hashes; Dependabot proposes their bumps.

## Upgrading and security

[CHANGELOG.md](CHANGELOG.md) lists every change and what a version number promises. Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes.

## License

[MIT](LICENSE)
