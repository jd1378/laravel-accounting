# Architecture

How the package implements [BEST_PRACTICES.md](BEST_PRACTICES.md), the decisions it makes, and where its limits are.

## Layout

```
config/accounting.php              connection, calendar, fx trading account, caps, close policy, numbering, invariants
database/migrations/
  ..._create_accounting_tables     currencies, ledgers, accounts, periods, entries, lines, period_balances, sequences
  ..._add_accounting_database_guards   PostgreSQL CHECKs + triggers (no-op on other drivers)
src/
  Accounting.php                   public API (also the Accounting facade)
  Posting/EntryDraft, DraftLine    immutable-ish builder of an entry; fingerprint
  Posting/Poster                   the single writer: validate, idempotency, write, reverse
  Periods/PeriodManager            lock protocol, period creation, soft close / reopen / hard close + certificate
  Closing/PeriodEnd                revaluation, fiscal year-end close
  Currencies/CurrencyBook          currency registry (code + scale)
  Periods/*Calendar                PeriodCalendar implementations
  Sequences/SequenceAllocator      gapless counters
  Reports/Balances                 balance (base or a currency), trial balance, income statement, statement
  Invariants/                      Invariant interface, checker, built-in checks
  Models/                          Eloquent models (read side; writes go through Poster)
  Console/VerifyCommand            accounting:verify
```

Dependency direction: `Accounting` → `Poster`, `PeriodManager`, `PeriodEnd`, `Balances`, `SequenceAllocator`, `CurrencyBook`, `InvariantChecker` → models and the query builder. Nothing depends on HTTP, queues or client sync. Posting rules for your domain (which accounts an invoice hits), currency conversion and sync all belong in **your** application; the application hands the ledger an `EntryDraft` of integers.

## Tables

| Table | Mutability | Notes |
|---|---|---|
| `accounting_currencies` | name mutable | code and scale (0..8) never change; scale is metadata, never used in arithmetic |
| `accounting_ledgers` | name and owner mutable | `base_currency` (IAS 21 functional currency), timezone and start date frozen once entries exist |
| `accounting_accounts` | name, parent, archived_at, `revaluable` mutable | code, type and ledger immutable; `is_postable`, `requires_party`, `fixed_currency` frozen once used; parent is a group of the same ledger and type, no cycles |
| `accounting_periods` | open ⇄ soft_closed → closed | `[starts_on, ends_before)` and identity immutable; records who soft-closed, reopened and hard-closed; closed is final |
| `accounting_entries` | append-only | idempotency key `(source_type, source_id, purpose)`, `line_count`, `fingerprint`, `reverses_entry_id`, `is_adjustment` |
| `accounting_lines` | append-only | `currency` + signed `amount` (how much of it) + signed `base_amount` (effect in the base currency), denormalized `ledger_id` + `entry_date`, party |
| `accounting_period_balances` | append-only | per account and currency: `net_amount`, `base_debit`, `base_credit`, written at hard close |

**One vocabulary everywhere.** `amount` always means "how much of this line's `currency`"; `base_amount` always means "this line's effect on the books in the ledger's base currency": usually what `amount` was worth when posted, or, with `amount` 0, a revaluation, exchange-result or rounding adjustment. The draft API uses the same pair (`debit($code, $amount, currency:, baseAmount:)`), and `balance(..., currency:)` reads either.
| `accounting_sequences` | counter | `(ledger, series, scope)` |

Ids are ULIDs (sortable, safe to expose). Polymorphic references (owner, source, actor, party, closed_by) are `(type, id)` string pairs, so integer, UUID and ULID keys all work.

## Rule → implementation

| Rule (BEST_PRACTICES §) | Application | Database (pgsql) | Invariant |
|---|---|---|---|
| Balanced entries, in base amounts and per currency (2, 4.5, 10.2) | `Poster::resolve` | deferred `accounting_entries_balanced` | `EntriesBalance`, `LedgerBalances` |
| Currency rules: `amount` = `base_amount` on base-currency lines, fixed-currency accounts (4.5) | `Poster::resolve`, `Poster::accounts` | line guard; `accounting_currencies_guard` | `LinesMatchTheirEntry` |
| Exchanges net through the trading account (4.5) | `Poster::resolve` adds the lines | per-currency balance at commit | `EntriesBalance` |
| Soft close: adjustments only (8.1) | `periodForPosting(…, adjustment)` | entry guard | n/a |
| No lines added later (10.2) | lines written once in `Poster::write` | `accounting_lines_insert_guard` count check | `EntriesBalance` |
| Append-only (6.1) | `AppendOnly` model trait | `accounting_refuse_change` | `ClosedPeriodsUnchanged` |
| Group / control / archived accounts (3.3) | `Poster::accounts` | line guard (group, party) | `LinesMatchTheirEntry` |
| Account identity immutable, valid hierarchy (3.2, 3.3) | `Account::booted` | `accounting_accounts_guard` | n/a |
| Ledger identity frozen once posted to (4.1, 5.2) | `Ledger::booted` | `accounting_ledgers_guard` | n/a |
| Same ledger everywhere (11) | queries scoped by ledger | entry + line guards | `LinesMatchTheirEntry`, `EntriesWithinTheirPeriod` |
| Idempotency (7.1-7.3) | `Poster::post` find / catch unique / fingerprint | unique `accounting_entries_source_unique` | n/a |
| Reversal once, never chained, mirrored (6.2) | `Poster::reverse`; any draft with `reversing()` is checked to be an exact same-ledger mirror | unique `reverses_entry_id`; entry guard | `ReversalsMirrorOriginals` |
| Close lock protocol (8.2) | ledger `FOR SHARE` in `lockForPosting`, `FOR UPDATE` in `close` | entry guard takes ledger `FOR SHARE` | n/a |
| Nothing behind the last close (8.3) | `periodForPosting` | entry and line guards | `ClosedPeriodsUnchanged` |
| Close readiness (8.5) | ended + sequential (config) | closed period frozen | n/a |
| Certificate (8.4) | `PeriodManager::certify` (one function) | `period_balances` append-only | `ClosedPeriodsUnchanged` |
| Gapless numbering (9) | `SequenceAllocator` row lock, in-transaction only | unique `(ledger_id, number)` | `NumbersAreGapless` |
| Dates are dates (5.2) | `Y-m-d` strings; entries written via query builder | `date` columns; line date = entry date | `EntriesWithinTheirPeriod` |
| Books start, future cap (5.4) | `periodForPosting`, `Poster::validate` | entry guard (start) | n/a |
| Derived balances, roll-forward (13) | `Balances::netByAccount` | n/a | `ClosedPeriodsUnchanged` |
| Purge escape hatch (6.5) | `Accounting::purgeLedger` | `accounting.purge_ledger = <id>`: DELETE of that ledger only, inserts into it refused | n/a |

## Decisions

**Header + lines, signed amounts.** Compound entries are atomic. Balance is `SUM(amount) = 0`, enforced at commit by a deferred constraint trigger. See BEST_PRACTICES 2.2 for the trade-off against balanced-pair rows.

**Row locks, not advisory locks.** Posting share-locks the ledger row; closing locks it for update. This is portable across drivers (MySQL `LOCK IN SHARE MODE`; SQLite serializes writers anyway), visible in `pg_locks`, and free of hash collisions. The cost: a close waits for in-flight postings of that ledger, and a ledger row cannot be updated (renamed) while postings run. Both are acceptable.

**Fingerprint excludes date and text.** A retry across midnight or with a reworded description is still a retry. Two genuinely different postings of the same source and purpose with identical lines but different dates would be treated as one. That is correct: give them different purposes.

**Reversal is idempotent per original.** The reversal's idempotency key is `('accounting_entry', original id, 'reversal')`, so reversing twice returns the first reversal (with its original reason). The source type is a fixed string, so apps that enforce a morph map need no entry for `Entry`.

**Reversal dating.** By default a reversal is dated on the original's date while that period is open (the period then shows the truth), otherwise today in the ledger's timezone. Pass `$date` to override, for example to book a material prior-period correction your own way (BEST_PRACTICES 6.2).

**Lock order: ledger, counter, period.** Posting share-locks the ledger, then takes the number counter, then reads or creates the period row. Pre-create period rows with `Accounting::preparePeriods()` from a scheduled job. Then postings only read period rows, and two transactions that each post into several new periods cannot deadlock on each other's uncommitted period rows. Two transactions that post into two fiscal years in opposite orders can still deadlock on the counters; Laravel raises `DeadlockException`, and the caller retries.

**READ COMMITTED is required** for the idempotency race path. After a unique violation the poster re-reads the winning entry. Under REPEATABLE READ (MySQL's default, or a caller's outer transaction) the winner is invisible to the snapshot, so the original `UniqueConstraintViolationException` is rethrown and the caller must retry the transaction.

**Soft close, then hard close.** `softClosePeriod()` stops ordinary postings while drafts marked `->asAdjustingEntry()` (accruals, audit adjustments, revaluation, the year-end close) still post. `reopenPeriod()` undoes a soft close; it also reopens later soft-closed periods, so a soft close never sits after an open period. `hardClosePeriod()` is final and certifies. `postYearEndClose()` only posts the closing entry; it locks no period. The usual cadence: soft-close each month a few days after it ends, revalue, then hard-close once the year's audit is done. Who may post adjustments is your application's authorization decision.

**The application converts currencies; the ledger stores integers.** A line in another currency carries its `amount` (minor units of that currency) and its `base_amount`. The ledger never sees a rate. This keeps decimal arithmetic, rate sources and rounding policy in one place: yours. The ledger still enforces balance in base amounts and per currency, adds the trading lines for exchanges, and absorbs at most 1 per line of conversion rounding where no exchange took place; anything more is refused.

**One trading account, two jobs.** `accounting.exchange.trading_account` nets every exchange and is the counter-account of every revaluation. Its balance per currency is the open position; its base balance is the exchange result (realized and unrealized together). Separate realized from unrealized only if you need it: that requires open-item matching.

**Typos never become exchange results.** Before any trading line is added, the caller's lines must balance in base amounts (within 1 per foreign line), and unbalanced amounts must span at least two currencies (an exchange). A realized difference at settlement goes on an explicit `->exchangeGain()` / `->exchangeLoss()` line. The trading account must be postable, take every currency and need no party; that is checked when it is first used.

**Revaluation and year-end close are re-runnable and locked.** Each run reads balances and posts under the ledger's exclusive lock, so nothing lands in between. It posts only what is still left (a supplementary entry with purpose `revaluation:2`, `year_end_close:2`, ...), and nothing when nothing is left. A retry or a late adjustment is therefore handled without conflicts. Further rules:
- years close in order;
- a year-end close is never reversed (post the adjustment and re-run `postYearEndClose()`);
- a revaluation cannot be dated before an existing one;
- the income statement leaves out entries whose source is a fiscal-year close;
- a reversal of an adjustment is itself an adjustment.

**Late postings are refused, not rolled forward.** `PeriodClosed` tells the caller to date the entry in an open period. A pipeline that must never stall can catch it and re-date explicitly, keeping the original date in `meta` (BEST_PRACTICES 8.6).

**Gapless numbering serializes per ledger-year.** Every posting in a ledger and fiscal year takes the same counter row lock until commit. Disable `numbering.enabled` for very high-throughput ledgers and number documents instead.

**Balances roll forward only over a contiguous closed history.** If any entry dated before the last close sits in a still-open period (possible after out-of-order closes with `sequential_close` off), balances fall back to a full line scan, which is always correct.

## Driver support

| | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| Application guards, invariants, reports | yes | yes | yes |
| CHECK constraints, append-only + balance triggers | yes | no | no |
| Lock protocol | row locks | row locks | database-level write lock |
| Tested in this repo | yes (incl. two-session lock races) | no | yes |

On MySQL, add your own triggers if you need database-level guarantees. MySQL has no deferred constraints, so the balance check must stay in the application plus the invariant job.

## Database roles

The triggers stop mistakes and bypasses by **writers that use the application's role**. A session setting such as `accounting.purge_ledger` is not access control: any session can set it. In production:

- the application's role owns no tables and cannot `ALTER` or `DISABLE TRIGGER`; migrations run as a separate role;
- reporting and BI tools get a read-only role;
- nobody runs ad-hoc writes as a superuser. If you must, the invariant job will report what changed.

## Extending

- **Domain posting rules:** pure functions `(document) → EntryDraft`, unit-tested without a database. Call `Accounting::post` in the document's transaction.
- **Async posting:** keep your own outbox or claims table (BEST_PRACTICES 7.5). The package's idempotency key makes the final write safe to retry.
- **Dimensions:** add columns to `accounting_lines` in your own migration and pass them through `meta` or a subclassed draft. Keep them off the fingerprint unless they change meaning.
- **Domain invariants:** implement `Invariant`, register it in config.
- **Calendars:** implement `PeriodCalendar`, bind it in config, and add a tiling property test like `CalendarTest::test_periods_tile_time`.

## What is deliberately in the core, and what is not

The core holds everything that shapes **immutable** data, because changing it after go-live means rewriting rows the triggers protect: the line's currency columns, period states, the adjustment flag, the per-currency certificate. Features that only **add** tables on top of `post()` (schedules, allocations, approvals, reconciliations) stay out until needed; adding them later breaks nothing.

## Known limits (v0.1)

- No reopening of a hard-closed period (by design; BEST_PRACTICES 8.5).
- The exchange result is not split into realized and unrealized (needs open-item matching).
- No accrual schedules, open-item allocation, manual-journal approval workflow, bank reconciliation or tax engine. These only add tables on top of `post()`, so they can come later without touching posted data; BEST_PRACTICES 14, 16 and 17 give the designs.
- No balance sheet report (trial balance + income statement + `postYearEndClose` cover the data; presentation is yours).
- MySQL is untested.
- Amounts and sums are PHP ints; a sum beyond 2^63 throws `OverflowException` rather than saturating.
