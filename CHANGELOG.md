# Changelog

All notable changes to this package are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## What a version number promises

- **Public API:** the `Accounting` class and its facade, `Holds`, `EntryDraft`, `Allocation`, the models' documented properties, the report objects, the enums, the exceptions, the `PeriodCalendar` and `Invariant` interfaces, the configuration keys, and the exit codes of `accounting:verify`. Everything marked `@internal` can change in any release.
- **Database:** a released migration is never edited. Schema changes ship as new migrations, so `php artisan migrate` upgrades an existing ledger. If you published the migrations, run `php artisan vendor:publish --tag=accounting-migrations` again after upgrading: it adds the new ones and leaves yours as they are.
- **Stricter checks:** a minor release may add an invariant to `accounting:verify`, or refuse input that would have written wrong books. Such changes are listed under "Changed" or "Fixed".
- **MySQL and MariaDB** are experimental and not covered by these promises until they are tested in CI.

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

[1.0.0]: https://github.com/jd1378/laravel-accounting/releases/tag/v1.0.0
