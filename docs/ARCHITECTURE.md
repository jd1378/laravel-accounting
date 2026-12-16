# Architecture

How the package implements [BEST_PRACTICES.md](BEST_PRACTICES.md), the decisions it makes, and where its limits are.

## Layout

```
config/accounting.php              connection, defaults for new ledgers (calendar, exchange account), caps, close policy, numbering, extra invariants
database/migrations/
  ..._create_accounting_tables     tables, row CHECKs, composite FKs, the accounting_transfer_sides view
  ..._add_accounting_database_guards   PostgreSQL triggers and the CHECKs that come with them (no-op on other drivers)
src/
  Accounting.php                   public API (also the Accounting facade)
  Posting/EntryDraft               the only public way to write: increase() / decrease() lines
  Posting/Poster                   the single writer: resolve sides, check, pair, lock, write, reverse, preview
  Posting/Pairer                   deterministic lines -> balanced transfers
  Posting/SystemEntry              internal entries (reversal, revaluation, year-end close)
  Holds                            place / settle / release on top of post()
  Allocation                       largest-remainder split
  Periods/PeriodManager            lock protocol, period rows, soft close / reopen / hard close + certificate (the only writer of period rows)
  Closing/PeriodEnd                revaluation, fiscal year-end close
  Currencies/CurrencyBook          currency registry (code + decimals)
  Periods/*Calendar                PeriodCalendar implementations
  Sequences/SequenceAllocator      gapless counters
  Reports/Balances                 balances, trial balance, income statement, statement
  Invariants/                      Invariant interface, checker, built-in checks
  Models/                          Eloquent models (read side; entries, transfers, certificate rows and periods refuse Eloquent writes)
  Console/VerifyCommand            accounting:verify
```

Dependency direction: `Accounting` -> `Poster`, `PeriodManager`, `PeriodEnd`, `Balances`, `SequenceAllocator`, `CurrencyBook`, `InvariantChecker` -> models and the query builder. Nothing depends on HTTP, queues or client sync. Posting rules for your domain (which accounts an invoice hits), currency conversion and sync all belong in **your** application; the application hands the ledger an `EntryDraft` of integers.

## Writing: lines in, transfers out

```
EntryDraft (increase/decrease lines)
  -> resolve      each line's side from its account's type (and contra flag); account and currency rules
  -> check        balance per currency and in base amounts; typo rules; exchange-account lines added
  -> pair         Pairer, per currency: sort lines by (side, account, party, amounts, memo); match debits to credits
  -> write        entry header + transfers, in one transaction, under the lock protocol
```

The `Pairer` runs two passes per currency, without multiplication. Pass A matches units: each transfer takes `min(debit units left, credit units left)` and `min(debit base left, credit base left)`, not a proportional share of base. Pass B matches base amounts left over (rounding, revaluation, exchange results, and the base of lines whose units were already matched) with `amount = 0`. So within one currency, lines at different rates can give a transfer that moves units at base 0 and a `normal` transfer with `amount = 0`; each line's totals are exact, and a single transfer row says nothing on its own. A property test checks, over random balanced inputs (some sharing one account between parties), that the transfers rebuild every line exactly, party included, and that no transfer is negative, empty or from a balance to itself. A null memo sorts apart from an empty one, so the stored memos do not depend on input order either. The greedy passes refuse an input they would have to pair with itself even where another pairing exists; `post()` never builds one: it refuses a balance that goes both up and down in one entry (same-direction lines on one balance stay separate lines, on the same side) and merges the exchange-account lines into one per currency.

The fingerprint is taken over the lines as written (direction, account, currency, amount, base amount for foreign lines, party, exchange results) and the adjusting flag, not over the transfers, so it does not depend on the pairing algorithm. Date, description, memos, meta and the actor are left out: a retry by another worker or user returns the entry with what its first post recorded. Each field is JSON-encoded, so no value can imitate a separator; text that is not UTF-8 is refused when the draft is built. System entries fingerprint their lines or transfers including each row's `kind`. A fresh post returns its entry with `wasRecentlyCreated === true`, a replay with `false`.

## Tables

| Table | Mutability | Notes |
|---|---|---|
| `accounting_currencies` | name mutable | code (2-10 upper-case letters or digits) and decimals (0..8), checked by the model on every create, never change; a currency can be deleted only while no ledger, account or transfer uses it (RESTRICT foreign keys); decimals are metadata, never used in arithmetic. One registry per database, shared by every ledger |
| `accounting_ledgers` | name and owner mutable; settings frozen once used | `base_currency` (IAS 21 functional currency) and `timezone` frozen once an entry exists; `starts_on` movable while no period is hard-closed, never past an entry; `calendar` and `fiscal_year_start_month` frozen once a period row exists; `exchange_account` frozen once it holds a transfer, and only an account without transfers becomes it (see "Ledger settings") |
| `accounting_accounts` | name, parent, archived_at, `revaluable` mutable | code, type and ledger immutable; never deleted (archive it; only a purge removes accounts); `is_postable`, `parties`, `fixed_currency`, `contra` frozen once used, `never_negative` may still be turned on (never off); parent is a group of the same ledger and type, no cycles, at most 64 levels counting a moved subtree, and stays a group while it has children; only assets and liabilities are `revaluable` |
| `accounting_periods` | open <-> soft_closed; open or soft_closed -> closed (a soft close is optional); written by `PeriodManager` only | `[starts_on, ends_before)` and identity immutable, no overlap; records the latest soft close, the latest reopen and the hard close, each with its actor (a reopen keeps the soft close it undid); on PostgreSQL each transition stamps its own time from the database clock (UTC, taken once the ledger lock is held, which every transition takes, a raw one included) and every other record stays as it was (a raw transition that sets neither the time nor the actor records no actor, rather than the previous one); closed is final; on PostgreSQL a raw delete is allowed only for an open period with no soft close or reopen on record (that record is the only close history kept) |
| `accounting_entries` | append-only | idempotency key `(source_type, source_id, purpose)` (100, 128 and 64 characters, checked by `EntryDraft`), `transfer_count`, `fingerprint`, `reverses_entry_id` (same ledger, by foreign key), `is_reversal`, `is_adjustment`; `created_at` is the recorded time in UTC to the microsecond, on PostgreSQL from the database clock at the insert (after the locks: a later number never gets an earlier time while the database clock does not step back), elsewhere from the writer |
| `accounting_transfers` | append-only | debit side (account, party, memo), credit side (same), `currency`, unsigned `amount` and `base_amount`, `kind`, denormalized `ledger_id`, `entry_date`, `base_currency` |
| `accounting_transfer_sides` | view | each transfer as two signed rows: debit `+`, credit `-`, with account, party and memo. It has no counter-account column: a row's pairing partner carries no meaning. Every read goes through it |
| `accounting_period_balances` | never updated; deletable only while its period is not closed (or by a purge) | per account, currency and party: `net_amount`, `base_debit`, `base_credit`, written at hard close (which first clears stray rows of the not-yet-closed period); a raw insert or delete share-locks its period, so it cannot slip past a close in flight |
| `accounting_balance_locks` | version bumped on every guarded decrease | one row per (account, currency, party) of a `never_negative` account that was decreased; a lock that serializes the check, never read for a value |
| `accounting_sequences` | counter | `(ledger, series, scope)` |

**One vocabulary everywhere.** `amount` always means "how much of this row's `currency`"; `base_amount` always means "its effect on the books in the ledger's base currency". The draft API uses the same pair (`increase($code, $amount, currency:, baseAmount:)`), and `Balance` returns both.

**Times and dates.** Recorded times (`created_at` on entries and periods; `soft_closed_at`, `reopened_at`, `closed_at` on periods; `archived_at` on accounts) are stored as UTC wall time in datetime columns on every driver (not MySQL `TIMESTAMP`, which converts through the session's time zone and ends in 2038), and read back as Carbon instants in `app.timezone` (`Support\UtcDateTime`). Ledger and account `created_at` / `updated_at` are ordinary Laravel datetimes. Accounting dates (`entry_date`, `starts_on`, `ends_before`) serialize as `Y-m-d` in `toArray()` / `toJson()`, whatever the app timezone.

**Ids.** ULIDs, lower-case everywhere (as Laravel's `HasUlids` makes them; sortable, safe to expose); transfers use a big integer id. Party balances are keyed `type:id`, so a party's morph type may not contain `:`. Polymorphic references (owner, source, actor, party, `soft_closed_by`, `reopened_by`, `closed_by`) are `(type, id)` string pairs, so integer, UUID and ULID keys all work.

**Models take no request input.** `Ledger`, `Account` and `Period` allow mass assignment of their columns, ledger and owner included: build ledgers with `createLedger()`, accounts with `seedChart()` (or the model, for a name, parent, archive or rule change), currencies with `defineCurrency()`, and check in your application that the user may touch the ledger in question. Never pass request input to `create()` or `update()`.

## Rule -> implementation

| Rule (BEST_PRACTICES section) | Application | Database | Invariant |
|---|---|---|---|
| Every row balanced (2.1) | `Pairer` | CHECKs `accounting_transfers_amounts_check`, `_base_check`, `_sides_check` (pgsql, mysql) | `EntriesAreWellFormed` |
| Entry complete, nothing added later (10.2) | transfers written once in `Poster::write` | `accounting_transfers_insert_guard` refuses a `seq` outside `1..transfer_count`; deferred `accounting_entries_complete` counts them at commit (pgsql) | `EntriesAreWellFormed` |
| Balanced per currency and in base amounts (4.5) | `Poster::resolve` | follows from the row rules | `EntriesAreWellFormed` (every row); `LedgerBalances` only guards the view, which balances by construction |
| Same ledger, same date, right base currency (11) | queries scoped by ledger | composite FKs to entries, accounts and ledgers (all drivers) | `TransfersMatchTheirAccounts` |
| Account rules per side: postable, fixed currency, party rule (3.3) | `Poster::assertUsable` | `accounting_transfer_side_ok` in the insert guard (pgsql) | `TransfersMatchTheirAccounts` |
| Exchanges through the exchange account (4.5) | `Poster::resolve` adds and merges the lines on the ledger's `exchange_account`; refuses direct use | n/a | `TransfersMatchTheirAccounts` (no `normal` row on it) |
| Soft close: adjustments only (8.1) | `periodForPosting(..., adjustment)` | entry guard | n/a |
| Append-only (6.1) | `AppendOnly` model trait (no Eloquent create, update or delete: the package writes these rows through the query builder) | on PostgreSQL, `accounting_refuse_change` triggers; `TRUNCATE` refused; a migration rollback is refused while a ledger exists (outside tests; `migrate:fresh` and `db:wipe` bypass it, see "Production database setup"). Elsewhere only the models and the invariants | `ClosedPeriodsUnchanged`, partly: it compares each closed period's entry count and per (account, currency, party) totals with its certificate. An edit that keeps those (a description, source, actor, memo or `created_at` rewritten, a date moved inside the period, a transfer moved between entries) and any well-formed edit of open rows are not detected |
| Account identity and posting rules immutable, valid hierarchy (3.2, 3.3) | `Account::booted` (a rule change only under READ COMMITTED, in a transaction holding the account row `FOR UPDATE`; a parent change in a transaction that share-locks the new ancestors) | `accounting_accounts_guard` (same) | `TransfersMatchTheirAccounts` (type, parties rule and `revaluable` of each account, where SQLite has no CHECK) |
| Period transitions, identity and bounds (8.1-8.5) | `PeriodManager` only, under the ledger lock; the `Period` model refuses every Eloquent write | `accounting_periods_guard` (transitions, certificate, no overlap, no reopen behind a hard close) | `ClosedPeriodsUnchanged`, `EntriesWithinTheirPeriod` |
| Ledger settings frozen once used (4.1, 5.2) | `Ledger::booted` (a change only under READ COMMITTED, in a transaction holding the ledger row `FOR UPDATE`, so a posting in flight is waited for and seen) | `accounting_ledgers_guard` (same) | `EntriesWithinTheirPeriod` (period rows against the ledger's calendar, entries against the books start) |
| Idempotency (7.1-7.3) | `Poster::idempotently` find / catch unique / fingerprint | unique `(ledger_id, source_type, source_id, purpose)` | n/a |
| Reversal once, never chained, mirrored, never dated before its original (6.2) | `Poster::reverse` (from the stored entry of the ledger named, never the caller's model); `EntryDraft` refuses the package's source types (`postSystem()`, which skips the draft and account checks, is private to `Poster`; `PeriodEnd` reaches it the way `Holds` reaches `EntryDraft::forHold()`) | unique `reverses_entry_id`; FK `(reverses_entry_id, ledger_id, reversed_is_reversal) -> (id, ledger_id, is_reversal)` with a CHECK forcing `reversed_is_reversal = false` (the CHECK on pgsql and MySQL; the FK on every driver, skipped while a column is NULL, so on SQLite, which has no CHECK, a raw row with `reversed_is_reversal` NULL escapes it) | `ReversalsMirrorOriginals` (transfer by transfer, the date order, the reversal flags, reversals of reversals, of entries outside the ledger, of year-end closes and of hold entries) |
| Never-negative balances (12) | `Poster::lockNeverNegative` + check after write, on the entry's date and every later one | n/a (an `accounting_balance_locks` row serializes the check) | `NeverNegativeBalances` (today and every later date) |
| A holding leaves at its carrying value (4.5) | the caller's base amounts (`Holds::settle()` requires the paying asset's as `paidBaseAmount` on a foreign hold) | n/a | `EmptyHoldingsCarryNoValue` (foreign balances of non-revaluable assets and liabilities with no units but a base value) |
| Close lock protocol (8.2) | ledger `FOR SHARE` in `lockForPosting`, `FOR UPDATE` in soft close, reopen, hard close, revaluation, year-end close and purge | entry guard takes the ledger and its period `FOR SHARE`; a soft or hard close (raw too) takes the ledger `FOR UPDATE` and writes a new version of its row, so a REPEATABLE READ posting with an older snapshot fails to serialize; a hard close is refused outside READ COMMITTED. A raw close should lock the ledger `FOR UPDATE` before updating the period, as the package does: otherwise it holds the period row first and can deadlock with a posting in flight into that period (one of the two is aborted) | n/a |
| Nothing behind the last close (8.3) | `periodForPosting` | entry and transfer guards | `ClosedPeriodsUnchanged` (also reports a period un-closed by a bypass: not closed, yet carrying a close record or certificate rows, which it still compares) |
| Close readiness (8.5) | ended; sequential (config: every period since the books start has a row that does not block, checked read-only); a period past a fiscal year's end waits for that year's close | closed period frozen | n/a |
| Certificate (8.4) | `PeriodManager::certify` (streamed: no period's totals are held in memory); a hard close stores the same totals and hashes the rows as stored, without summing the period again | `period_balances` never updated, no rows added to a closed period; closing (open -> closed) is refused unless the entry count and certificate rows equal what the period's transfers sum to; periods are created open | `ClosedPeriodsUnchanged` |
| Gapless numbering (9) | `SequenceAllocator` row lock, in-transaction only, when `numbering.enabled` (see "Gapless numbering, off by default") | unique `(ledger_id, number)`; counters only move forward (no rewind, delete or `TRUNCATE` outside a purge) | `NumbersAreGapless` |
| Dates are dates (5.2) | `Y-m-d` strings; entries written via query builder | `date` columns; transfer date = entry date by FK | `TransfersMatchTheirAccounts` |
| Books start, future cap (5.4) | `periodForPosting`; periods before the start are never closed; `max_future_days` on every date a caller chooses (posting, explicit reversal date, an early year-end close); a revaluation is never dated after today | entry guard (start) | `EntriesWithinTheirPeriod` |
| Derived balances, roll-forward (13) | `Balances::sums` for balances, the trial balance and statements; revaluation, the year-end close, the hard close's year check and hold outcomes scan the history they need | n/a | `ClosedPeriodsUnchanged` |
| Purge escape hatch (6.5) | `Accounting::purgeLedger` (locks the ledger first; a ledger already gone is refused) | `accounting.purge_ledger = <id>`: DELETE of that ledger only. At commit every entry, transfer, account, counter and period ever closed, soft-closed or reopened that was deleted must have left with its whole ledger, and a closed period that stays must still hold a certificate equal to its entries (checked whatever the flag says by then): that is the guarantee. Inserts of that ledger's rows are refused while the flag is set, which only fails earlier | n/a |

## Decisions

### Lines to write, transfers to store

See BEST_PRACTICES 2.1 and 2.2. The public API has exactly one way to write a line (`increase` / `decrease`); there is no `debit()` / `credit()`, no way to write a transfer or to choose a pairing. The pairing carries no meaning, and nothing that reads the books depends on it: the view has no counter-account column, a statement reads counter-accounts from the whole entry, and a detailed statement shows one line per line as written (the entry's sides summed per side, currency, party and memo), however many transfers stored it. Integrators reconcile and allocate against entries (or `(entry, account, party, currency)`), never against a transfer id or `seq`. `Transfer::debitAccount()` and `creditAccount()` name the stored row's two accounts, not "from" and "to".

### Accounts

The code is the account's stable key: postings name it, the fingerprint holds it, and it never changes (rename with `name`). The type never changes either, since every report that ever included the account would change with it. The posting rules (`is_postable`, `parties`, `fixed_currency`, `contra`, `never_negative`) are frozen once the account has a transfer: each decides which rows are valid or which side "up" is, so a change would make history violate the new rule or read with the wrong sign. `never_negative` is the one exception in one direction: turning it on only guards postings from then on, so it is allowed after use (balances already below zero are left to `NeverNegativeBalances`); turning it off is not. `revaluable` stays editable: it decides only what the next revaluation measures, never how a stored row reads. `contra` flips the side of "up", the natural sign in reports and the never-negative side; it does not link the account to the one it offsets (roll the two up by their debit-positive `net`, see "Known limits"). Holds and retained earnings refuse a contra account.

### Ledger settings

A ledger stores every setting that gives its rows their meaning: base currency, timezone, books start, calendar class, fiscal year start month and exchange account. Config only supplies the defaults `createLedger()` copies, so two tenants can use different calendars or charts, and a config change never splits an existing ledger's history (a period stored under one fiscal-year start, the next under another; an old exchange account left writable). Each is frozen once something depends on it, enforced by `Ledger::booted` and the PostgreSQL ledger guard:

- base currency and timezone, once an entry exists (every amount and date reads in them);
- the books start may move while no period is hard-closed, and never past an entry, so a start set years too early or too late is fixable until the first hard close;
- calendar and fiscal year start, once a period row exists (period rows store the bounds the calendar computed);
- the exchange account, once it holds a transfer (until then a typo in the code can be fixed).

Numbering (`numbering.enabled`, `numbering.series`) stays in config: a fiscal year keeps the numbering its first posting had, so a change applies from the next year with no posting (see "Gapless numbering, off by default").

### An account cannot go both up and down in one entry

Per currency and party. Otherwise the pairing could produce a transfer from an account to itself, and "up 100, down 40" is almost always a mistake for "up 60". Net it, or post two entries. The `Pairer` refuses to pair a balance with itself too, so an internal entry that breaks the rule fails with `InvalidEntry`. Moving one account's money between two parties is allowed. An `Account` model given to a draft must belong to the ledger posted to (codes repeat across ledgers).

### Never-negative, without a stored balance

**The check.** A posting that decreases a `never_negative` balance claims and locks one `accounting_balance_locks` row per (account, currency, party), in sorted order (see "Lock order"). It writes, then derives the balance (which now includes itself and every committed entry) at the end of the entry's date and of every later date that has rows, and throws `InsufficientBalance` if any is below zero; the transaction rolls back. So a deposit dated ahead (up to `max_future_days`) does not fund a withdrawal today, and a backdated decrease cannot overdraw the days between its date and a later deposit. The exception carries the account code, currency, party and the lowest balance found. Rows without a party are their own balance, separate from each party's. Different users never wait for each other's balance locks; with gapless numbering on (off by default), every posting of a ledger-year still waits on the counter (see "Gapless numbering, off by default").

**The lock.** One upsert that always writes the row (`INSERT ... ON CONFLICT DO UPDATE SET version = version + 1`), never `DO NOTHING` (it takes no lock on a row that exists, so two withdrawals would not wait for each other) or `SELECT ... FOR UPDATE` alone (it finds no row to lock on a wallet's first withdrawal). And under REPEATABLE READ a withdrawal that committed after this transaction's snapshot, even the one that created the row, then raises a serialization failure (retry) instead of letting the check read a stale balance. Two transactions that each post several entries can still deadlock on each other's balance locks, and the database aborts one to retry. (With numbering on, entries of one fiscal year are serialized by its counter instead; across two years the counters themselves can deadlock.)

**Not for busy shared balances.** Each check re-sums the balance's rows since the last hard close while holding its lock, so its cost grows with every posting: small for one user's wallet, about 80 ms at a million rows for one balance that every posting decreases. A stored running balance would make the check constant, but it is a second copy of the truth that can drift, and it would still make every posting to that balance wait in line. So the flag is for balances owned by one party. The package does not refuse it elsewhere, because a quiet account without a party (a petty cash box) is a fair use, and it cannot know which account will be busy.

**Which entries skip it.** Ordinary postings are checked; the package's own entries are not, each for a reason (BEST_PRACTICES 12):

- a reversal: a deposit charged back after the user spent it really did leave them owing, and the books must say so;
- a revaluation: it moves no units, and the limit is on units;
- the year-end close: it moves value between revenue, expense and equity accounts only.

`NeverNegativeBalances` lists every balance below zero today or on a later date.

**Rule changes racing postings.** Postings share-lock the accounts they read rules from, so on PostgreSQL a concurrent rule change under READ COMMITTED either waits and is refused by the trigger, or is seen. A share lock does not make a REPEATABLE READ update fail to serialize, and its snapshot could miss a first posting committed meanwhile, so a rule change outside READ COMMITTED is refused (the model and the trigger). The model's check takes the account row `FOR UPDATE` inside the change's transaction first, so on MySQL too it waits for a posting in flight, sees its transfers, and keeps new postings out until it commits; SQLite has no row locks, but its single writer makes the racing write fail with a busy error rather than pass. The ledger's settings are guarded the same way (`Ledger::booted`, the ledger row).

### Holds are entries

`Holds` is a thin helper over `post()`:

- **Model.** Place = liability to liability (user balance to pending); settle = pending and the paying asset both down; release = back. Only liability accounts take holds (money owed to someone), and `from` must be `never_negative`, so a hold can never exceed what the user has. On the held account the party is the held document, not the user (the user stays the party on `from`): each hold is its own (account, currency, party) balance, which a revaluation re-measures apart (IAS 21.23). The document must fit a party: a key of at most 64 characters (the party column; the source key may have 128) and a morph type without `:`. Do not mark the held account `never_negative`: outcomes are exact anyway, and every hold would leave a lock row behind.
- **Outcomes.** Settle and release share the purpose `hold_end`, so the unique idempotency key makes them mutually exclusive; the loser gets `InvalidEntry`, and a retry of the same outcome with the same values replays it. An outcome takes the hold's balance out whole: its units, which must be exactly the hold's (anything else posted under the document is refused: other units of the hold's currency, or any balance in another currency), and all of its base value, so it leaves no base value without units.
- **Base values.** `place()` writes the caller's `baseAmount` on both sides: the carrying value of the held units on `from`. A foreign-currency settle requires `paidBaseAmount`, the paying asset's own carrying value of the units paid under the application's cost formula; the difference to the hold's carrying value is the realized result, declared in the same entry (`exchangeGain()` / `exchangeLoss()`). Defaulting it to the hold's value would misstate an asset carried at another value, with no way to correct it later (below). Both amounts are part of the fingerprint: keep them with the document, so a retry passes the same values. A release returns the units to `from` at the hold's carrying value.
- **Never reversed.** A hold's entries are never reversed (`CannotReverse`, and `ReversalsMirrorOriginals` reports a raw one): undoing a placement or reopening an ended hold would have to account for every revaluation and backdated row since. Cancelling is `release()`; a payout that failed after `settle()` is posted by the application as its own entry back to the user's balance, and a new hold on a new document retries it.
- **Locking.** An outcome locks the placement row, not the held account: locking the account would make every placement and outcome of every user on it wait in line, to guard against an application posting under a held document, which it should not do. So a posting under the document, or a reversal of a revaluation that re-measured it, that commits while an outcome reads the balance can slip past the check; an application that posts under held documents serializes those postings with the outcomes by locking the document row in both transactions (README).
- **Revaluation timing.** A run dated before an outcome but written after it (the period closed a few days late), or reversed after a hold it re-measured ended, leaves its re-measurement on the document with no units until the next run clears it: the general rule for a revaluable balance relieved around a run, which `EmptyHoldingsCarryNoValue` leaves to the next run. Run a period's revaluation before ending holds in the next one.
- **Dating and scale.** Every hold entry is dated today in the ledger's timezone. Each hold is one more balance: one more certificate row in its period and one more line in each revaluation until it ends.
- **Reserved purposes.** `hold` and `hold_end` belong to `Holds`: `EntryDraft` refuses them, and the factory that accepts them is private to `EntryDraft` and reached only from `Holds`, so an application entry cannot pass for a placement or an outcome (short of reflection). `place()` replays only a hold that is still held: on a document whose hold has ended it throws `InvalidEntry`.

### Lock order

Every writer takes its locks in this order:

1. the ledger row: `FOR SHARE` by postings, hold outcomes and period preparation; `FOR UPDATE` by soft close, reopen, hard close, revaluation, the year-end close, purge and a ledger settings change (a close, or a reopen, with nothing to do returns the period without the lock, so a scheduled re-run does not stall postings);
2. the accounts of the entry: `FOR SHARE` by postings (`FOR UPDATE` by an account rule change, which takes no ledger lock);
3. the entry a reversal mirrors, or the placement a hold outcome ends: `FOR UPDATE` (an outcome takes the placement before the accounts);
4. the number counters: the year lock (series `-`) on a fiscal year's first posting, then the series counter;
5. the period row: read, or created; creating one takes the per-ledger period advisory lock (the PostgreSQL period guard; below);
6. the balance locks, in sorted order.

Pre-create period rows with `Accounting::preparePeriods()` from a scheduled job: postings then only read period rows, and two transactions that each post into several new periods cannot deadlock on each other's uncommitted period rows. Two transactions that post into two fiscal years in opposite orders can still deadlock on the counters; the database aborts one, and the caller retries (see "Retries").

**Row locks, and one advisory lock.** The posting/close protocol uses row locks: portable (MySQL `LOCK IN SHARE MODE`; SQLite serializes writers anyway), visible in `pg_locks`, and free of hash collisions. The one exception is the PostgreSQL period guard: inserts of one ledger's periods take turns on `pg_advisory_xact_lock(hashtext('accounting_periods'), hashtext(ledger_id))`, so the overlap check sees a racing insert once it commits. Its two-key form keeps it apart from an application's single-key advisory locks, a hash collision between two ledgers only adds waiting, and every path that creates a period holds the ledger lock first, so it sits at step 5 above. The cost of the ledger lock: a close waits for in-flight postings of that ledger, and a ledger row cannot be updated (renamed) while postings run.

**Waiting for the ledger.** A close, revaluation, year-end close or purge waits for the ledger `FOR UPDATE`, and on PostgreSQL new postings can keep taking `FOR SHARE` ahead of it, so on a ledger that is never idle it can wait a long time. Keep posting transactions short (no network calls inside them), run period-end jobs off-peak, and bound the wait yourself if you need to: `DB::statement("SET lock_timeout = '5s'")` on the session before the call makes it fail with SQLSTATE `55P03`, to retry later.

### Isolation: READ COMMITTED for postings on MySQL, and for every operation that reads after a lock

| Operation | Isolation required |
|---|---|
| Posting on PostgreSQL | any; REPEATABLE READ works but fails to serialize more often (below) |
| Posting on MySQL / MariaDB | READ COMMITTED (refused otherwise) |
| Creating a period row (also by a posting) | READ COMMITTED |
| Soft close, reopen, hard close, revaluation, year-end close, ending a hold, reversing a revaluation | READ COMMITTED |
| Changing an account's posting rules or a ledger's settings | READ COMMITTED |

These refuse other levels with `LogicException` (on PostgreSQL the triggers refuse a raw close, period insert or rule change too). Each reads something after waiting for a lock, which a REPEATABLE READ snapshot predates: a close reads period state and balances after the ledger lock; a hold outcome reads the hold's balance after locking the placement; reversing a revaluation looks for a later revaluation under the ledger lock `revalue()` holds exclusively; a period insert's overlap check must see periods other writers committed; a rule or settings change must see a first posting committed meanwhile. Create periods ahead with `preparePeriods()` when postings run under REPEATABLE READ.

On PostgreSQL under REPEATABLE READ the never-negative check, the gapless counter and a posting whose snapshot predates a soft or hard close of any period, a revaluation or a year-end close stay correct but fail with serialization errors to retry (each of those writes a new version of the ledger row, which every posting share-locks; the entry guard also locks its own period row). MySQL has no triggers and raises no such error, so its period checks would read a stale snapshot (and write into a period closed after it) and its never-negative check a stale balance: every MySQL posting is refused outside READ COMMITTED. The check there is best effort: it reads `@@session.transaction_isolation`, which a one-shot `SET TRANSACTION ISOLATION LEVEL` without `SESSION` may leave unchanged, so set the level on the connection.

### Idempotency and retries

**Fingerprint excludes date and text.** A retry across midnight or with a reworded description is still a retry. Two genuinely different postings of the same source and purpose with identical lines but different dates would be treated as one: give them different purposes (`fee-2026-02`) or sources. **Reversal is idempotent per original.** Its key is `('accounting_entry', original id, 'reversal')`, so reversing twice returns the first reversal (with its original reason). The source type is a fixed string, so apps that enforce a morph map need no entry for `Entry`.

**The race path needs READ COMMITTED.** After a unique violation the poster re-reads the winning entry. Under REPEATABLE READ (a caller's outer transaction on PostgreSQL) the winner is invisible to the snapshot, so the original `UniqueConstraintViolationException` is rethrown and the caller must retry its transaction.

**Retries.** Laravel raises a concurrency failure as `DeadlockException` only inside a nested transaction; an outermost transaction rethrows the database's `QueryException`. So retry the whole transaction on a `QueryException` with SQLSTATE `40001` (serialization failure) or `40P01` (deadlock), on `DeadlockException`, and on a `UniqueConstraintViolationException` raised under REPEATABLE READ. `DB::transaction($callback, attempts: 3)` retries a deadlock for you, but not a serialization failure raised inside a package call: the call is a nested transaction, whose `DeadlockException` loses the SQLSTATE, and Laravel's detector does not know the message. Retry that one around `DB::transaction()` (README, "Transactions, isolation and retries").

### Reversal dating

By default a reversal is dated on the original's date while that period is open (the period then shows the truth), otherwise today in the ledger's timezone. Pass `$date` to choose another date the periods accept, never before the original's (reports in between would show the undoing of an event that had not happened yet). A reversal always mirrors the original's accounts, so reversing a prior-year revenue or expense entry goes through the current year's P&L. That is right for an immaterial error. A **material prior-period error** (IAS 8.42, ASC 250) is not a reversal: post an ordinary entry in the current open period against opening retained earnings and the affected balance-sheet accounts (purpose e.g. `prior_period_adjustment`), and restate comparatives in your reports (BEST_PRACTICES 6.2). `reverse()` takes the ledger, like every other write, and refuses an entry of another ledger: an id looked up without a tenant filter cannot reverse another tenant's entry.

### Soft close, then hard close

**Lifecycle.** `softClosePeriod()` stops ordinary postings while drafts marked `->asAdjustingEntry()` (accruals, audit adjustments, revaluation, the year-end close) still post. `reopenPeriod()` undoes a soft close, and also reopens every later soft-closed period (also when the period named is already open or has no row yet), so a soft close never sits after an open period. Soft-closing a hard-closed period is refused. `hardClosePeriod()` is final and certifies. `postYearEndClose()` only posts the closing entry; it locks no period, but the year's last period is hard-closed only after it (the closing entry is dated inside that period).

**Order.** With `sequential_close` on (the default), a soft close needs every period from the books start up to it soft- or hard-closed, and a hard close needs them hard-closed. A month nobody posted in has no row; it blocks too, so it cannot be skipped by its absence (close it, which creates its row). The check only reads. With `sequential_close` off, a close does not look at earlier periods, and a period's `status` no longer tells whether it takes postings: closing May freezes an open-status April behind it. Ask `PeriodManager::accepts()` instead.

**Record.** The period rows keep only the latest soft close and the latest reopen with their actors and times (a reopen leaves the soft close it undid on record), and no reason. Keep the full history with the why, and the periods a cascade reopened, in your application's audit log, written in the same transaction as the call (BEST_PRACTICES 8.5, 19.2).

**Authorization and cadence.** Who may post adjustments is your application's decision. That includes `reverse()` of an adjusting entry: its reversal is adjusting too and keeps the original's date while that period is only soft-closed, so it changes a soft-closed period without any `->asAdjustingEntry()` call; gate it with the same permission. Every close, reopen, reversal, revaluation and year-end close takes an optional actor (scheduled jobs run them too): pass the user for every human action, or the record says nobody. The usual cadence: soft-close each month a few days after it ends, revalue, post the year-end close, then hard-close once the year's audit is done.

### Books start and period rows

Every ledger has a books start (`starts_on`, required by `createLedger()`): no entry is dated before it, so a typo decades back cannot open a period every later close must close first, and no period wholly before it is ever closed. A start set too early is the same trap in reverse (every empty month since must be closed first): move the start while no period is hard-closed. `preparePeriods()` creates no rows before the books start or behind a close.

### Currencies: the application converts, the ledger stores integers

A line in another currency carries its `amount` (minor units of that currency) and its `base_amount`. The ledger never sees a rate. This keeps decimal arithmetic, rate sources and rounding policy in one place: yours. The ledger still enforces balance in base amounts and per currency, adds the exchange-account lines, and absorbs conversion rounding (below); anything more is refused.

**Mistyped base amounts are refused beyond the rounding tolerance.** Before any exchange line is added, the caller's lines must pass two rules:

- the whole entry balances in base amounts within 1 per foreign line that moves units, pooled over the entry, exchanges included (an exchange result earns no tolerance);
- each currency whose units net to zero balances in base amounts within 1 per line of that currency that moves units.

Unbalanced units must span at least two currencies (an exchange). The ledger never sees a rate, so it cannot tell rounding from a typo of the same size: a mistype within the tolerance (up to N on N such lines, all of it possibly on one line) is booked on the exchange account as rounding or as part of the exchange. Units unbalanced in two currencies whose base amounts balance are, by definition, an exchange at the rate those base amounts state, so a mistyped unit amount in a two-currency entry is booked as one; `preview()` shows it, check it there. A realized difference at settlement goes on an explicit `->exchangeGain()` / `->exchangeLoss()` and must be carried exactly: where that currency's units net to zero, by the base amounts of its lines (they must differ by exactly it, in its direction); where they also move (the result is folded into the exchange row), the whole entry's base amounts and results must balance with no rounding tolerance. Otherwise the exchange row would rewrite it, so it is refused. A disposal or settlement relieves the holding at its carrying value (its share, under the application's cost formula, for part of it) and declares the difference: a decrease at today's value would leave the gain on the asset (`EmptyHoldingsCarryNoValue` reports one left with no units on a non-revaluable account). `max_line_amount` caps each line's base amount, before pairing can split it.

### The exchange account

**What it is.** The ledger's `exchange_account` (BEST_PRACTICES calls it the trading account) nets every exchange, absorbs conversion rounding, takes realized exchange results and is the counter-account of every revaluation. It is never written directly: a line on it is refused. It must exist in the ledger and be a postable revenue or expense account that takes every currency (no `fixed_currency`), does not require a party, is not `never_negative`, not revaluable and not archived; that is checked whenever it is used. Two rules keep it from a state no change could undo: `never_negative` cannot be turned on for it (it could not be turned off again, and a used exchange account stays the exchange account), and an account with transfers cannot become it (its ordinary rows would read as direct writes). Revenue or expense, so its base balance is a result the year-end close sweeps.

**Position.** Its stored (debit-positive) units per foreign currency, negated, are the open position in that currency only while no revenue, expense or equity line is booked in that currency: such lines net within their own entry, so no exchange row records them. In general the position is the sum of the asset and liability units in that currency. `balance()` returns the natural sign, credit-positive on a revenue-type account, so there its units are already the position.

**Result.** Its base balance across all currencies is the exchange result (realized and unrealized together) since the last year-end close, provided holdings leave at their carrying value and only real currencies reach it. Revaluing a fair-valued crypto holding, or settling a crypto hold at a carrying value other than the hold's, books fair-value changes there too: take them out before disclosing the balance as an IAS 21 figure, with the recipe in BEST_PRACTICES 4.5 ("Disclosing the exchange difference"). Separating realized from unrealized per holding needs open-item matching.

**Causes.** Each row carries a `kind`: `exchange`, `rounding`, `exchange_result`, `revaluation`, and `closing` for the year-end close's sweep. `revaluation` and `closing` rows are reliable causes: a revaluation row carries the revalued currency and no units, and `closing` rows are the sweep (leave them out of a query over a closed year, as `incomeStatement()` does, or the year nets to zero). `exchange` rows hold each leg's gross base value, so only an entry's rows summed across currencies are a result. The account has one row per currency per entry, so an explicit exchange result in a currency whose units the same entry also exchanges is folded into that currency's `exchange` row (its base amount is kept, its cause is not): post the realized result in its own entry when the split matters.

**Non-currency holdings.** A disposal gain on a non-currency holding belongs on its own base-currency revenue or expense line, not on `exchangeGain()`. Where the holding's units net to zero in one entry (a crypto-denominated payable paid in the same crypto), a base-currency line would leave the base currency unbalanced and the crypto's base gap undeclared, so both are refused: book it in two entries through a base-currency clearing account (README, "Several currencies"). An impairment of a holding at cost moves no units: it goes to a base-currency accumulated impairment (contra) account.

**Year end.** The year-end close sweeps it into retained earnings like any revenue or expense account, per currency: a foreign row moves only its base value and keeps its units, a base-currency row moves its units with it (they are equal). After a close its base-currency units no longer mirror the open positions, and the base balance of one currency alone is neither a result nor a carrying value: read the result with `baseBalance()` and positions from the asset and liability units.

### Revaluation and year-end close are re-runnable and locked

Each run reads balances and posts under the ledger's exclusive lock, so nothing lands in between. It posts only what is still left (a supplementary entry with purpose `revaluation:2`, `year_end_close:2`, ...), and nothing when nothing is left, so a retry or a late adjustment is handled without conflicts. An unchanged re-run returns the latest run that still stands (null if none), so a no-op and a fresh run look alike: compare the returned entry's id to tell them apart.

Revaluation:

- dated on or before today: the closing rate of a later date is not known yet, and an ordinary posting dated before the run but written after it would leave the run's re-measurement on units already gone by its date;
- not dated before a run that still stands (a run stands from its date until its reversal's date: one reversed on its own date never stood, one auto-reversed on a later date stood in between), nor before a later reversal of an earlier run (that reversal would undo, on its own date, a difference the new run measured against);
- the callback takes each balance's units signed debit-positive (negative for a credit balance such as a liability) and returns a target of the same sign, or 0; another sign, or a value for no units, is refused (`InvalidEntry`): a magnitude would book about twice a liability as a gain. It runs under the lock: have the rates ready;
- reversing one: refused while a later run stands on or after the reversal's date, so undo several runs newest first. Being adjusting, its reversal keeps its date while that period is only soft-closed, so a redo on the same date sees it.

Year-end close:

- a year closes only after it ends (unless `allow_early_close`), into a postable, unarchived, non-contra equity account open to every currency, without a required party, that may go negative (a loss would leave a `never_negative` one reported for good, so the flag cannot be turned on for an account a year was closed into); every run of a year closes into the same account, which each run records in its entry's `meta` (`retained_earnings`), since a run that nets to zero has no row there;
- years close in order: a year is refused while, at the end of any earlier year, revenue or expense rows still sum to non-zero (a year with nothing to close needs no closing entry);
- no period that ends on or after a fiscal year's end is hard-closed while that year still has revenue or expense to sweep, also with `sequential_close` off (every year end the close newly covers is checked: a total that a later year's reversal brings back to zero says nothing about the year end before it); the closing entry is dated on the year's last day, and once a hard close covers that day the year could never close;
- only revenue and expense accounts are swept: dividends declared and owner drawings are not (there is no closing-equity flag); debit them straight to retained earnings, or close an equity sub-account with your own entry;
- never reversed: post the adjustment and re-run `postYearEndClose()`;
- the income statement leaves out entries whose source is a fiscal-year close.

System entries (reversal, revaluation, year-end close):

- skip the draft's account checks: they still reach archived accounts and the exchange account, which hold balances to restate;
- skip `max_line_amount`, which guards ordinary postings (and `preview()`) only: they restate amounts already in the books;
- a reversal of an adjustment is itself an adjustment.

A hold's outcome is an ordinary posting with two exceptions, on the held account and, for a release, the account the money returns to: it passes though the account was archived since, and though a revaluation took the hold past `max_line_amount`. Otherwise the money would stay locked. The account a settlement pays from keeps every check, and `paidBaseAmount` may be at most the larger of the cap and what the hold carries.

Revaluation reads the whole history of the revaluable accounts, not the closed periods' certificates plus the rows since:

- **Why.** It costs about 0.2 s per million foreign-currency rows on PostgreSQL, once per period end, in a job that can run off-peak. Starting from certificates would add a second way to compute the amounts a revaluation posts, including a run dated before the last close and closes that are not contiguous (see "Balances roll forward"), and an error there would book a wrong gain or loss rather than show a wrong report.
- **When to change it.** The read holds the ledger's exclusive lock, so postings wait for it. Once a ledger has tens of millions of foreign-currency rows, that is several seconds per run. It is feasible then: certificate rows hold units and base value per (account, currency, party), and a party type cannot contain `:`, so `party_key` splits at its first `:` without ambiguity. No stored data needs to change, so waiting costs nothing.

### Late postings are refused, not rolled forward

`PeriodClosed` tells the caller to date the entry in an open period. A pipeline that must never stall can catch it and re-date explicitly, keeping the original date in `meta` (BEST_PRACTICES 8.6).

### Gapless numbering, off by default

- **Cost.** Every posting in a ledger and fiscal year takes the same counter row lock until commit, so postings of one ledger-year run one after another, withdrawals of different users included. The lock covers the rest of the caller's transaction, and the never-negative check runs inside it, so one slow posting delays them all. That cannot be tuned away: a number can be gapless only if the next writer waits to learn whether this one commits.
- **Why off.** Only some ledgers must number journal entries, and those owners know it; the others would pay the cost without knowing why their postings queue. The two mistakes also differ: a ledger that needed numbers and lacks them is visible on its first entry, while the queue shows up only under load. The price is that a ledger under such a rule must turn it on before its first posting, because a year keeps the numbering it started with.
- **What off gives up.** A gap is the only trace of an entry deleted whole, with its transfers, from a period that is not hard-closed. PostgreSQL refuses that delete. On SQLite and MySQL a raw delete then passes `accounting:verify`, until a hard close certifies the period: hard-close regularly there, or turn numbering on.
- **A year keeps its first posting's numbering.** Its series, or none, is fixed by its first posting: later postings into it (the year-end close, adjustments, reversals) take its series, or no number, whatever the settings say now, so both settings take effect from the next fiscal year with no posting. Whether a year has started is one primary-key lookup of its year-lock counter row (below), and its series one indexed lookup more (the journal counter of that year), never a scan of entries: asked of the entries themselves, every posting early in a year read the whole history before it (about 150 ms per million entries).
- **Rolling deploys.** A posting into a year with no entry yet first locks a counter row every setting shares (series `-`, the journal's prefix with no series after it, which `accounting:verify` ignores). The row commits with the year's first posting, so whoever sees it, or waited for it, sees that posting's number too: two first postings of processes on different settings wait for each other and the second follows the first; under REPEATABLE READ on PostgreSQL the second fails to serialize instead.
- **Series.** A series has no `-` (so `SequenceAllocator::format()` never gives two counters the same text: `JE-2026-000042`) and, for the journal, fits the 32-character number with ten digits (16 characters with a four-digit fiscal year; `InvalidArgumentException` otherwise). The journal's counters are stored with a `-` before the series (`-JE`), which no document series can have, so a counter says by its name whether it numbers entries or documents, whatever the settings say now. The two print alike, so a fiscal year does not start in a series that already numbered documents of that year (`InvalidEntry`), and `nextNumber()` refuses every series the journal has used.
- **Documents.** `nextNumber()` serves the application's own documents, in-transaction only; its check sees the accounting connection only, so save the numbered document in that same transaction.
- **Checked by** `NumbersAreGapless`: count, lowest and highest per journal counter; numbers of another fiscal year than the entry's; numbers not in the canonical six-digit form; numbered entries without a counter; a fiscal year numbered in more than one series; entries without a number in a fiscal year that has a counter.

### Balances roll forward over a contiguous closed history

`Balances::sums` reads the set of closed periods once and uses it both for the certificate totals and for the test: if a period before the last close is not in that set and holds an entry (possible after out-of-order closes with `sequential_close` off, including one that closes while the balance is read), balances fall back to a full scan, which is always correct. Balances, the trial balance and statements read this way; revaluation, the invariants and hold outcomes group the history they need themselves (see "Known limits"). The year-end close and the hard close's year check read revenue and expense rows from the last fiscal year end behind a hard close, where every such balance is zero (the close that covered it checked it, and nothing posts behind a hard close), in one pass bucketed by year.

### Statements stream by key

`statement()` streams pages of 500 continuing after the last `(entry_date, entry_id[, seq, side])` seen, never by offset: an entry posted mid-stream cannot be shown twice, and the collection can be enumerated again. Each page skips the rows before the cursor along a per-side `(account[, currency | party], entry_date, entry_id)` index, groups the next lines as it reads them and joins the entries' texts for those lines only, so memory stays flat and a page costs the same however deep in the range it is (about 1.5 ms on PostgreSQL with 200,000 rows in range). The exception is one very large entry: each detailed page inside it reads the entry again (an entry of 100,000 lines took up to 135 ms a page). The opening balance is read once per enumeration, like `balance()`. It streams oldest first in a date window; a newest-first UI page is your own keyset query over `accounting_transfer_sides`. Summary and detailed statements both take counter-accounts from the whole entry. Its amounts default like `balance()`: the account's fixed currency when it has one (so the last running balance is `balance()->amount`), else base amounts across currencies; each `StatementLine` says which (`currency`, null for base).

## Driver support

| | PostgreSQL | MySQL / MariaDB (experimental) | SQLite |
|---|---|---|---|
| Application guards, invariants, reports | yes | yes | yes |
| Row CHECKs (every transfer balanced) | yes | yes (MySQL 8.0.17+, MariaDB) | no |
| Composite FKs (same ledger for accounts, periods, parents and reversals; same date) | yes | yes | yes (with `foreign_key_constraints` on: a posting refuses a connection without it) |
| Reversal never of a reversal (FK + CHECK) | yes | yes | FK only (no CHECK: a raw row with `reversed_is_reversal` NULL skips the FK; `ReversalsMirrorOriginals` reports it) |
| Triggers and their CHECKs: completeness at commit, append-only, account and ledger rules, period lifecycle, account type, period status and range, currency format | yes | no | no |
| Lock protocol | row locks | row locks | database-level write lock |
| Tested in this repo | yes, PostgreSQL 14 and 17 (incl. two-session lock races) | no | yes |

On MySQL every stored row still balances (CHECKs), but completeness of an entry and append-only rely on the application and the invariant job: MySQL has no deferred constraints. Nothing in CI runs on MySQL, not even the migrations, and MySQL DDL is not transactional: a migration that fails halfway leaves the tables it created, to drop before retrying. Treat it as experimental. Add your own triggers if you need more.

## Production database setup

The triggers stop mistakes and bypasses by **writers that use the application's role**; they run as the role that writes, so a role that owns the tables can disable them. On PostgreSQL:

- **Two roles.** A migrator role owns the accounting tables and runs the migrations; the application role owns nothing. Run the migrations on the migrator's connection: `php artisan migrate --database=migrator` when the package uses the default connection, or with `ACCOUNTING_DB_CONNECTION=migrator` in the migrating process's environment when `accounting.connection` is set (a migration of this package runs on that connection, not on `--database`).
- **Grants.** The application role needs `SELECT` on the `accounting_transfer_sides` view, which every balance and report reads, and `SELECT, INSERT, UPDATE` on the accounting tables (a locking read such as `FOR SHARE` needs `UPDATE`; the triggers still refuse every update of an append-only row) and `USAGE` on `accounting_transfers_id_seq`. Grant `DELETE` only where ledgers are purged: better to a separate purge role, with `purgeLedger()` run on a connection that uses it, so the application role cannot erase a ledger at all. Grant no `TRUNCATE`, `REFERENCES` or `TRIGGER`. A reporting or BI tool gets `SELECT` only, on the tables and the view. Two rare operations need `DELETE` too, so run them on the migrator's connection: deleting a currency nothing uses, and a hard close of a period where a raw writer left stray rows in `accounting_period_balances` (the close clears them; without any it deletes nothing). A test runs the books with exactly these grants.
- **Schema.** No role but the owner holds `CREATE` on the schema of the accounting tables (`REVOKE CREATE ON SCHEMA <schema> FROM PUBLIC`, the default only since PostgreSQL 15, and grant it to no application role): a function or operator created there can take part in the triggers' own calls (below).
- **Settings.** Do not grant the application role `SET` on `session_replication_role` (or superuser): with it, triggers do not fire.
- **Destructive commands.** `migrate:fresh` and `db:wipe` drop every table without running a migration's `down()`, so the rollback guard does not stop them, and `DROP` fires no trigger: call `DB::prohibitDestructiveCommands()` in production and keep `DROP` (table ownership) away from the application's role.
- **Superusers.** Nobody runs ad-hoc writes as a superuser. If you must, the invariant job reports a changed entry count or changed totals in closed periods, and rows that break a rule. A well-formed edit of an open period's rows (an amount changed on both sides), or of a closed period's rows that keeps its totals and count (texts, sources, actors, dates inside the period), is not detectable.

A session setting such as `accounting.purge_ledger` is not access control: any session that can delete can set it. The package keeps no trace of a purge and cannot prove who ran one: the grants above and your application's audit log are the controls.

Every guard function runs with `search_path = pg_catalog, <schema>, pg_temp` (set on every `accounting_*` function of the schema, found by name), so a table or function of another schema, or a temporary table, cannot stand in for the real one. The guards call their own helpers with arguments cast to the exact parameter types, so an overload in `<schema>` declared with the column types cannot win the call either. PostgreSQL still weighs functions and operators of different argument types from every schema on the path equally, preferring an exact type match, so this holds only while no untrusted role can create objects in `<schema>` (above).

`accounting:verify` reads each ledger in one snapshot (REPEATABLE READ on PostgreSQL, MySQL and MariaDB, outside a caller's transaction). That transaction holds light locks on the accounting tables until the ledger is done: a migration that needs an exclusive lock waits for it, and postings queue behind that migration. Do not run the two together.

## Extending

- **Domain posting rules:** pure functions `(document) → EntryDraft`, unit-tested without a database. Call `Accounting::post` in the document's transaction. The `Accounting` facade can be faked (`Accounting::shouldReceive(...)`) in your application's tests.
- **Async posting:** keep your own outbox or claims table (BEST_PRACTICES 7.5). The package's idempotency key makes the final write safe to retry.
- **Dimensions:** per-entry ones (cost centre, branch, project) in a table of your own keyed by `entry_id` and written in the same transaction, or in `meta` with an expression index. Do not add columns to the package's tables: the poster writes a fixed column set, the rows are append-only, and the pairing would scramble a per-side value (BEST_PRACTICES 2.5). Per-line dimensions beyond the party are not supported.
- **Domain invariants:** implement `Invariant`, list it in `accounting.invariants` (the built-in checks always run as well).
- **Calendars:** implement `PeriodCalendar` with a constructor that takes `int $fiscalYearStartMonth` (the container builds it), name the class in `accounting.calendar` or `createLedger()`, and add a tiling property test like `CalendarTest::test_periods_tile_time`.

## What is deliberately in the core, and what is not

Two things belong in the core:

- whatever shapes **immutable** data, because changing it after go-live means rewriting rows the triggers protect: the transfer's currency columns and per-side parties, period states, the adjustment flag, the per-currency and per-party certificate;
- the safe way to do a primary use case that is easy to get wrong outside: `Holds` (wallet withdrawals, with their revaluation and idempotency rules), gapless numbering (`nextNumber()` must stay off the journal's series), and `Allocation`, a pure helper every multi-line or multi-currency posting needs.

Features that only **add** tables on top of `post()` (schedules, allocations of payments to invoices, approvals, reconciliations) stay out until needed; adding them later breaks nothing.

## Known limits

- Holds are per document and per hold (no partial settlement); place several holds for partial payouts.
- No reopening of a hard-closed period (by design; BEST_PRACTICES 8.5).
- The exchange result is not split into realized and unrealized (needs open-item matching).
- No accrual schedules, open-item allocation, manual-journal approval workflow, bank reconciliation or tax engine. These only add tables on top of `post()`, so they can come later without touching posted data; BEST_PRACTICES 14, 16 and 17 give the designs.
- No balance sheet report (the trial balance as of the date covers the data; presentation is yours). Take the earnings not yet closed into retained earnings from the trial balance's revenue and expense rows, which include the year-end close (zero for a closed year), not from `incomeStatement()`, which leaves the closing entry out and would count a closed year's result twice.
- No report rolls up group accounts: `balance()`, `baseBalance()` and `statement()` refuse a group account (`InvalidArgumentException`) instead of returning a zero, and the trial balance lists postable accounts only, each with its `parentId`. To total a group, sum the debit-positive `net` of its descendants and give the total the group's sign; never add `balance()` across a contra account and its siblings (revenue 1,000 and contra returns 100 are both positive there, while the net is 900).
- MySQL and MariaDB are experimental (see "Driver support"). Their idempotency-key, party, account-code and counter columns use a binary NO PAD collation (`utf8mb4_0900_bin` on MySQL 8, `utf8mb4_nopad_bin` on MariaDB), so keys, parties and account codes compare byte for byte, trailing spaces included, as on PostgreSQL and SQLite (an exchange account `'7900 '` finds no account rather than `7900`). Their currency columns keep the default case-insensitive collation; every entry point refuses a currency code that is not upper case before the lookup, so `usd` never matches `USD`.
- The close guard (a period set to closed) checks the certificate rows and entry count, not the checksum: a forged checksum is caught by `ClosedPeriodsUnchanged`, not refused.
- The certificate covers totals per account, currency and party and the entry count, not each entry: on MySQL and SQLite, or after a trigger bypass on PostgreSQL, a rewritten description, source, actor or date inside a closed period goes unreported. A per-entry hash would close this gap.
- Chart changes are not versioned: an account's name, parent, `archived_at`, `revaluable` and meta stay editable, with no history, and reports built on the chart see the current name and hierarchy. Record chart changes in your application's audit log.
- A year-end close is one entry with a line per (account, currency, party) of revenue and expense, at most `MAX_TRANSFERS` (a million): do not keep revenue per customer as a party on a ledger with that many customers.
- A `never_negative` check runs a few queries per balance an entry decreases (a batch debiting 2,000 wallets took about 1.5 s on PostgreSQL), under the ledger's shared lock: split large payout runs into smaller entries.
- Read/write connections: a retry, a reversal, a hold's status and every read inside a transaction use the primary; `balance()` and the reports outside one may read a lagging replica.
- The year-end close sweeps revenue and expense only; temporary equity accounts (dividends, drawings) are yours to close.
- A reopen records who (when an actor is passed) and when, not why.
- Reports cut off by accounting date only, not by recorded time, and read the chart as it is now. A soft-closed period still takes adjustments, so a report of it can change after it was issued: file figures from hard-closed periods (the certificate freezes them) or keep a copy of what was issued. `entries.created_at` (UTC) allows a recorded-time cutoff in your own queries.
- Amounts and sums are PHP ints and never saturate: a sum beyond 2^63 inside a draft, revaluation or close throws `InvalidEntry`; one read from the database or totalled in a report throws `OverflowException` (SQLite's own `SUM` overflows first: a `QueryException`). Posting does not sum an account on every increase (that would cost every posting a balance read), so an account can pass the limit. From then on its balance, a withdrawal from it and the hard close of its period fail. `BalancesFit` in `accounting:verify` warns at half the limit. At 8 decimals the limit is 92 billion units, which only a very cheap token reaches: define such a currency with fewer decimals before its first posting (decimals never change).
- `wasRecentlyCreated` tells a fresh post from a replay; a key stays taken after its entry is reversed (post the correction under another purpose), and a replay returns the reversed entry.
- Source, party and actor types are stored as morph class strings: enable a morph map before the first posting and never change an alias. Nothing checks it: a changed alias is a different party and a different idempotency key. A hold is the exception: it ends for the party as stored.
- No table prefix on the accounting connection (the migrations refuse one).
- Statements stream page by page: an entry committed mid-stream that sorts at or before the last row read is left out unless the statement is enumerated inside one REPEATABLE READ transaction. That covers a backdated entry, and also one dated on the cursor's date whose ULID (made before it committed, or on a server whose clock lags) sorts below the cursor's. Entry ids are commit-ordered only against revaluations: a revaluation, written under the ledger's exclusive lock, takes an id above every entry of its ledger, and every other entry an id above every revaluation, whatever the writers' clocks. The revaluation checks rely on that to tell which runs came after an entry on the same date (two runs on one day, a reversal under a later run).
- Work grows with the data inside the ledger's locks. Under the exclusive lock, so postings to the ledger wait: a revaluation reads every revaluable balance and calls the callback per balance, then posts one entry with a line per balance it changes (one per user wallet and open hold: it cannot be split into parts), reading their whole history (why: "Revaluation and year-end close"); a year-end close and a hard close's year check read the revenue and expense rows since the last fiscal year end behind a hard close, once (so hard-closing regularly bounds them to about a year); a hard close sums the period's rows into one certificate row per (account, currency, party), streamed (memory stays flat, the time grows with the period), and on PostgreSQL the period guard sums them once more to check it (about 1 s for 300,000 transfers in one period). Under the share lock: a draft, its pairing and a reversal are built in memory (`MAX_TRANSFERS` is a sanity cap, not a memory bound: bound the lines you build from user input), and a `never_negative` check re-sums the decreased balance's rows since the last hard close (about 80 ms for one balance with a million rows on PostgreSQL), under its balance lock and, with numbering on, under the counter, so every posting of the ledger-year waits for it. A shared or pooled balance (rows without a party on a payout or fee account) is one lock row whose window grows with every posting: keep such accounts off `never_negative`, or give each sub-balance a party. For millions of parties, keep one ledger per tenant, run period-end jobs off-peak, and hard-close regularly.
- `accounting:verify` also grows with the ledger's lifetime: it recertifies every closed period and windows over all the history of `never_negative` accounts. Each counter's numbers are an index range of the ledger's (the number column sorts byte for byte). Schedule it off-peak, per ledger with `--ledger`. Its snapshot holds back vacuum on PostgreSQL while a ledger is checked, so on a busy database run it against a replica.
- Reads of closed periods sum one certificate row per (account, currency, party) per closed period: a party's or an account's balance is an index range per balance, but a trial balance or an account's balance across all parties reads every closed period's rows of the accounts, so its cost grows with the ledger's age and party count. There is no cumulative carry-forward certificate.
- A purge is one transaction: it deletes every row of the ledger with the ledger exclusively locked, and on PostgreSQL queues one deferred trigger event per deleted row until commit, so its time and memory grow with the ledger, and it cannot be done in batches (a partial purge is refused at commit). For a very large tenant, plan it as maintenance: the table owner can disable the purge triggers (`ALTER TABLE ... DISABLE TRIGGER`), delete in batches and re-enable them, with the operation recorded in your audit log.
- Amounts are integers in minor units, and a float is refused (`InvalidArgumentException`), a whole one too: typed `int`, PHP would cut 19.99 to 19 in a file without `strict_types`, with only a deprecation notice. Round it yourself, then cast: `(int) round($price * 100)`.
- Text with a NUL byte is refused wherever it is stored or looked up: the PostgreSQL driver cuts a string there, so two source ids or parties that differ only after it would become one.
