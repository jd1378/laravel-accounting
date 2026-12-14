# Architecture

How the package implements [BEST_PRACTICES.md](BEST_PRACTICES.md), the decisions it makes, and where its limits are.

## Layout

```
config/accounting.php              connection, calendar, caps, close policy, numbering, invariants
database/migrations/
  ..._create_accounting_tables     ledgers, accounts, periods, entries, lines, period_balances, sequences
  ..._add_accounting_database_guards   PostgreSQL CHECKs + triggers (no-op on other drivers)
src/
  Accounting.php                   public API (also the Accounting facade)
  Posting/EntryDraft, DraftLine    immutable-ish builder of an entry; fingerprint
  Posting/Poster                   the single writer: validate, idempotency, write, reverse
  Periods/PeriodManager            lock protocol, period creation, close + certificate
  Periods/*Calendar                PeriodCalendar implementations
  Sequences/SequenceAllocator      gapless counters
  Reports/Balances                 balance, trial balance, statement (roll-forward)
  Invariants/                      Invariant interface, checker, built-in checks
  Models/                          Eloquent models (read side; writes go through Poster)
  Console/VerifyCommand            accounting:verify
```

Dependency direction: `Accounting` → `Poster`, `PeriodManager`, `Balances`, `SequenceAllocator`, `InvariantChecker` → models and the query builder. Nothing depends on HTTP. Posting rules for your domain (which accounts an invoice hits) belong in **your** application, as pure functions that return an `EntryDraft`.

## Tables

| Table | Mutability | Notes |
|---|---|---|
| `accounting_ledgers` | name, owner and dates mutable | currency + scale + timezone define the books |
| `accounting_accounts` | name, parent, archived_at mutable | code, type and ledger immutable; posting rules fixed once used |
| `accounting_periods` | open → closed once | bounds and identity immutable; closed is final |
| `accounting_entries` | append-only | idempotency key, `line_count`, `fingerprint`, `reverses_entry_id` |
| `accounting_lines` | append-only | signed `amount`, denormalized `ledger_id` + `entry_date`, party |
| `accounting_period_balances` | append-only | per-account totals written at close |
| `accounting_sequences` | counter | `(ledger, series, scope)` |

Ids are ULIDs (sortable, safe to expose). Polymorphic references (owner, source, actor, party, closed_by) are `(type, id)` string pairs, so integer, UUID and ULID keys all work.

## Rule → implementation

| Rule (BEST_PRACTICES §) | Application | Database (pgsql) | Invariant |
|---|---|---|---|
| Balanced entries (2, 10.2) | `Poster::validate` | deferred `accounting_entries_balanced` | `EntriesBalance`, `LedgerBalances` |
| No lines added later (10.2) | lines written once in `Poster::write` | `accounting_lines_insert_guard` count check | `EntriesBalance` |
| Append-only (6.1) | `AppendOnly` model trait | `accounting_refuse_change` | `ClosedPeriodsUnchanged` |
| Group / control / archived accounts (3.3) | `Poster::accounts` | line guard (group, party) | `LinesMatchTheirEntry` |
| Account identity immutable (3.2) | `Account::booted` | `accounting_accounts_guard` | n/a |
| Same ledger everywhere (11) | queries scoped by ledger | entry + line guards | `LinesMatchTheirEntry`, `EntriesWithinTheirPeriod` |
| Idempotency (7.1-7.3) | `Poster::post` find / catch unique / fingerprint | unique `accounting_entries_source_unique` | n/a |
| Reversal once, never chained, mirrored (6.2) | `Poster::reverse` | unique `reverses_entry_id`; entry guard | `ReversalsMirrorOriginals` |
| Close lock protocol (8.2) | ledger `FOR SHARE` in `openForPosting`, `FOR UPDATE` in `close` | entry guard takes ledger `FOR SHARE` | n/a |
| Nothing behind the last close (8.3) | `openForPosting` | entry guard | `EntriesWithinTheirPeriod` (recorded after close) |
| Close readiness (8.5) | ended + sequential (config) | closed period frozen | n/a |
| Certificate (8.4) | `PeriodManager::certify` (one function) | `period_balances` append-only | `ClosedPeriodsUnchanged` |
| Gapless numbering (9) | `SequenceAllocator` row lock, in-transaction only | unique `(ledger_id, number)` | `NumbersAreGapless` |
| Dates are dates (5.2) | `Y-m-d` strings; entries written via query builder | `date` columns; line date = entry date | `EntriesWithinTheirPeriod` |
| Books start, future cap (5.4) | `openForPosting`, `Poster::validate` | entry guard (start) | n/a |
| Derived balances, roll-forward (13) | `Balances::netByAccount` | n/a | `ClosedPeriodsUnchanged` |
| Purge escape hatch (6.5) | `Accounting::purgeLedger` | `accounting.purge` GUC, DELETE only | n/a |

## Decisions

**Header + lines, signed amounts.** Compound entries are atomic. Balance is `SUM(amount) = 0`, enforced at commit by a deferred constraint trigger. See BEST_PRACTICES 2.2 for the trade-off against balanced-pair rows.

**Row locks, not advisory locks.** Posting share-locks the ledger row; closing locks it for update. This is portable across drivers (MySQL `LOCK IN SHARE MODE`; SQLite serializes writers anyway), visible in `pg_locks`, and free of hash collisions. The cost: a close waits for in-flight postings of that ledger, and a ledger row cannot be updated (renamed) while postings run. Both are acceptable.

**Fingerprint excludes date and text.** A retry across midnight or with a reworded description is still a retry. Two genuinely different postings of the same source and role with identical lines but different dates would be treated as one. That is correct: give them different roles.

**Reversal is idempotent per original.** The reversal's idempotency key is `(Entry, original id, 'reversal')`, so reversing twice returns the first reversal (with its original reason).

**Closed is final.** No reopen API (BEST_PRACTICES 8.5 explains what a safe reopen needs). Corrections post into the open period.

**Late postings are refused, not rolled forward.** `PeriodClosed` tells the caller to date the entry in an open period. A pipeline that must never stall can catch it and re-date explicitly, keeping the original date in `meta` (BEST_PRACTICES 8.6).

**Gapless numbering serializes per ledger-year.** Every posting in a ledger and fiscal year takes the same counter row lock until commit. Disable `numbering.enabled` for very high-throughput ledgers and number documents instead.

**Balances roll forward only when `sequential_close` is on.** Otherwise they fall back to a full line scan, which is always correct.

## Driver support

| | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| Application guards, invariants, reports | yes | yes | yes |
| CHECK constraints, append-only + balance triggers | yes | no | no |
| Lock protocol | row locks | row locks | database-level write lock |
| Tested in this repo | yes (incl. two-session lock races) | no | yes |

On MySQL, add your own triggers if you need database-level guarantees. MySQL has no deferred constraints, so the balance check must stay in the application plus the invariant job.

## Extending

- **Domain posting rules:** pure functions `(document) → EntryDraft`, unit-tested without a database. Call `Accounting::post` in the document's transaction.
- **Async posting:** keep your own outbox or claims table (BEST_PRACTICES 7.5). The package's idempotency key makes the final write safe to retry.
- **Dimensions:** add columns to `accounting_lines` in your own migration and pass them through `meta` or a subclassed draft. Keep them off the fingerprint unless they change meaning.
- **Domain invariants:** implement `Invariant`, register it in config.
- **Calendars:** implement `PeriodCalendar`, bind it in config, and add a tiling property test like `CalendarTest::test_periods_tile_time`.

## Known limits (v0.1)

- Single currency per ledger (multi-currency design in BEST_PRACTICES 4.5).
- No year-end closing helper; post it as a normal entry with role `year_end_close`.
- No reopen, no bank reconciliation, no tax engine. These are application concerns, and BEST_PRACTICES 15-16 gives the designs.
- MySQL is untested.
