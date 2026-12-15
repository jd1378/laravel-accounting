# Architecture

How the package implements [BEST_PRACTICES.md](BEST_PRACTICES.md), the decisions it makes, and where its limits are.

## Layout

```
config/accounting.php              connection, calendar, exchange account, caps, close policy, numbering, invariants
database/migrations/
  ..._create_accounting_tables     tables, row CHECKs, composite FKs, the accounting_transfer_sides view
  ..._add_accounting_database_guards   PostgreSQL triggers (no-op on other drivers)
src/
  Accounting.php                   public API (also the Accounting facade)
  Posting/EntryDraft               the only public way to write: increase() / decrease() lines
  Posting/Poster                   the single writer: resolve sides, check, pair, lock, write, reverse, preview
  Posting/Pairer                   deterministic lines -> balanced transfers
  Posting/SystemEntry              internal entries (reversal, revaluation, year-end close)
  Holds                            place / settle / release on top of post()
  Allocation                       largest-remainder split
  Periods/PeriodManager            lock protocol, period creation, soft close / reopen / hard close + certificate
  Closing/PeriodEnd                revaluation, fiscal year-end close
  Currencies/CurrencyBook          currency registry (code + decimals)
  Periods/*Calendar                PeriodCalendar implementations
  Sequences/SequenceAllocator      gapless counters
  Reports/Balances                 Balance, base balance, trial balance, income statement, statement
  Invariants/                      Invariant interface, checker, built-in checks
  Models/                          Eloquent models (read side; writes go through Poster)
  Console/VerifyCommand            accounting:verify
```

Dependency direction: `Accounting` -> `Poster`, `PeriodManager`, `PeriodEnd`, `Balances`, `SequenceAllocator`, `CurrencyBook`, `InvariantChecker` -> models and the query builder. Nothing depends on HTTP, queues or client sync. Posting rules for your domain (which accounts an invoice hits), currency conversion and sync all belong in **your** application; the application hands the ledger an `EntryDraft` of integers.

## Writing: lines in, transfers out

```
EntryDraft (increase/decrease lines)
  -> resolve      each line's side from its account's type (and contra flag); account and currency rules
  -> check        balance per currency and in base amounts; typo rules; exchange-account lines added
  -> pair         Pairer: sort by (account, currency, party); match debits to credits
  -> write        entry header + transfers, in one transaction, under the lock protocol
```

The `Pairer` runs two passes per currency, without multiplication. Pass A matches units: each transfer takes `min(debit units left, credit units left)` and `min(debit base left, credit base left)`, not a proportional share of base. Pass B matches base amounts left over (rounding, revaluation, exchange results, and the base of lines whose units were already matched) with `amount = 0`. So within one currency, lines at different rates can give a transfer that moves units at base 0 and a `normal` transfer with `amount = 0`; each line's totals are exact, and a single transfer row says nothing on its own (read the entry). A property test checks, over random balanced inputs (some sharing one account between parties), that the transfers rebuild every line exactly, party included, and that no transfer is negative, empty or from a balance to itself. A null memo sorts apart from an empty one, so the stored memos do not depend on input order either. The greedy passes refuse an input they would have to pair with itself even where another pairing exists; `post()` never builds one (it nets each balance into one line).

The fingerprint is taken over the lines as written (direction, account, currency, amount, base amount for foreign lines, party, exchange results) and the adjusting flag, not over the transfers, so it does not depend on the pairing algorithm. Date, description, memos, meta and the actor are left out: a retry by another worker or user returns the entry with what its first post recorded. Each field is JSON-encoded, so no value can imitate a separator; text that is not UTF-8 is refused when the draft is built. System entries fingerprint their lines or transfers including each row's `kind`. A fresh post returns its entry with `wasRecentlyCreated === true`, a replay with `false`.

## Tables

| Table | Mutability | Notes |
|---|---|---|
| `accounting_currencies` | name mutable | code and decimals (0..8) never change; a currency can be deleted only while no ledger, account or transfer uses it (RESTRICT foreign keys); decimals are metadata, never used in arithmetic |
| `accounting_ledgers` | name and owner mutable | `base_currency` (IAS 21 functional currency), timezone and start date frozen once entries exist |
| `accounting_accounts` | name, parent, archived_at, `revaluable` mutable | code, type and ledger immutable; never deleted (archive it; only a purge removes accounts); `is_postable`, `parties`, `fixed_currency`, `contra`, `never_negative` frozen once used; parent is a group of the same ledger and type, no cycles, at most 64 levels counting a moved subtree, and stays a group while it has children; only assets and liabilities are `revaluable` |
| `accounting_periods` | open <-> soft_closed; open or soft_closed -> closed (a soft close is optional) | `[starts_on, ends_before)` and identity immutable, no overlap; records the latest soft close, the latest reopen and the hard close, each with its actor (a reopen keeps the soft close it undid); on PostgreSQL each transition stamps its own time from the database clock (UTC, taken once the ledger lock is held) and every other record stays as it was; closed is final; only an open period can be deleted |
| `accounting_entries` | append-only | idempotency key `(source_type, source_id, purpose)` (100, 128 and 64 characters, checked by `EntryDraft`), `transfer_count`, `fingerprint`, `reverses_entry_id` (same ledger), `is_reversal`, `is_adjustment`; on PostgreSQL `created_at` is the database clock at the insert (UTC, after the locks: later numbers get later times), not the writer's |
| `accounting_transfers` | append-only | debit side (account, party, memo), credit side (same), `currency`, unsigned `amount` and `base_amount`, `kind`, denormalized `ledger_id`, `entry_date`, `base_currency` |
| `accounting_transfer_sides` | view | each transfer as two signed rows: debit `+`, credit `-`, with account, party, memo and counter-account. Every read goes through it |
| `accounting_period_balances` | append-only once its period is closed | per account, currency and party: `net_amount`, `base_debit`, `base_credit`, written at hard close (which first clears stray rows of the not-yet-closed period); a raw insert or delete share-locks its period, so it cannot slip past a close in flight |
| `accounting_balance_locks` | version bumped on every guarded decrease | one row per (account, currency, party) of a `never_negative` account; written to lock it, never read for a value |
| `accounting_sequences` | counter | `(ledger, series, scope)` |

**One vocabulary everywhere.** `amount` always means "how much of this row's `currency`"; `base_amount` always means "its effect on the books in the ledger's base currency". The draft API uses the same pair (`increase($code, $amount, currency:, baseAmount:)`), and `Balance` returns both.

Recorded times (`accounting_entries.created_at`, and `created_at`, `soft_closed_at`, `reopened_at`, `closed_at` on periods) are stored as UTC in columns without a timezone on every driver, and the models read them back as UTC instants (`Support\UtcDateTime`), whatever `app.timezone` is. Ledger and account `created_at` / `updated_at` are ordinary Laravel timestamps.

Ids are ULIDs (sortable, safe to expose); transfers use a big integer id. Party balances are keyed `type:id`, so a party's morph type may not contain `:`. Polymorphic references (owner, source, actor, party, closed_by) are `(type, id)` string pairs, so integer, UUID and ULID keys all work.

## Rule -> implementation

| Rule (BEST_PRACTICES section) | Application | Database | Invariant |
|---|---|---|---|
| Every row balanced (2.1) | `Pairer` | CHECKs `accounting_transfers_amounts_check`, `_base_check`, `_sides_check` (pgsql, mysql) | `EntriesBalance` |
| Entry complete, nothing added later (10.2) | transfers written once in `Poster::write` | deferred `accounting_entries_complete`; `accounting_transfers_insert_guard` count (pgsql) | `EntriesBalance` |
| Balanced per currency and in base amounts (4.5) | `Poster::resolve` | follows from the row rules | `EntriesBalance` (every row); `LedgerBalances` only guards the view, which balances by construction |
| Same ledger, same date, right base currency (11) | queries scoped by ledger | composite FKs to entries, accounts and ledgers (all drivers) | `TransfersMatchTheirAccounts` |
| Account rules per side: postable, fixed currency, party rule (3.3) | `Poster::assertUsable` | `accounting_transfer_side_ok` in the insert guard (pgsql) | `TransfersMatchTheirAccounts` |
| Exchanges through the exchange account (4.5) | `Poster::resolve` adds and merges the lines; refuses direct use; the account must be revenue or expense | n/a | `TransfersMatchTheirAccounts` (no `normal` row on it) |
| Soft close: adjustments only (8.1) | `periodForPosting(..., adjustment)` | entry guard | n/a |
| Append-only (6.1) | `AppendOnly` model trait | `accounting_refuse_change` triggers; `TRUNCATE` refused; a migration rollback is refused while a ledger exists (outside tests) | `ClosedPeriodsUnchanged`, partly: it compares each closed period's entry count and per (account, currency, party) totals with its certificate. An edit that keeps those (a description, source, actor, memo or `created_at` rewritten, a date moved inside the period, a transfer moved between entries) and any well-formed edit of open rows are not detected |
| Account identity and posting rules immutable, valid hierarchy (3.2, 3.3) | `Account::booted` | `accounting_accounts_guard` | n/a |
| Ledger identity frozen once posted to (4.1, 5.2) | `Ledger::booted` | `accounting_ledgers_guard` | n/a |
| Idempotency (7.1-7.3) | `Poster::idempotently` find / catch unique / fingerprint | unique `(ledger_id, source_type, source_id, purpose)` | n/a |
| Reversal once, never chained, mirrored, never dated before its original (6.2) | `Poster::reverse` (from the stored entry, never the caller's model); `EntryDraft` refuses the package's source types (`postSystem()` is `@internal`: never call it) | unique `reverses_entry_id`; FK `(reverses_entry_id, reversed_is_reversal) -> (id, is_reversal)` with `reversed_is_reversal = false`; entry guard: same ledger | `ReversalsMirrorOriginals` (transfer by transfer, and the date order) |
| Never-negative balances (12) | `Poster::lockNeverNegative` + check after write, on the entry's date and every later one | `accounting_balance_locks` rows | `NeverNegativeBalances` (today and every later date) |
| A holding leaves at its carrying value (4.5) | the caller's base amounts (`Holds::settle()` takes the paying asset's as `paidBaseAmount`) | n/a | `EmptyHoldingsCarryNoValue` (foreign balances of non-revaluable assets and liabilities with no units but a base value) |
| Close lock protocol (8.2) | ledger `FOR SHARE` in `lockForPosting`, `FOR UPDATE` in soft close, close and purge | entry guard takes the ledger and its period `FOR SHARE`; a soft or hard close (raw too) takes the ledger `FOR UPDATE` and writes a new version of its row, so a REPEATABLE READ posting with an older snapshot fails to serialize; a hard close is refused outside READ COMMITTED. A raw close should lock the ledger `FOR UPDATE` before updating the period, as the package does: otherwise it holds the period row first and can deadlock with a posting in flight into that period (one of the two is aborted) | n/a |
| Nothing behind the last close (8.3) | `periodForPosting` | entry and transfer guards | `ClosedPeriodsUnchanged` (also reports a period un-closed by a bypass: not closed, yet carrying a close record or certificate rows, which it still compares) |
| Close readiness (8.5) | ended + sequential (config); a period past a fiscal year's end waits for that year's close | closed period frozen | n/a |
| Certificate (8.4) | `PeriodManager::certify` (one function) | `period_balances` append-only, no rows added to a closed period; closing (open -> closed) is refused unless the entry count and certificate rows equal what the period's transfers sum to; periods are created open | `ClosedPeriodsUnchanged` |
| Gapless numbering (9) | `SequenceAllocator` row lock, in-transaction only (the check sees the accounting connection only: save the numbered document in that same transaction) | unique `(ledger_id, number)`; counters only move forward (no rewind, delete or `TRUNCATE` outside a purge) | `NumbersAreGapless` (count, lowest and highest per counter; numbered entries without a counter) |
| Dates are dates (5.2) | `Y-m-d` strings; entries written via query builder | `date` columns; transfer date = entry date by FK | `TransfersMatchTheirAccounts` |
| Books start, future cap (5.4) | `periodForPosting`; periods before the start are never closed; `max_future_days` on every date a caller chooses (posting, explicit reversal date, revaluation, an early year-end close) | entry guard (start) | n/a |
| Derived balances, roll-forward (13) | `Balances::net` | n/a | `ClosedPeriodsUnchanged` |
| Purge escape hatch (6.5) | `Accounting::purgeLedger` (locks the ledger first; a ledger already gone is refused) | `accounting.purge_ledger = <id>`: DELETE of that ledger only; inserts of its entries, transfers, accounts, periods and certificate rows refused; at commit every entry, transfer, account, counter and non-open period deleted that way must have left with its whole ledger, and a closed period that stays must still hold a certificate equal to its entries (checked whatever the flag says by then) | n/a |

## Decisions

**Lines to write, transfers to store.** See BEST_PRACTICES 2.1 and 2.2. The public API has exactly one way to write a line (`increase` / `decrease`); there is no `debit()` / `credit()`, no way to write a transfer or to choose a pairing. The pairing carries no meaning: statements read counter-accounts from the whole entry.

**An account cannot go both up and down in one entry** (per currency and party). Otherwise the pairing could produce a transfer from an account to itself, and "up 100, down 40" is almost always a mistake for "up 60". Net it, or post two entries. The `Pairer` refuses to pair a balance with itself too, so an internal entry that breaks the rule fails with `InvalidEntry`. Moving one account's money between two parties is allowed. An `Account` model given to a draft must belong to the ledger posted to (codes repeat across ledgers).

**Never-negative, without a stored balance.** A posting that decreases a `never_negative` balance claims and locks one `accounting_balance_locks` row per (account, currency, party), in sorted order, after the ledger, counter and period locks. It writes, then derives the balance (which now includes itself and every committed entry) at the end of the entry's date and of every later date that has rows, and throws `InsufficientBalance` if any is below zero; the transaction rolls back. So a deposit dated ahead (up to `max_future_days`) does not fund a withdrawal today, and a backdated decrease cannot overdraw the days between its date and a later deposit. Different users never wait for each other's balance locks (with gapless numbering on, every posting of a ledger-year still waits on the counter; see below). The lock is one upsert that always writes the row (`INSERT ... ON CONFLICT DO UPDATE SET version = version + 1`), never `SELECT ... FOR UPDATE` or `DO NOTHING`: under REPEATABLE READ a withdrawal that committed after this transaction's snapshot, even the one that created the row, then raises a serialization failure (Laravel: `DeadlockException`, retry) instead of letting the check read a stale balance. Postings share-lock the accounts they read rules from, so on PostgreSQL a concurrent rule change (allowed only before first use) either waits and is refused by the trigger, or is seen. On MySQL and SQLite the model's check runs before that wait, so a rule change racing an account's first posting can slip through; change rules before an account is used. The lock order is fixed within one entry: two transactions that each post several entries can still deadlock on each other's balance locks (when numbering is off; the counter serializes them otherwise), and the database aborts one to retry. Rows without a party are their own balance, separate from each party's. Reversals and internal entries skip the limit on purpose (BEST_PRACTICES 12); `NeverNegativeBalances` reports the result.

**Holds are entries.** `Holds` is a thin helper: place = liability to liability (user balance to pending), settle = pending and the paying asset both down, release = back. Settle and release share the purpose `hold_end`, so the unique idempotency key makes them mutually exclusive; the loser gets `InvalidEntry`. Only liability accounts take holds (money owed to someone). A reversed hold cannot end (`status()` says `reversed`), and the placement cannot be reversed while an outcome stands (`CannotReverse`: reverse the outcome first). An outcome, a reversal of the placement and a reversal of an outcome all lock the placement row before checking, so none of them interleave. If an outcome is reversed (the chain transaction failed), the hold is open again and its next outcome takes the purpose `hold_end:2`, `:3`...; racing outcomes still compute the same key, so only one wins. Reversing a release holds the money again, so it obeys `never_negative` like the placement it restores (otherwise the same money could be held, and paid out, twice). `place()` replays only a hold that still stands: on a document whose hold was reversed or has ended it throws `InvalidEntry`. The purposes `hold` and `hold_end[:n]` belong to `Holds`: `EntryDraft` refuses them, and the factory that accepts them is private to `EntryDraft` and reached only from `Holds`, so an application entry cannot pass for a placement or an outcome (short of reflection). `place()`, `settle()` and `release()` take an optional actor, stored as on any entry. Settle and release take the held account out at the base amount the placement recorded; when it was revalued meanwhile, the difference stays on it with no units until the next revaluation clears it. The paying asset of a foreign-currency settle leaves at `paidBaseAmount`, its own carrying value of the units paid under the application's cost formula, and the difference to the held base amount is the realized exchange result, declared in the same entry (`exchangeGain()` / `exchangeLoss()`). Without it the asset leaves at the held base amount.

**Row locks, not advisory locks.** Posting share-locks the ledger row; closing locks it for update. This is portable across drivers (MySQL `LOCK IN SHARE MODE`; SQLite serializes writers anyway), visible in `pg_locks`, and free of hash collisions. The cost: a close waits for in-flight postings of that ledger, and a ledger row cannot be updated (renamed) while postings run. Both are acceptable.

**Fingerprint excludes date and text.** A retry across midnight or with a reworded description is still a retry. Two genuinely different postings of the same source and purpose with identical lines but different dates would be treated as one. That is correct: give them different purposes.

**Reversal is idempotent per original.** The reversal's idempotency key is `('accounting_entry', original id, 'reversal')`, so reversing twice returns the first reversal (with its original reason). The source type is a fixed string, so apps that enforce a morph map need no entry for `Entry`.

**Reversal dating.** By default a reversal is dated on the original's date while that period is open (the period then shows the truth), otherwise today in the ledger's timezone. Pass `$date` to choose another date the periods accept, never before the original's (reports in between would show the undoing of an event that had not happened yet). A reversal always mirrors the original's accounts, so reversing a prior-year revenue or expense entry goes through the current year's P&L. That is right for an immaterial error. A **material prior-period error** (IAS 8.42, ASC 250) is not a reversal: post an ordinary entry in the current open period against opening retained earnings and the affected balance-sheet accounts (purpose e.g. `prior_period_adjustment`), and restate comparatives in your reports (BEST_PRACTICES 6.2).

**Lock order: ledger, accounts, counter, period, balance locks.** Posting share-locks the ledger and the accounts it posts to (and, for a reversal, locks the original), then takes the number counter, then reads or creates the period row, then the balance locks. Pre-create period rows with `Accounting::preparePeriods()` from a scheduled job. Then postings only read period rows, and two transactions that each post into several new periods cannot deadlock on each other's uncommitted period rows. Two transactions that post into two fiscal years in opposite orders can still deadlock on the counters; Laravel raises `DeadlockException`, and the caller retries.

**READ COMMITTED is recommended, and required for closing, holds and new periods.** On PostgreSQL under REPEATABLE READ the never-negative check, the gapless counter and a posting whose snapshot predates a soft or hard close of any period stay correct but fail with serialization errors to retry (a close writes a new version of the ledger row, which every posting share-locks; the entry guard also locks its own period row). Creating a period row is refused outside READ COMMITTED (`LogicException`; on PostgreSQL the trigger refuses a raw insert too): the overlap check must see periods other writers committed, which a REPEATABLE READ snapshot would miss. Create periods ahead with `preparePeriods()` when postings run under REPEATABLE READ. A soft close, reopen, hard close, revaluation and the year-end close read period state or balances after waiting for the ledger lock, which a REPEATABLE READ snapshot predates: they refuse to run under it (`LogicException`; on PostgreSQL the trigger refuses a raw close too). So do ending a hold and reversing a hold's placement: each locks the placement and then looks for the other's entry, which a stale snapshot would miss. So does reversing a revaluation, which looks for a later revaluation under the ledger lock that `revalue()` holds exclusively. The check covers MySQL and MariaDB as well (`@@session.transaction_isolation`, the session's level: a one-shot `SET TRANSACTION ISOLATION LEVEL` without `SESSION` may not show there, so set the level on the connection). There, every posting is refused outside READ COMMITTED too: MySQL has no triggers and raises no serialization error, so its period checks would read a stale snapshot (and write into a period closed after it) and its never-negative check would read a stale balance. And READ COMMITTED is required for the idempotency race path. After a unique violation the poster re-reads the winning entry. Under REPEATABLE READ (MySQL's default, or a caller's outer transaction) the winner is invisible to the snapshot, so the original `UniqueConstraintViolationException` is rethrown and the caller must retry the transaction.

**Soft close, then hard close.** `softClosePeriod()` stops ordinary postings while drafts marked `->asAdjustingEntry()` (accruals, audit adjustments, revaluation, the year-end close) still post. `reopenPeriod()` undoes a soft close; it also reopens later soft-closed periods, so (with `sequential_close` on, the default) a soft close never sits after an open period. Soft-closing a hard-closed period is refused. `hardClosePeriod()` is final and certifies. `postYearEndClose()` only posts the closing entry; it locks no period, but the year's last period is hard-closed only after it (the closing entry is dated inside that period). The period rows keep only the latest soft close and the latest reopen with their actors and times (a reopen leaves the soft close it undid on record), and no reason: keep a fuller history, with the why, in your application if you need one. The usual cadence: soft-close each month a few days after it ends, revalue, post the year-end close, then hard-close once the year's audit is done. Who may post adjustments is your application's authorization decision.

**The application converts currencies; the ledger stores integers.** A line in another currency carries its `amount` (minor units of that currency) and its `base_amount`. The ledger never sees a rate. This keeps decimal arithmetic, rate sources and rounding policy in one place: yours. The ledger still enforces balance in base amounts and per currency, adds the exchange-account lines, and absorbs at most 1 per line of conversion rounding where no exchange took place; anything more is refused.

**One exchange account, every job.** `accounting.exchange.account` nets every exchange, absorbs conversion rounding, takes realized exchange results and is the counter-account of every revaluation. It is never written directly: a line on it is refused. Its units per foreign currency, negated, are the open position in that currency (balance-sheet units, assets less liabilities) only while no revenue, expense or equity line is booked in that currency: such lines net within their own entry, so no exchange row records them (a USDT invoice credited to sales in USDT creates a receivable the exchange account never sees). In general the position is the sum of the asset and liability units in that currency, which equals the negated exchange units minus the units on revenue, expense and equity accounts (all debit-positive). Its base balance across all currencies is the exchange result (realized and unrealized together) since the last year-end close, provided holdings leave at their carrying value (see below). The year-end close sweeps it into retained earnings like any revenue or expense account (so it must be one: another type is refused), per currency: a foreign row moves only its base value and keeps its units, a base-currency row moves its units with it (they are equal). So after a close its base-currency units no longer mirror the open positions, and the base balance of one currency alone is neither a result nor a carrying value: read the result with `baseBalance()` and positions from the asset and liability units. Each row on it carries a `kind` (`exchange`, `rounding`, `exchange_result`, `revaluation`), so the result can be split by cause with a query. One exception: the account has one row per currency per entry, so an explicit exchange result in a currency whose units the same entry also exchanges is folded into that currency's `exchange` row (its base amount is kept, its cause is not). Post the realized result in its own entry when the split matters. Separating realized from unrealized per holding needs open-item matching.

**Mistyped base amounts never become exchange results.** Before any exchange line is added, the caller's lines must balance in base amounts (within 1 per foreign line that moves units; an exchange result earns no tolerance), and unbalanced amounts must span at least two currencies (an exchange). Units unbalanced in two currencies whose base amounts balance are, by definition, an exchange at the rate those base amounts state, so a mistyped unit amount in a two-currency entry is booked as one; `preview()` shows it, check it there. A realized difference at settlement goes on an explicit `->exchangeGain()` / `->exchangeLoss()`, and must be carried exactly: where that currency's units net to zero, by the base amounts of its lines (they must differ by exactly it, in its direction); where they also move (the result is folded into the exchange row), the whole entry's base amounts and results must balance with no rounding tolerance. Otherwise the exchange row would rewrite it, so it is refused. A disposal or settlement relieves the holding at its carrying value (its share of it, under the application's cost formula, for part of it) and declares the difference: a decrease at today's value would leave the gain on the asset (`EmptyHoldingsCarryNoValue` reports one that is left with no units on a non-revaluable account). `max_line_amount` caps each line's base amount, before pairing can split it. The exchange account must be postable, take every currency, need no party and allow negative balances; that is checked when it is first used.

**Revaluation and year-end close are re-runnable and locked.** Each run reads balances and posts under the ledger's exclusive lock, so nothing lands in between. It posts only what is still left (a supplementary entry with purpose `revaluation:2`, `year_end_close:2`, ...), and nothing when nothing is left. A retry or a late adjustment is therefore handled without conflicts. Further rules:
- a year closes only after it ends (unless `allow_early_close`), into a postable, unarchived equity account;
- years close in order: a year is refused while, at the end of any earlier year, revenue or expense rows still sum to non-zero (a year with nothing to close needs no closing entry);
- no period that ends on or after a fiscal year's end is hard-closed while that year still has revenue or expense to sweep, also with `sequential_close` off: the closing entry is dated on the year's last day, and once a hard close covers that day the year could never close;
- only revenue and expense accounts are swept: dividends declared and owner drawings are not (there is no closing-equity flag); debit them straight to retained earnings, or close an equity sub-account with your own entry;
- a year-end close is never reversed (post the adjustment and re-run `postYearEndClose()`);
- a revaluation cannot be dated before an existing one that still stands, nor before a later reversal of an earlier one (that reversal would undo, on its own date, a difference the new run measured against), nor beyond `max_future_days`. A revaluation stands from its date until its reversal's date: one reversed on its own date never stood, but one auto-reversed on a later date (e.g. the next period's first day) stood in between, and an earlier run would misstate the closing-rate values there; it uses the same checked exchange account as postings, and its callback runs under the lock (have the rates ready);
- a revaluation is not reversed while a later one stands on or after the reversal's date (reverse the later one first, or date this reversal on or after the later one's reversal); being adjusting, its reversal keeps its date while that period is only soft-closed, so a redo on the same date sees it;
- system entries (reversal, revaluation, year-end close) skip the draft's account checks: they still reach archived accounts and the exchange account, which hold balances to restate;
- `max_line_amount` guards each line of ordinary postings (and `preview()`) only: reversals, revaluations and closes restate amounts already in the books;
- the income statement leaves out entries whose source is a fiscal-year close;
- a reversal of an adjustment is itself an adjustment.

**Late postings are refused, not rolled forward.** `PeriodClosed` tells the caller to date the entry in an open period. A pipeline that must never stall can catch it and re-date explicitly, keeping the original date in `meta` (BEST_PRACTICES 8.6).

**Gapless numbering serializes per ledger-year.** Every posting in a ledger and fiscal year takes the same counter row lock until commit. Disable `numbering.enabled` for very high-throughput ledgers and number documents instead.

**Balances roll forward only over a contiguous closed history.** The set of closed periods is read once and used both for the certificate totals and for the test: if a period before the last close is not in that set and holds an entry (possible after out-of-order closes with `sequential_close` off, including one that closes while the balance is read), balances fall back to a full scan, which is always correct. With `sequential_close` on, a close first gives every month since the books' start (or first period) a row, so an empty month cannot be skipped; `preparePeriods()` creates no rows before the books' start or behind a close.

**Statements page by key.** `statement()` streams pages of 500 continuing after the last `(entry_date, entry_id[, seq, side])` seen, never by offset: an entry posted mid-stream cannot be shown twice, and the collection can be enumerated again. Detailed and summary statements both take counter-accounts from the whole entry, never from a row's pairing partner.

## Driver support

| | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| Application guards, invariants, reports | yes | yes | yes |
| Row CHECKs (every transfer balanced) | yes | yes (MySQL 8.0.16+, MariaDB) | no |
| Composite FKs (same ledger for accounts, periods and parents; same date; reversal of an original) | yes | yes | yes |
| Triggers: completeness at commit, append-only, account rules, frozen identities | yes | no | no |
| Lock protocol | row locks | row locks | database-level write lock |
| Tested in this repo | yes (incl. two-session lock races) | no | yes |

On MySQL every stored row still balances (CHECKs), but completeness of an entry and append-only rely on the application and the invariant job: MySQL has no deferred constraints. Add your own triggers if you need more.

## Database roles

The triggers stop mistakes and bypasses by **writers that use the application's role**. A session setting such as `accounting.purge_ledger` is not access control: any session can set it. In production:

- the application's role owns no tables and cannot `ALTER` or `DISABLE TRIGGER`; migrations run as a separate role;
- reporting and BI tools get a read-only role;
- nobody runs ad-hoc writes as a superuser. If you must, the invariant job reports a changed entry count or changed totals in closed periods, and rows that break a rule. A well-formed edit of an open period's rows (an amount changed on both sides), or of a closed period's rows that keeps its totals and count (texts, sources, actors, dates inside the period), is not detectable.

Every guard function runs with `search_path = pg_catalog, <schema>, pg_temp`, so a table or function of another schema, or a temporary table, cannot stand in for the real one.

`accounting:verify` reads each ledger in one snapshot (REPEATABLE READ on PostgreSQL, MySQL and MariaDB, outside a caller's transaction). That transaction holds light locks on the accounting tables until the ledger is done: a migration that needs an exclusive lock waits for it, and postings queue behind that migration. Do not run the two together.

## Extending

- **Domain posting rules:** pure functions `(document) → EntryDraft`, unit-tested without a database. Call `Accounting::post` in the document's transaction.
- **Async posting:** keep your own outbox or claims table (BEST_PRACTICES 7.5). The package's idempotency key makes the final write safe to retry.
- **Dimensions:** add columns to `accounting_entries` (per event) or `accounting_transfers` (per side) in your own migration, and extend the view. Keep them off the fingerprint unless they change meaning.
- **Domain invariants:** implement `Invariant`, register it in config.
- **Calendars:** implement `PeriodCalendar`, bind it in config, and add a tiling property test like `CalendarTest::test_periods_tile_time`.

## What is deliberately in the core, and what is not

The core holds everything that shapes **immutable** data, because changing it after go-live means rewriting rows the triggers protect: the transfer's currency columns and per-side parties, period states, the adjustment flag, the per-currency and per-party certificate. Features that only **add** tables on top of `post()` (schedules, allocations, approvals, reconciliations) stay out until needed; adding them later breaks nothing.

## Known limits (v0.1)

- Holds are per document and per hold (no partial settlement); place several holds for partial payouts.

- No reopening of a hard-closed period (by design; BEST_PRACTICES 8.5).
- The exchange result is not split into realized and unrealized (needs open-item matching).
- No accrual schedules, open-item allocation, manual-journal approval workflow, bank reconciliation or tax engine. These only add tables on top of `post()`, so they can come later without touching posted data; BEST_PRACTICES 14, 16 and 17 give the designs.
- No balance sheet report (trial balance + income statement + `postYearEndClose` cover the data; presentation is yours).
- MySQL is untested. Its idempotency-key and party columns use a binary NO PAD collation (`utf8mb4_0900_bin` on MySQL 8, `utf8mb4_nopad_bin` on MariaDB), so keys and parties compare byte for byte, trailing spaces included, as on PostgreSQL and SQLite. Its currency columns keep the default case-insensitive collation; drafts refuse a currency code that is not upper case, so the lookup cannot match `usd` to `USD`. MySQL DDL is not transactional: a migration that fails halfway leaves the tables it created, to drop before retrying. Plain CHECKs on account type, period status and range and currency format exist on PostgreSQL only.
- The close guard (a period set to closed) checks the certificate rows and entry count, not the checksum: a forged checksum is caught by `ClosedPeriodsUnchanged`, not refused.
- The certificate covers totals per account, currency and party and the entry count, not each entry: on MySQL and SQLite, or after a trigger bypass on PostgreSQL, a rewritten description, source, actor or date inside a closed period goes unreported. A per-entry hash would close this gap.
- Chart changes are not versioned: an account's name, parent, `archived_at`, `revaluable` and meta stay editable, with no history, and reports show the current name and hierarchy. Record chart changes in your application's audit log.
- The year-end close sweeps revenue and expense only; temporary equity accounts (dividends, drawings) are yours to close.
- A reopen records who and when, not why.
- Amounts and sums are PHP ints and never saturate: a sum beyond 2^63 inside a draft, revaluation or close throws `InvalidEntry`; one read from the database or totalled in a report throws `OverflowException`.
- `wasRecentlyCreated` tells a fresh post from a replay; a key stays taken after its entry is reversed (post the correction under another purpose), and a replay returns the reversed entry.
- Source, party and actor types are stored as morph class strings: enable a morph map before the first posting and never change an alias.
- No table prefix on the accounting connection (the migrations refuse one).
- Statements stream page by page: an entry committed mid-stream that sorts at or before the last row read is left out unless the statement is enumerated inside one REPEATABLE READ transaction. That covers a backdated entry, and also one dated on the cursor's date whose ULID (made before it committed, or on a server whose clock lags) sorts below the cursor's.
- Integer amounts are PHP `int` parameters: in a file without `strict_types`, PHP coerces a float such as `1000.9` to `1000` with only a deprecation notice. Pass ints (`declare(strict_types=1)` in your posting code turns it into a `TypeError`).
