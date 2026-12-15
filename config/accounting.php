<?php

use Jd1378\Accounting\Periods\MonthlyCalendar;

/*
| Every key has a default in code: a published copy of this file may leave
| keys out, and a key added by a later release is never read as null.
*/
return [

    /*
    | Database connection for every accounting table. null = the default.
    | Ledger writes must share a transaction with the documents that cause
    | them, so this should be the same connection your domain models use.
    */
    'connection' => env('ACCOUNTING_DB_CONNECTION'),

    /*
    | Run the package migrations automatically. Set false and publish them
    | (php artisan vendor:publish --tag=accounting-migrations) to edit them.
    */
    'run_migrations' => true,

    /*
    | Defaults for a new ledger. Each ledger stores its own copy when it is
    | created (createLedger() can override them), so changing these never
    | touches an existing ledger.
    |
    | calendar: a Periods\PeriodCalendar class, built by the container with
    | the fiscal year start as $fiscalYearStartMonth. MonthlyCalendar:
    | Gregorian months. JalaliMonthlyCalendar: Persian months (ext-intl).
    | fiscal_year_start_month: 1 = January (or Farvardin).
    */
    'calendar' => MonthlyCalendar::class,
    'fiscal_year_start_month' => 1,

    'exchange' => [
        // Code of the exchange account a new ledger uses (null = its entries
        // cannot mix currencies until one is set). It must be a postable
        // revenue or expense account that takes every currency, needs no
        // party, may go negative, is not revaluable and not archived.
        // Exchanges, conversion rounding, realized exchange results and
        // revaluations go through it; nothing writes to it directly.
        'account' => null,
    ],

    'posting' => [
        // Cap on each line's base amount, in minor units: an overflow and
        // sanity guard, null to disable. It does not catch a typo below it, so
        // set it to the largest line your business can really post.
        'max_line_amount' => 100_000_000_000_000,

        // How far past today (ledger timezone) an entry may be dated.
        // null = unlimited. Future-dated entries are a common fraud and
        // fat-finger vector; keep this small.
        'max_future_days' => 31,
    ],

    'periods' => [
        // Soft-close a period only when every earlier one is soft- or
        // hard-closed, and hard-close it only when every earlier one is
        // hard-closed.
        'sequential_close' => true,

        // Allow closing a period (and a fiscal year) before its last day has passed.
        'allow_early_close' => false,
    ],

    'numbering' => [
        // Give every entry a gapless number per ledger and fiscal year
        // (SERIES-FY-000001). Off by default because of its cost: all
        // postings of one ledger-year then wait for each other on one counter
        // row until they commit. Turn it on, before the first posting, where
        // the law or your auditor asks for numbered journal entries.
        //
        // A fiscal year keeps the numbering of its first posting: a change
        // here applies from the next fiscal year with no posting.
        'enabled' => false,
        // No '-', and at most 16 characters with a four-digit fiscal year.
        'series' => 'JE',
    ],

    /*
    | Your own checks for `php artisan accounting:verify` (implement
    | Invariants\Invariant). The built-in checks always run as well.
    */
    'invariants' => [],
];
