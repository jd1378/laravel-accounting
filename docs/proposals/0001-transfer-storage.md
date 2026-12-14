# Transfer storage: public API and schema design

Status: **implemented**, with the owner's decisions: one way to write (`increase` / `decrease` only); no stored balances (derived from hard closes plus open rows; `never_negative` uses lock rows); reversals may take a `never_negative` balance below zero and the invariant job reports it; withdrawal holds added as a helper; allocation helper added; transfer counts are `int`; no MySQL testing. Where this document and README / ARCHITECTURE differ, those win. Package: `jd1378/laravel-accounting` (v0.1, header + signed lines when this was written).

Sources: the package's README, ARCHITECTURE, BEST_PRACTICES (2, 4.5, 6, 7, 8, 13), `Accounting`, `EntryDraft`, `Poster`, `PeriodEnd`, `Balances`, the migrations and every feature test. TigerBeetle's transfer reference (docs.tigerbeetle.com/reference/transfer) was fetched and read. For Formance, only the Numscript introduction page could be fetched (the sources/overdraft reference URLs returned 404), so the Formance points below on overdraft, `@world` and reverts come from prior knowledge of its docs, not from a fresh read.

---

## 1. Recommendation in one paragraph

Write **lines** in plain words (`->increase()` / `->decrease()`), store **transfers**. The developer says which accounts go up or down, which is how they already think ("a deposit increases the user's balance") and is the same sign convention `balance()` already returns. The ledger knows each account's type, turns every line into a debit or credit, checks the rules it checks today, adds the exchange and rounding rows, and pairs the lines into balanced transfer rows with a deterministic algorithm. Transfers are the storage and the audit trail; they are readable but never written by hand. Statements group rows per entry, account, party and currency, and show counter-accounts from the whole entry, so a 20-line invoice is one statement line and the pairing never carries meaning. Adopt TigerBeetle's balance limit as one opt-in account flag (`never_negative`); do not adopt pending/two-phase transfers (use a clearing account, recipe in section 9).

This is option (a) with a vocabulary change, not option (b). Section 2 says why.

---

## 2. Options compared

### 2.1 The wording problem, from first principles

Double entry has exactly one unambiguous pair of words: debit and credit. Every other pair maps onto them differently per account type:

| Event | Asset side | Other side | "from / to" reading |
|---|---|---|---|
| USDT deposit | wallet (asset) goes **up** | user balance (liability) goes **up** | both accounts "receive": which is "from"? |
| Withdrawal / payout | bank (asset) goes **down** | user balance (liability) goes **down** | both "give": which is "to"? |
| Sale | receivable (asset) goes **up** | revenue goes **up** | "from revenue to receivable" reads backwards to most people |
| Rent paid | expense goes **up** | bank goes **down** | "from bank to rent": fine |
| User A pays user B | A's balance **down** | B's balance **up** | "from A to B": fine |

`from/to` only reads naturally when one side goes up and the other goes down **in plain terms**, which is true for asset-to-asset and liability-to-liability moves and false for half of everyday events (deposits, payouts, sales, tax). TigerBeetle avoids the trap by naming its fields `debit_account_id` / `credit_account_id`. Formance avoids it by having untyped accounts: every balance is "what this account holds", `@world` stands for the outside, and a deposit is `send from @world to @users:1`. That works for a wallet ledger but not for a typed chart with assets, liabilities, revenue and tax, which this package must produce (trial balance, income statement, year-end close).

So the real choice is between:

- **debit / credit**: exact, matches storage, but it is jargon, and the classic non-accountant error is the **full swap** (both sides inverted), which still balances and is therefore never caught. A developer who knows "the bank credited my account" from their own bank statement will credit the platform's cash account on a deposit.
- **increase / decrease**: plain, type-aware, and a full swap now means believing "a deposit decreases the user's balance" or "a sale decreases revenue", which almost nobody believes. A half error (one side wrong) does not balance and is refused, with a message that shows the debit/credit translation.

`increase/decrease` is per account, so it fits a **line**-based builder and does not fit a **pair**-based one (a transfer increases both sides in a sale). That decides the shape.

### 2.2 The three options

| Criterion | (a) lines, auto-paired | (b) transfers (`from:`/`to:` or `debit:`/`credit:`) | (c) transfers + split helper |
|---|---|---|---|
| Wording developers get wrong least | `increase/decrease` possible | `from/to` ambiguous by type; `debit/credit` jargon | as (b) |
| Sale with tax, 20-line invoice | one line per business line | dev must pair each line with the receivable, repeat the party | helper hides it, two styles to learn |
| Payout with fee (1 : N) | natural | natural | natural |
| N : M entries (payroll, allocations) | natural | dev invents a meaningless pairing | helper |
| Party placement | on the line, unambiguous | per side: `debitParty:`/`creditParty:`, easy to put on the wrong side | as (b) |
| Multi-currency exchange | ledger adds exchange rows, as today | dev must know and write the exchange-account rows, or a special helper | helper |
| Typo-as-exchange-profit guard | kept exactly (check caller's lines before adding rows) | each row balances by itself, so a typo on an exchange-account row is silently profit unless that account is fenced off | as (b) |
| Realized gain at settlement | `->exchangeGain()` as today | explicit row on the exchange account | helper |
| Matches storage 1:1 | no (pairing step) | yes | partly |
| Cost | a deterministic pairing algorithm (section 6) | none in the ledger; pushed onto every caller | both |
| Migration from today | rename two verbs | rewrite every posting rule | rewrite |

**Pick (a) with `increase/decrease`.** The pairing algorithm is written and tested once in the package; option (b) pushes pairing, exchange rows and party sides onto every posting rule of every application, which is where bugs live. Storage stays TigerBeetle-shaped, so the owner's goal (balance by construction, no triggers needed for balance) is fully met.

Rejected inside (a): keeping `debit()/credit()` as an alias. Two spellings for the same thing double what reviewers must know and invite mixed entries. Accountants get Dr/Cr in `preview()`, statements and error messages instead (section 4.4).

---

## 3. Vocabulary (the whole of it)

| Word | Meaning | Never means |
|---|---|---|
| **ledger** | one set of books (a tenant, a company) | |
| **base currency** | the one currency the ledger balances and reports in | ("functional currency" is gone from the API and docs; mention IAS 21 once in BEST_PRACTICES only) |
| **account** | a chart entry with a type: asset, liability, equity, revenue, expense | |
| **party** | the customer, user, supplier a line belongs to (subledger) | |
| **entry** | one business event, posted atomically and idempotently | |
| **line** | what you write: one account goes **up** (`increase`) or **down** (`decrease`) by an amount | |
| **transfer** | what is stored: one balanced row, debit account, credit account, one currency | something you write |
| **amount** | how much of the line's or row's own **currency** (100 USDT = `100_000000`) | a base-currency value |
| **base amount** | the effect on the books in the base currency | |
| **exchange account** | the account every currency exchange, rounding, realized gain/loss and revaluation goes through; its base balance is your exchange gain or loss | ("trading account" and "FX" leave the API; config key renamed) |
| **adjusting entry** | allowed into a soft-closed period | |
| **reversal** | the exact mirror of an entry, once, never of a reversal | a refund |

Debit and credit appear only on the read side (statements, trial balance, `preview()`, error messages), for accountants.

---

## 4. Public API

### 4.1 Setup

```php
namespace Jd1378\Accounting;

final class Accounting
{
    /** Idempotent. $decimals never changes (USD 2, IRR 0, USDT 6; at most 8). */
    public function defineCurrency(string $code, int $decimals, ?string $name = null): Currency;

    public function createLedger(
        string $name,
        string $baseCurrency,
        string $timezone = 'UTC',
        ?Model $owner = null,
        DateTimeInterface|string|null $startsOn = null,
    ): Ledger;

    /**
     * Idempotent: creates missing accounts, leaves existing ones untouched.
     *
     * @param list<array{
     *   code: string, name: string, type: AccountType|string,
     *   parent?: string|null,          // a group of the same type
     *   postable?: bool,               // false = group account (default true)
     *   parties?: 'none'|'optional'|'required',   // default 'none' (replaces requires_party)
     *   currency?: string|null,        // fixed currency (replaces fixed_currency)
     *   revaluable?: bool,             // re-measured by revalue()
     *   never_negative?: bool,         // balance per currency (and party) may never drop below 0
     *   contra?: bool,                 // e.g. accumulated depreciation: increase = the opposite side of its type
     * }> $chart
     */
    public function seedChart(Ledger $ledger, array $chart): void;
}
```

Config:

```php
'exchange' => [
    // Code of the exchange account (was exchange.trading_account). A revenue-type
    // "Currency exchange result" account. Takes every currency, no parties.
    'account' => null,
],
```

### 4.2 Writing: `EntryDraft`

```php
namespace Jd1378\Accounting\Posting;

final class EntryDraft
{
    /**
     * @param Model $source   the saved document that causes this entry (the Payment, not the Invoice it pays)
     * @param string|\BackedEnum $purpose  which posting of that document this is ('issue', 'cogs', 'refund'...);
     *                        (ledger, source, purpose) is the idempotency key
     */
    public static function for(Model $source, string|\BackedEnum $purpose, DateTimeInterface|string $date, string $description): self;

    /** For sources that are not Eloquent models (a webhook event id, a chain tx hash, a batch run). */
    public static function forRef(string $sourceType, string $sourceId, string|\BackedEnum $purpose, DateTimeInterface|string $date, string $description): self;

    /**
     * The account's balance goes up by $amount.
     *
     * @param string|Account $account  code or model
     * @param int $amount        positive, minor units of $currency
     * @param Model|null $party  required on 'parties: required' accounts, refused on 'parties: none'
     * @param string|null $currency  null = the base currency. Required (explicitly) for any other currency.
     * @param int|null $baseAmount   required when $currency is not the base currency: what $amount is
     *                               worth in the base currency, >= 0, minor units. Refused otherwise.
     * @param string|null $memo  per-line text, shown on detailed statements (no personal data)
     */
    public function increase(string|Account $account, int $amount, ?Model $party = null, ?string $currency = null, ?int $baseAmount = null, ?string $memo = null): self;

    /** The account's balance goes down by $amount. Same parameters as increase(). */
    public function decrease(string|Account $account, int $amount, ?Model $party = null, ?string $currency = null, ?int $baseAmount = null, ?string $memo = null): self;

    /**
     * A realized exchange gain in $currency: base amount only, nothing of $currency moves.
     * E.g. a 100 USDT receivable booked at 100M rial and paid when worth 110M: exchangeGain('USDT', 10_000_000).
     */
    public function exchangeGain(string $currency, int $baseAmount): self;
    public function exchangeLoss(string $currency, int $baseAmount): self;

    /** Allowed into a soft-closed period. Authorize who may do this in your app. */
    public function asAdjustingEntry(): self;

    public function by(?Model $actor): self;

    /** @param array<string, scalar|array|null> $meta  not part of the fingerprint; no personal data */
    public function meta(array $meta): self;
}
```

Removed from the public surface: `debit()`, `credit()`, `signedLine()`, `reversing()`, `DraftLine`, the `EntryDraft::TRADING` placeholder. Reversal, revaluation and year-end build transfers internally through an `@internal` `TransferDraft`; nothing public can claim to be a reversal (today `reversing()` is public and has to be re-verified for exactly that reason).

Rules a line must pass (all `InvalidEntry`, all before anything is written):

- `$amount > 0`; `$baseAmount >= 0`; a base-currency line with a `baseAmount` different from its amount is refused (as today); a foreign line without `baseAmount` is refused.
- The account exists, is postable, not archived, takes `$currency` (fixed currency), and its `parties` setting matches `$party`.
- The exchange account is **refused** as a line account. It is reachable only through `exchangeGain/Loss`, generated exchange/rounding rows, `revalue()` and reversals. This closes the "typo on an exchange row becomes profit" hole that per-row balance would otherwise open.
- The same account, party and currency may not go both up and down in one entry ("net it"). A user-to-user move on one control account is fine (different parties).

### 4.3 Posting, reversing, period operations

```php
final class Accounting
{
    /**
     * Post inside the transaction that saves the source document.
     * Replay with the same lines returns the existing entry ($entry->wasRecentlyCreated === false);
     * different lines under the same key throw IdempotencyConflict.
     *
     * @throws InvalidEntry|PeriodClosed|IdempotencyConflict|InsufficientBalance
     */
    public function post(Ledger $ledger, EntryDraft $draft): Entry;

    /** Resolve, pair and validate without writing. For tests of posting rules and for review. */
    public function preview(Ledger $ledger, EntryDraft $draft): EntryPreview;

    /**
     * Exact mirror (every transfer with debit and credit swapped), at most once, never of a reversal
     * or a year-end close. Dated on the original's date while its period is open, else today.
     * Idempotent: a second call returns the first reversal.
     */
    public function reverse(Entry $entry, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry;

    public function softClosePeriod(Ledger $ledger, string $key, ?Model $actor = null): Period;
    public function reopenPeriod(Ledger $ledger, string $key, ?Model $actor = null): Period;
    public function hardClosePeriod(Ledger $ledger, string $key, ?Model $actor = null): Period;
    public function preparePeriods(Ledger $ledger, DateTimeInterface $from, DateTimeInterface $to): void;

    /**
     * Bring every revaluable account's base amount, per currency and party, to what $valueInBase says.
     * fn (Account $account, string $currency, int $amount, ?Model $party): int
     * Re-runnable; posts only what is left; refuses a date before an existing revaluation.
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $valueInBase, ?Model $actor = null): ?Entry;

    /** Revenue and expense base balances into retained earnings. Re-runnable; years close in order. */
    public function postYearEndClose(Ledger $ledger, string $fiscalYear, string $retainedEarnings, ?Model $actor = null): ?Entry;
}
```

### 4.4 Reading

```php
final class Accounting
{
    /**
     * How much of one currency the account holds (natural sign: positive = what its type normally holds).
     * $currency defaults to the account's fixed currency, else the base currency.
     */
    public function balance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null, ?string $currency = null): Balance;

    /** One Balance per currency the account has ever held. */
    public function balances(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): BalanceList;

    /** The account's value in the books: base amounts summed over every currency. */
    public function baseBalance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int;

    /**
     * One line per (entry, party) by default; $detailed = one line per transfer, with memos.
     * $currency null = base amounts across currencies; a code = amounts in that currency.
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(Account $account, DateTimeInterface|string $from, DateTimeInterface|string $to,
        ?Model $party = null, ?string $currency = null, bool $detailed = false): LazyCollection;

    /** Every account a party touched, same grouping. */
    public function partyStatement(Ledger $ledger, Model $party, DateTimeInterface|string $from, DateTimeInterface|string $to,
        ?string $currency = null): LazyCollection;

    public function trialBalance(Ledger $ledger, DateTimeInterface|string|null $asOf = null): TrialBalance;   // base amounts, Dr/Cr columns
    public function incomeStatement(Ledger $ledger, DateTimeInterface|string $from, DateTimeInterface|string $to): IncomeStatement;
}

final class Balance
{
    public function __construct(
        public readonly string $currency,
        public readonly int $amount,       // of $currency, natural sign
        public readonly int $baseAmount,   // its carrying value in the base currency, natural sign
    ) {}
}

final class StatementLine
{
    public function __construct(
        public readonly CarbonImmutable $date,
        public readonly string $entryId,
        public readonly ?string $number,
        public readonly string $description,
        public readonly ?string $memo,             // the line's memo when one transfer, or $detailed
        public readonly ?string $partyType,
        public readonly ?string $partyId,
        /** @var list<string> codes on the other side of the entry, e.g. ['4000', '2300'] */
        public readonly array $counterAccounts,
        public readonly int $change,               // natural sign: + the balance went up
        public readonly int $debit,                // for accountants
        public readonly int $credit,
        public readonly int $balance,              // natural-sign running balance
    ) {}
}
```

Models (read-only, append-only trait): `Entry` (hasMany `transfers`), `Transfer` (belongsTo `debitAccount`, `creditAccount`), `Account`, `Ledger`, `Period`. `Entry::journal()` returns the entry grouped per account, party and currency with Dr/Cr, the same shape as `EntryPreview::journal()`.

```php
final class EntryPreview
{
    /** @return list<TransferPreview> rows that would be stored, in order */
    public function transfers(): array;
    /** @return list<JournalRow> per account/party/currency: side, amount, base amount, how it was written */
    public function journal(): array;
    /** Plain-text Dr/Cr table, for logs, tests and code review. */
    public function __toString(): string;
}
```

### 4.5 Errors

All extend `AccountingException`. `InvalidEntry` gains a `reason` (backed enum) so callers can branch without parsing text, and messages always show the Dr/Cr translation of what was written.

| Exception | `reason` / when |
|---|---|
| `InvalidEntry` | `Unbalanced`, `UnbalancedInCurrency`, `BaseAmountMismatch` (typo guard), `RoundingTooLarge`, `MissingBaseAmount`, `UnknownAccount`, `GroupAccount`, `ArchivedAccount`, `WrongCurrency`, `PartyRequired`, `PartyNotAllowed`, `ExchangeAccountNotWritable`, `SameAccountBothWays`, `AmountNotPositive`, `AmountOverCap`, `DateTooFarAhead`, `TooManyTransfers`, `NoExchangeAccount` |
| `InsufficientBalance` (new) | a `never_negative` account would drop below 0; carries account, party, currency, available, requested |
| `PeriodClosed`, `PeriodNotClosable`, `IdempotencyConflict`, `CannotReverse`, `ImmutableRecord` | unchanged |

Example message for a half-wrong entry:

```
Entry "Invoice INV-42" does not balance in IRR.
  1200 Receivables (asset)       increase 1100000   = debit  1100000
  4000 Sales (revenue)           increase 1000000   = credit 1000000
  2300 VAT payable (liability)   decrease  100000   = debit   100000
  debits 1200000, credits 1000000, off by 200000.
An increase of an asset or expense is a debit; an increase of a liability, equity or revenue account is a credit. Decreases are the opposite.
```

Example message for the typo guard:

```
Base amounts differ by 900000000 (debits 1000000000, credits 100000000).
Each line's baseAmount must be what its amount is worth in IRR; only rounding of 1 per foreign line is absorbed.
A realized difference at settlement goes on ->exchangeGain() / ->exchangeLoss().
```

---

## 5. Scenarios

Ledger: base currency IRR (0 decimals). USDT (6 decimals). Rate 1 USDT = 1,000,000 IRR unless stated. Chart:

```php
Accounting::defineCurrency('IRR', 0);
Accounting::defineCurrency('USDT', 6);
config(['accounting.exchange.account' => '7900']);

Accounting::seedChart($ledger, [
    ['code' => '1100', 'name' => 'Bank',                       'type' => 'asset', 'currency' => 'IRR'],
    ['code' => '1150', 'name' => 'USDT hot wallet',            'type' => 'asset', 'currency' => 'USDT', 'revaluable' => true],
    ['code' => '1200', 'name' => 'Receivables',                'type' => 'asset', 'parties' => 'required'],
    ['code' => '1250', 'name' => 'USDT receivables',           'type' => 'asset', 'currency' => 'USDT', 'parties' => 'required', 'revaluable' => true],
    ['code' => '2100', 'name' => 'User rial balances',         'type' => 'liability', 'currency' => 'IRR', 'parties' => 'required', 'never_negative' => true],
    ['code' => '2150', 'name' => 'User USDT balances',         'type' => 'liability', 'currency' => 'USDT', 'parties' => 'required', 'never_negative' => true, 'revaluable' => true],
    ['code' => '2160', 'name' => 'USDT withdrawals in flight', 'type' => 'liability', 'currency' => 'USDT', 'parties' => 'required', 'revaluable' => true],
    ['code' => '2200', 'name' => 'Merchant balances',          'type' => 'liability', 'currency' => 'IRR', 'parties' => 'required', 'never_negative' => true],
    ['code' => '2300', 'name' => 'VAT payable',                'type' => 'liability'],
    ['code' => '2400', 'name' => 'Accrued expenses',           'type' => 'liability'],
    ['code' => '3900', 'name' => 'Retained earnings',          'type' => 'equity'],
    ['code' => '4000', 'name' => 'Sales',                      'type' => 'revenue'],
    ['code' => '4100', 'name' => 'Fee income',                 'type' => 'revenue'],
    ['code' => '5000', 'name' => 'Rent',                       'type' => 'expense'],
    ['code' => '7900', 'name' => 'Currency exchange result',   'type' => 'revenue'],
]);
```

"Stored" tables show transfers as `debit <- credit`, amount, base amount, kind.

### 5.1 Sale with tax

```php
DB::transaction(function () use ($ledger, $invoice) {
    $invoice->save();
    Accounting::post($ledger, EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
        ->increase('1200', 1_100_000, party: $invoice->customer)
        ->increase('4000', 1_000_000)
        ->increase('2300', 100_000));
});
```

| debit | credit | currency | amount | base | kind |
|---|---|---|---|---|---|
| 1200 (customer) | 4000 | IRR | 1,000,000 | 1,000,000 | normal |
| 1200 (customer) | 2300 | IRR | 100,000 | 100,000 | normal |

### 5.2 Payment

The source is the **payment**, not the invoice: two equal partial payments of one invoice under `(invoice, 'payment')` would make the second a silent replay.

```php
Accounting::post($ledger, EntryDraft::for($payment, 'receive', $payment->paid_on, "Payment for {$invoice->number}")
    ->increase('1100', 1_100_000)
    ->decrease('1200', 1_100_000, party: $invoice->customer));
```

Stored: `1100 <- 1200 (customer)` IRR 1,100,000.

### 5.3 Refund (a business event, not a reversal)

```php
Accounting::post($ledger, EntryDraft::for($refund, 'issue', $refund->date, "Refund for {$invoice->number}")
    ->decrease('4000', 1_000_000)
    ->decrease('2300', 100_000)
    ->decrease('1100', 1_100_000));
```

Stored: `4000 <- 1100` 1,000,000 and `2300 <- 1100` 100,000. (A credit note against the receivable instead: `decrease('1200', ..., party:)` in place of the bank line.)

### 5.4 Payout with a fee

```php
Accounting::post($ledger, EntryDraft::for($payout, 'pay', $payout->date, "Payout {$payout->reference}")
    ->decrease('2200', 10_000_000, party: $payout->merchant)   // never_negative: checked under lock
    ->decrease('1100', 9_950_000)
    ->increase('4100', 50_000));
```

| debit | credit | amount |
|---|---|---|
| 2200 (merchant) | 1100 | 9,950,000 |
| 2200 (merchant) | 4100 | 50,000 |

### 5.5 Invoice with 20 lines

```php
$draft = EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
    ->increase('1200', $invoice->total, party: $invoice->customer)
    ->increase('2300', $invoice->tax);
foreach ($invoice->lines as $line) {
    $draft->increase($line->revenue_account, $line->net, memo: "Line {$line->position}");
}
Accounting::post($ledger, $draft);
```

Stored: 21 transfers, all `1200 (customer) <- ...`. Statement of 1200 (default, grouped): **one** line, `change +total`, `counterAccounts ['4000', '2300']`. Statement of 4000: one line per entry; `detailed: true` gives the 20 rows with their memos.

### 5.6 USDT deposit to a user's wallet

```php
Accounting::post($ledger, EntryDraft::forRef('chain_tx', $tx->hash, 'deposit', $tx->confirmed_on, 'USDT deposit')
    ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 100_000_000)
    ->increase('2150', 100_000000, party: $user, currency: 'USDT', baseAmount: 100_000_000));
```

Stored: `1150 <- 2150 (user)` USDT amount 100,000000, base 100,000,000.

```php
Accounting::balance($ledger->account('2150'), party: $user);          // Balance{USDT, 100_000000, 100_000_000}
Accounting::balance($ledger->account('2150'), party: $user)->amount;  // 100 USDT owed to the user
```

### 5.7 USDT to rial exchange (user sells 100 USDT to the platform, 1% fee)

```php
Accounting::post($ledger, EntryDraft::for($swap, 'settle', $swap->date, 'Sell USDT')
    ->decrease('2150', 100_000000, party: $user, currency: 'USDT', baseAmount: 100_000_000)
    ->increase('2100', 99_000_000, party: $user)
    ->increase('4100', 1_000_000));
```

The caller's lines balance in base amounts (100M = 99M + 1M). USDT units do not net, IRR units do not net, so the ledger adds exchange lines:

| debit | credit | currency | amount | base | kind |
|---|---|---|---|---|---|
| 2150 (user) | 7900 | USDT | 100,000000 | 100,000,000 | exchange |
| 7900 | 2100 (user) | IRR | 99,000,000 | 99,000,000 | exchange |
| 7900 | 4100 | IRR | 1,000,000 | 1,000,000 | exchange |

7900's base balance is unchanged (no gain on a fair exchange); its USDT and IRR amounts are the open position. Mistype the base as `1_000_000_000` and the post is refused (`BaseAmountMismatch`), never booked as profit.

### 5.8 Realized exchange gain at settlement

```php
// Invoiced 100 USDT when worth 100M rial:
Accounting::post($ledger, EntryDraft::for($invoice, 'issue', '2026-11-01', 'Invoice in USDT')
    ->increase('1250', 100_000000, party: $customer, currency: 'USDT', baseAmount: 100_000_000)
    ->increase('4000', 100_000_000));

// Paid when 100 USDT are worth 110M:
Accounting::post($ledger, EntryDraft::for($payment, 'receive', '2026-11-20', 'USDT payment')
    ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 110_000_000)
    ->decrease('1250', 100_000000, party: $customer, currency: 'USDT', baseAmount: 100_000_000)
    ->exchangeGain('USDT', 10_000_000));
```

Payment stored:

| debit | credit | currency | amount | base | kind |
|---|---|---|---|---|---|
| 1150 | 1250 (customer) | USDT | 100,000000 | 100,000,000 | normal |
| 1150 | 7900 | USDT | 0 | 10,000,000 | exchange_result |

### 5.9 Reversal

```php
$reversal = Accounting::reverse($entry, 'Wrong customer', auth()->user());
```

Every transfer of `$entry` is written again with debit and credit (accounts, parties, memos) swapped; same currency, amount, base amount and kind. A reversal that would push a `never_negative` balance below zero is refused with `InsufficientBalance` (see open question 5).

### 5.10 Adjusting entry into a soft-closed month

```php
Accounting::softClosePeriod($ledger, '1405-08', auth()->user());

Accounting::post($ledger, EntryDraft::forRef('accrual', '1405-08-rent', 'accrue', $lastDayOfMonth, 'Accrued rent')
    ->increase('5000', 90_000_000)
    ->increase('2400', 90_000_000)
    ->asAdjustingEntry());
```

### 5.11 Revaluation

```php
Accounting::revalue($ledger, '2026-11-30',
    fn (Account $account, string $currency, int $amount, ?Model $party): int
        => $rates->toRial($currency, $amount, '2026-11-30'));   // your rate, your rounding
```

At 1 USDT = 1,050,000 IRR, with the wallet and the user's balance each at 100 USDT carried at 100M:

| debit | credit | currency | amount | base | kind |
|---|---|---|---|---|---|
| 1150 | 7900 | USDT | 0 | 5,000,000 | revaluation |
| 7900 | 2150 (user) | USDT | 0 | 5,000,000 | revaluation |

The exchange result nets to zero: the position is hedged.

### 5.12 Year-end close

`Accounting::postYearEndClose($ledger, '1405', retainedEarnings: '3900')` writes one transfer per P&L account, currency and party against 3900 (`4000 <- 3900` direction by sign; base-only for foreign currencies, kind `closing`). The pairing here is meaningful: every row says "this account's result went to retained earnings".

### 5.13 Withdrawal hold (instead of pending transfers)

```php
// Request: reserve the funds. never_negative refuses an overdraw, race-free.
Accounting::post($ledger, EntryDraft::for($withdrawal, 'hold', today(), 'USDT withdrawal requested')
    ->decrease('2150', 50_000000, party: $user, currency: 'USDT', baseAmount: 50_000_000)
    ->increase('2160', 50_000000, party: $user, currency: 'USDT', baseAmount: 50_000_000));

// Confirmed on chain (with a network fee paid by the platform):
Accounting::post($ledger, EntryDraft::for($withdrawal, 'send', today(), 'USDT withdrawal sent')
    ->decrease('2160', 50_000000, party: $user, currency: 'USDT', baseAmount: 50_000_000)
    ->decrease('1150', 50_000000, currency: 'USDT', baseAmount: 50_000_000));

// Or cancelled: a new event, not a reversal.
Accounting::post($ledger, EntryDraft::for($withdrawal, 'release', today(), 'USDT withdrawal cancelled')
    ->decrease('2160', 50_000000, party: $user, currency: 'USDT', baseAmount: 50_000_000)
    ->increase('2150', 50_000000, party: $user, currency: 'USDT', baseAmount: 50_000_000));
```

### 5.14 User-to-user transfer on one control account

```php
EntryDraft::for($p2p, 'move', today(), 'Transfer between users')
    ->decrease('2150', 10_000000, party: $alice, currency: 'USDT', baseAmount: 10_000_000)
    ->increase('2150', 10_000000, party: $bob, currency: 'USDT', baseAmount: 10_000_000);
```

Stored: `2150 (alice) <- 2150 (bob)`. Allowed because the parties differ.

---

## 6. How lines become transfers

Deterministic, integer-only, no multiplication (no overflow, no rate arithmetic).

1. **Resolve.** Each line gets a side: `increase` on a debit-normal account (asset, expense; or a contra liability/equity/revenue) is a debit, otherwise a credit; `decrease` is the opposite. Base-currency lines get `base = amount`. Apply every rule in 4.2.
2. **Check the caller's lines** (unchanged from today, they were each added after a reviewed bug):
   - base-currency-only entries balance exactly;
   - units unbalanced in exactly one currency: refused;
   - total base amounts within 1 per foreign line: else `BaseAmountMismatch`;
   - in a currency whose units net to zero, base differs by at most 1 per line: else `RoundingTooLarge`.
3. **Add exchange lines**, one per currency on the exchange account, netted with any explicit `exchangeGain/Loss` in that currency: kind `exchange` if units move, `rounding` if only base (at most the tolerance), `exchange_result` for explicit gains/losses. After this, every currency group balances in both amount and base amount.
4. **Canonical order.** Sort lines by (side, currency, account code, party, amount, base, memo). The same set of lines always produces the same rows, regardless of the order the caller wrote them.
5. **Pair per currency, pass A (units).** Walk debit lines and credit lines with two pointers. Each step emits a row with `amount = min(remaining units of both)` and `base = min(remaining base of both)`, then moves past whichever line ran out of units.
6. **Pass B (base left over).** Lines whose units are used up but whose base is not (rounding, gains, mixed rates) are paired the same way on base alone, emitting `amount = 0` rows. Because every group balances in both dimensions after step 3 and pass A takes the minimum, every leftover is non-negative and the two sides' leftovers are equal.
7. Same account and party on both sides of a row cannot occur (refused in 4.2, and the exchange account never meets itself within one currency).

Rows per currency are at most (debit lines + credit lines - 1) per pass. For the common 1 : N shapes the result is exactly the "obvious" pairing (sections 5.1, 5.4, 5.5).

**Fingerprint** (idempotency) is computed over the resolved lines of step 1 plus explicit gain/loss lines: side, account code, currency, amount, base amount (foreign only), party; order-insensitive; excludes date, description, memo, meta. A future change to the pairing algorithm therefore never turns a retry into a conflict. A reversal's fingerprint is the mirror of the original's stored rows. Prefix fingerprints with a version (`v2`) so old ones stay comparable during migration.

**Statement counter-accounts** are computed from the **entry**, not from the row's pair: all distinct accounts on the other side of that entry. Pairing therefore never carries meaning on the read side, which is the honest consequence of BEST_PRACTICES 2.2 ("the pairing carries no meaning").

---

## 7. Storage schema

All amounts `bigint`, ids ULID strings unless noted. Constraints marked **[neutral]** are plain CHECK / UNIQUE / composite FK and work on PostgreSQL, MySQL 8.0.16+ and SQLite. **[pg]** are triggers kept as extra defense; balance never depends on them.

### 7.1 `accounting_ledgers` (changed)

Add `UNIQUE (id, base_currency)` **[neutral]**, the target of the transfers' base-currency FK.

### 7.2 `accounting_accounts` (changed)

| Column | Change |
|---|---|
| `parties` varchar(8) `none / optional / required`, default `none` | replaces `requires_party`. CHECK **[neutral]** |
| `currency` | renamed from `fixed_currency` (keep the column name if a rename migration is unwanted; the API key is `currency`) |
| `never_negative` bool default false | frozen once used, unless enabled through `Accounting::enableNeverNegative($account)` which builds its balances under the ledger lock and refuses if any is already negative |
| `contra` bool default false | frozen once used |
| `UNIQUE (ledger_id, id)` | target of the transfers' account FKs **[neutral]** |

### 7.3 `accounting_entries` (header)

| Column | Notes |
|---|---|
| `id` ulid PK | |
| `ledger_id`, `period_id` | FK |
| `number` | gapless, `UNIQUE (ledger_id, number)` |
| `entry_date` date | |
| `description` varchar(500) | |
| `source_type`, `source_id`, `purpose` | `UNIQUE (ledger_id, source_type, source_id, purpose)` **[neutral]** idempotency |
| `fingerprint` char(64) | of resolved lines (section 6) |
| `transfer_count` int, CHECK `>= 1` | lets an invariant and a [pg] deferred trigger prove no row was added or lost |
| `is_adjustment` bool | |
| `reverses_entry_id` ulid null, `UNIQUE` | at most once **[neutral]** |
| `is_reversal` bool, CHECK `is_reversal = (reverses_entry_id IS NOT NULL)` | **[neutral]** |
| `reversed_is_reversal` bool null, CHECK `(reverses_entry_id IS NULL AND reversed_is_reversal IS NULL) OR (reverses_entry_id IS NOT NULL AND reversed_is_reversal = false)`; FK `(reverses_entry_id, reversed_is_reversal) -> entries(id, is_reversal)` | "never reverse a reversal" enforced **[neutral]**, no trigger |
| `actor_type`, `actor_id`, `meta` json, `created_at` | |
| `UNIQUE (id, ledger_id, entry_date)`, `UNIQUE (id, is_reversal)` | FK targets |

### 7.4 `accounting_transfers` (replaces `accounting_lines`)

| Column | Notes |
|---|---|
| `id` bigint PK | |
| `entry_id`, `ledger_id`, `entry_date` | composite FK `-> entries(id, ledger_id, entry_date)` **[neutral]**: a row cannot sit in another ledger or on another date than its entry (today a [pg] trigger) |
| `seq` smallint | `UNIQUE (entry_id, seq)` |
| `debit_account_id`, `credit_account_id` | composite FKs `(ledger_id, debit_account_id) -> accounts(ledger_id, id)` and the same for credit **[neutral]**: no cross-ledger account |
| `debit_party_type`, `debit_party_id`, `credit_party_type`, `credit_party_id` | null or both set: CHECK **[neutral]** |
| `currency` | FK currencies |
| `base_currency` | composite FK `(ledger_id, base_currency) -> ledgers(id, base_currency)` **[neutral]** |
| `amount` bigint | of `currency` |
| `base_amount` bigint | effect in `base_currency` |
| `kind` varchar(16) | `normal, exchange, rounding, exchange_result, revaluation, closing`; CHECK **[neutral]** |
| `debit_memo`, `credit_memo` varchar(500) null | each side keeps its own line's memo |

Row CHECKs **[neutral]**, which make every row, and therefore every entry, balanced in its currency and in base amounts by construction:

```sql
CHECK (amount >= 0 AND base_amount >= 0 AND (amount > 0 OR base_amount > 0)),
CHECK (currency <> base_currency OR amount = base_amount),
CHECK (NOT (debit_account_id = credit_account_id
            AND COALESCE(debit_party_type, '') = COALESCE(credit_party_type, '')
            AND COALESCE(debit_party_id, '')   = COALESCE(credit_party_id, ''))),
CHECK (kind IN ('normal','exchange','rounding','exchange_result','revaluation','closing'))
```

Indexes: `(debit_account_id, entry_date)`, `(credit_account_id, entry_date)`, `(debit_account_id, currency, entry_date)`, `(credit_account_id, currency, entry_date)`, `(debit_account_id, debit_party_type, debit_party_id, entry_date)`, same for credit, `(ledger_id, debit_party_type, debit_party_id, entry_date)`, same for credit, `(ledger_id, entry_date)`.

Not expressible neutrally, kept in the application plus **[pg]** triggers plus invariants: append-only, accounts postable / not archived / currency / parties rules, period open, nothing behind the last close, ledger share lock inside the insert trigger, reversal mirrors exactly, `transfer_count` matches.

### 7.5 `accounting_transfer_sides` (view, read side)

```sql
CREATE VIEW accounting_transfer_sides AS
SELECT t.id AS transfer_id, t.entry_id, t.ledger_id, t.entry_date, t.seq, 'debit' AS side,
       t.debit_account_id AS account_id, t.debit_party_type AS party_type, t.debit_party_id AS party_id,
       t.credit_account_id AS counter_account_id,
       t.currency, t.amount AS amount, t.base_amount AS base_amount, t.debit_memo AS memo, t.kind
FROM accounting_transfers t
UNION ALL
SELECT t.id, t.entry_id, t.ledger_id, t.entry_date, t.seq, 'credit',
       t.credit_account_id, t.credit_party_type, t.credit_party_id,
       t.debit_account_id,
       t.currency, -t.amount, -t.base_amount, t.credit_memo, t.kind
FROM accounting_transfers t;
```

Signed debit-positive, exactly today's `accounting_lines` semantics, so `Balances`, `PeriodEnd`, the certificate and the invariants port with a table rename. PostgreSQL pushes `account_id` / `entry_date` predicates into both branches and uses the side indexes.

### 7.6 `accounting_balances` (new, only for `never_negative` accounts)

| Column | Notes |
|---|---|
| `account_id`, `currency`, `party_key` varchar(170) (`''` for none, else `type:id`) | PK; a non-null key keeps the unique index portable |
| `ledger_id` | |
| `amount` bigint | natural sign, units only (base amounts and amount-0 rows do not touch it) |
| CHECK `amount >= 0` **[neutral]** | |

Updated inside the posting transaction, rows touched in sorted key order (no deadlock between two posts): `INSERT ... ON CONFLICT (...) DO UPDATE SET amount = accounting_balances.amount + excluded.amount` (MySQL: `ON DUPLICATE KEY UPDATE`). The row lock serializes concurrent withdrawals; the CHECK failing is mapped to `InsufficientBalance`. It is a projection, not a source of truth: a new invariant `NeverNegativeBalancesMatch` recomputes it from transfers. This is the one deliberate exception to BEST_PRACTICES 13.1, and the only way to make a limit race-free without serializing the whole ledger.

### 7.7 Unchanged

`accounting_currencies`, `accounting_periods`, `accounting_period_balances` (still per account and currency, built from the view), `accounting_sequences`. Lock order stays ledger (share), counter, period; balances come last.

---

## 8. TigerBeetle and Formance: what is borrowed

| Feature | Decision |
|---|---|
| TB transfer row (debit account, credit account, amount) | **Adopted** as storage |
| TB `linked` chains | **Adopted** as the entry: all rows of an entry in one DB transaction, header `transfer_count` |
| TB `ledger` (currency partition; both accounts on the same ledger) | **Adopted** as one currency per row; both accounts must accept it |
| TB liquidity accounts for currency exchange | **Adopted** as the single exchange account (multi-currency, so one account, not one per currency) with generated rows |
| TB `id` idempotency with `exists_with_different_*` errors | **Adopted** as (source, purpose) + fingerprint + `IdempotencyConflict` |
| TB `code`, `user_data_*` | Covered by `purpose`, `source`, `meta` |
| TB `debits_must_not_exceed_credits` / `credits_must_not_exceed_debits` | **Adopted** as `never_negative` (natural sign, per currency and party): one flag instead of two that need the account type to read |
| TB `pending` / `post_pending_transfer` / `void_pending_transfer` / `timeout` | **Rejected** for the core. Pending amounts would be a third balance every report, close certificate and revaluation must handle; `timeout` makes the books change because a clock passed, which no general ledger should do. The clearing-account recipe (5.13) gives the same safety with ordinary entries, visible in the books, under the same close rules |
| TB `balancing_debit/credit` | **Rejected**: the amount would be decided by the DB at write time, which breaks the fingerprint and the app-side base conversion |
| TB `closing_debit/credit`, account `closed` flag | Covered by archived accounts |
| TB `imported` | Covered by `starts_on` and opening-balance entries (BEST_PRACTICES 8.8) |
| Formance postings (source, destination, amount, asset) | Storage shape matches; the **wording** is rejected (2.1) |
| Formance `@world` | Not needed: a typed chart has opening-balance equity and real bank accounts |
| Formance overdraft denied by default | **Rejected as a default** (bank overdrafts, P&L accounts, the exchange account legitimately go either way); opt-in per account |
| Formance asset notation `USD/2` | Already: currency code + decimals in the registry |
| Formance Numscript portions / `remaining` | Not in the core; see open question 9 |
| Formance revert | Same as `reverse()`; Formance can force a revert past overdraft rules, see open question 5 |

---

## 9. Misuse analysis: top ways to get it wrong

| # | Mistake | How the design prevents or surfaces it |
|---|---|---|
| 1 | **Full swap**: both sides inverted, still balanced | Plain verbs: the swap requires believing "a deposit decreases the user's balance". `preview()` and `Entry::journal()` show Dr/Cr for review; `never_negative` refuses withdrawals that would overdraw; domain invariants (e.g. user balances equal wallet holdings) catch the rest |
| 2 | **One side wrong** | Unbalanced, refused; the message lists each line with its Dr/Cr translation and the rule |
| 3 | **Negative amounts / sign juggling** | Amounts are positive; the verb carries direction; `baseAmount` is non-negative and takes the line's direction |
| 4 | **Mistyped base amount** becomes exchange profit | Caller's lines must balance in base (1 per foreign line tolerance) before any exchange row; the exchange account cannot be written as a line, so per-row balance cannot launder a typo |
| 5 | **Forgot the currency** on a USDT line, or gave a base amount in the wrong currency | Fixed-currency accounts refuse other currencies; a foreign line needs `baseAmount`; a base-currency line with a different `baseAmount` is refused; the cap `max_line_amount` catches six extra zeros |
| 6 | **Party on the wrong account** (put on revenue instead of the receivable) | Party binds to the line, not to a pair; `parties: required` refuses a missing party; `parties: none` (the default) refuses a stray one |
| 7 | **Duplicate posting** (double click, queue redelivery) | Unique (ledger, source, purpose); replay returns the entry with `wasRecentlyCreated = false`; different lines throw `IdempotencyConflict` |
| 8 | **Wrong idempotency key**: invoice as the source of two equal partial payments (silent replay), or a random purpose (no protection) | Docs and examples always use the causing document (`$payment`) as source; `purpose` accepts a backed enum so purposes are a closed set; `wasRecentlyCreated` lets callers assert a fresh write where they expect one |
| 9 | **Editing history**: update/delete a row, hand-build a "reversal", reverse twice, reverse a reversal | No public way to write transfers or claim a reversal; append-only model trait + [pg] triggers; unique `reverses_entry_id`; reversal-of-reversal blocked by a neutral composite FK; mirror checked in app and invariant |
| 10 | **Posting into the past**: closed period, behind the last close, or `asAdjustingEntry()` used to dodge `PeriodClosed` | Unchanged lock protocol and checks; the adjusting flag is documented as a privilege to authorize |
| 11 | **Reading the wrong number**: `balance($wallet)` read as rials when it is USDT, or vice versa | `balance()` returns a `Balance` with its `currency` named and both `amount` and `baseAmount`; the value across currencies is a separate `baseBalance()`. Residual risk: on an account without a fixed currency, `balance()` defaults to the base currency; recommend a fixed currency on every account that holds a foreign currency |
| 12 | **Overdrawing a user under concurrency** (two withdrawals at once) | `never_negative` with a locked projection row; the second one gets `InsufficientBalance` |
| 13 | **Posting outside the document's transaction** (orphan entry or document without entry) | Docs; `post()` joins the caller's transaction; async posting recipe unchanged (BEST_PRACTICES 7.5) |

---

## 10. What changes for callers

| Today | Proposed |
|---|---|
| `->debit($code, $amount, $party, $memo, $currency, $baseAmount)` | `->increase()` or `->decrease()` (param order: account, amount, party, currency, baseAmount, memo) |
| `->credit(...)` | same |
| `->exchangeGain()` / `->exchangeLoss()` | unchanged |
| `EntryDraft::TRADING`, `signedLine()`, `reversing()`, `DraftLine` | removed from the public API |
| `config('accounting.exchange.trading_account')` | `config('accounting.exchange.account')` |
| `defineCurrency($code, $scale)` | `defineCurrency($code, $decimals)` (named-arg rename only) |
| chart keys `requires_party`, `fixed_currency` | `parties`, `currency`; new `never_negative`, `contra` |
| `balance(): int` (base, or a currency if given) | `balance(): Balance` (one currency), `baseBalance(): int`, `balances(): BalanceList` |
| `statement()` one row per stored line | grouped per entry and party by default; `detailed: true`; `counterAccounts`, `change`, `debit`, `credit`, `balance` |
| `revalue` callback `(Account, currency, amount)` | adds `?Model $party` |
| models `Line` | `Transfer`; `Entry::lines` becomes `Entry::transfers`, plus `Entry::journal()` |
| table `accounting_lines` | `accounting_transfers` + view `accounting_transfer_sides` |
| deferred [pg] balance trigger | gone: balance is per-row CHECK |
| new | `preview()`, `partyStatement()`, `InsufficientBalance`, `InvalidEntry::$reason`, `accounting_balances` |

`post`, `reverse`, the period and year-end methods, `trialBalance`, `incomeStatement`, `nextNumber`, `verify`, `purgeLedger` keep their signatures. BEST_PRACTICES 2.2 must be rewritten: it currently recommends header + lines.

---

## 11. Open questions for the owner

1. **Verbs.** Accept `increase()/decrease()` as the only writing verbs, or also keep `debit()/credit()` for accountant-written entries? (Recommendation: verbs only; Dr/Cr on the read side.)
2. **Parties.** Default `parties: none` refuses a party on ordinary accounts. Do you want revenue by customer (analytics), which needs `optional`?
3. **Contra accounts.** Add the `contra` flag now (cheap while no data exists), or never support contra accounts?
4. **Balance read type.** OK to break `balance(): int` into `Balance` / `baseBalance()`? It removes the most likely misreading (11 in section 9).
5. **Reversals vs `never_negative`.** Should a reversal be allowed to drive a protected balance negative (the books must show the truth, and the user then owes you) or be refused? Recommendation: refuse by default, `reverse(..., allowNegative: true)` as an explicit, audited override.
6. **Pending holds.** Is the clearing-account recipe enough, or do you want sugar (`hold()`, `settle()`, `release()`) on top of it? No schema change either way.
7. **Existing data.** Is there any production data in `accounting_lines`? If yes, the migration converts each entry with the section 6 algorithm, keeps numbers, and stores `v2` fingerprints; if not, ship a fresh migration.
8. **Rounding tolerance.** Keep "1 per foreign line" (counted on lines as written, not on stored rows)?
9. **Splitting helper.** A largest-remainder `Split::proportionally(int $total, array $weights)` (Numscript portions) would keep callers' rounding inside the 1-per-line tolerance. Add it to the core or leave it to apps?
10. **Database scope.** Neutral constraints need MySQL 8.0.16+ for CHECKs. Is MySQL in scope at all, or PostgreSQL + SQLite (tests) only?
11. **Max rows per entry.** `seq` smallint caps an entry at 32,767 transfers (a 20,000-line payroll could reach it after pairing). Keep, or widen to int?
12. **Naming.** `exchange account` and `exchangeGain()` replace "trading" and "FX"; `never_negative` replaces TigerBeetle's two flags. Any names you would rather see?
