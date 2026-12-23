# Changelog

All notable changes to this package are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## What a version number promises

- **Public API:** the `Accounting` class and its facade, `Holds`, `EntryDraft`, `Allocation`, the models' documented properties, the report objects, the enums, the exceptions, the `PeriodCalendar` and `Invariant` interfaces, the configuration keys, and the exit codes of `accounting:verify`. Everything marked `@internal` can change in any release.
- **Database:** a released migration is never edited. Schema changes ship as new migrations, so `php artisan migrate` upgrades an existing ledger. If you published the migrations, run `php artisan vendor:publish --tag=accounting-migrations` again after upgrading: it adds the new ones and leaves yours as they are.
- **Stricter checks:** a minor release may add an invariant to `accounting:verify`, or refuse input that would have written wrong books. Such changes are listed under "Changed" or "Fixed".
- **MySQL and MariaDB** are experimental and not covered by these promises until they are tested in CI.

## [1.1.1] - 2026-12-23

### Fixed

- **`accounting:verify`:** a transfer moved to another ledger by a raw write is reported as missing from its entry. Before, one moved to a ledger that does not exist was not reported at all.
- **Revaluation:** when later revaluations block a run, the refusal names a date that is accepted: the latest of them, or its reversal's date when that is later. Before, it named the earliest one, and a run on that date was refused again.
- **Revaluation:** the 2^62 limit also applies to an account's parties together, which is what `accounting:verify` adds up. Before, parties that each stayed below it could pass it as one account.
- **Input:** a ledger owner changed on an existing ledger is checked like one given to `createLedger()`, and `Holds` refuses a NUL byte in a document's morph type. PostgreSQL cuts text there, so `status()` could answer for another document.

## [1.1.0] - 2026-12-23

### Fixed

- **Holds:** a hold's outcome is never dated before its placement. A server whose clock was behind could end a hold the day before it began, leaving the held account below zero at the end of the earlier day.
- **Idempotency:** a retry is no longer refused as a conflict when the ledger's base currency changed while a worker still held the old `Ledger` model. The fingerprint is now taken from the locked ledger row.
- **Calendars:** a calendar whose `bounds()` or `fiscalYearBounds()` returns the last day instead of the day after is refused with a `LogicException`. Before, a close looped forever while holding the ledger's lock, and a year-end close could leave out the year's last day without any error.
- **Reports:** a party whose morph type contains `:` no longer reads another party's totals from hard-closed periods.
- **Reports:** a report of a purged ledger, or of one of its accounts, throws `LedgerNotFound` instead of answering with zeros. A balance is signed by the account as stored, not by a model loaded before its `contra` flag changed.
- **Currencies:** deleting a currency runs in a savepoint, so the foreign key's refusal on PostgreSQL no longer aborts the caller's transaction. On SQLite, deleting a currency without `foreign_key_constraints` is refused, as posting already was.
- **Revaluation:** a callback result of 2^62 or more in size is refused, so a run cannot leave a balance that `accounting:verify` warns of. When several reversals block a revaluation, the refusal names the latest one.
- **Input:** empty or blank ledger names, account codes and account names are refused. An exchange account code set on an existing ledger is checked for length, and a NUL byte in `numbering.series` or in a currency name changed later is refused.
- **Messages:** the Persian calendar's first day is 0622-03-21, the first day it accepts.

### Changed

- **`accounting:verify` reports more:** entries whose period row is gone, accounts and periods of a deleted ledger row (when every ledger is checked), a year-end close or revaluation whose key or date is not the one the package gives it, and a period hard-closed before it ended (`attention` when `allow_early_close` let it close before it began).
- **Ledger and account timestamps are UTC**, like every other recorded time. Rows written before were in `app.timezone`. If that is not UTC, convert them once. On PostgreSQL, with your timezone in place of `Asia/Tehran`: `UPDATE accounting_ledgers SET created_at = (created_at AT TIME ZONE 'Asia/Tehran') AT TIME ZONE 'UTC', updated_at = (updated_at AT TIME ZONE 'Asia/Tehran') AT TIME ZONE 'UTC';` and the same for `accounting_accounts`.
- **Documentation:** SQLite is documented as fit for tests and development, not for real books ("Driver support" in ARCHITECTURE.md), and "Known limits" lists what `accounting:verify` cannot see when someone can write every table.

## [1.0.0] - 2026-12-16

First release.

### Added

- **Posting:** one write API (`increase()` / `decrease()`), stored as balanced transfers. Idempotent per source document and purpose, with previews, reversals and adjusting entries.
- **Several currencies:** integer amounts only, an exchange account filled in automatically, realized gains and losses, and revaluation.
- **Wallets:** balances that never go negative without a stored balance, and withdrawal holds that settle or release exactly once.
- **Periods:** soft close, reopen and a final, certified hard close; a re-runnable year-end close; Gregorian and Jalali calendars with any fiscal-year start.
- **Reports:** balances, trial balance, income statement, and account statements that stream.
- **Integrity:** on PostgreSQL, triggers for append-only rows, complete entries, account rules and closed periods; on every database, composite foreign keys and `php artisan accounting:verify`.
- **Numbering:** optional gapless entry numbers, and `nextNumber()` for your own documents.
- **Guides:** [ARCHITECTURE.md](docs/ARCHITECTURE.md) for the design and production setup, and [BEST_PRACTICES.md](docs/BEST_PRACTICES.md) for the reasoning.

### Supported

PHP 8.2+, Laravel 11, 12 and 13. PostgreSQL 14+ has the full guarantees; SQLite has the application checks and foreign keys. See "Known limits" in [ARCHITECTURE.md](docs/ARCHITECTURE.md#known-limits).

[1.1.1]: https://github.com/jd1378/laravel-accounting/releases/tag/v1.1.1
[1.1.0]: https://github.com/jd1378/laravel-accounting/releases/tag/v1.1.0
[1.0.0]: https://github.com/jd1378/laravel-accounting/releases/tag/v1.0.0
