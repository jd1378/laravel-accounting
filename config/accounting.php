<?php

use Jd1378\Accounting\Invariants\Checks;
use Jd1378\Accounting\Periods\MonthlyCalendar;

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
    | The period calendar. Must implement Periods\PeriodCalendar.
    | MonthlyCalendar: Gregorian months. JalaliMonthlyCalendar: Persian months
    | (ext-intl). Both start the fiscal year at `fiscal_year_start_month`
    | (1 = January or Farvardin); a custom calendar is built by the container.
    */
    'calendar' => MonthlyCalendar::class,
    'fiscal_year_start_month' => 1,

    'exchange' => [
        // Code of the exchange account. Every entry that exchanges
        // currencies, every rounding difference, realized exchange gain or
        // loss and revaluation goes through it; you never write to it
        // directly. Its base balance is your exchange result. Its units per
        // currency are not your open position in general (lines on revenue,
        // expense or equity accounts in that currency never reach it): read
        // positions from asset and liability units. A revenue-type
        // "Exchange gains and losses" account puts that result in P&L. Must
        // take every currency, need no party and allow negative balances.
        // null = entries cannot mix currencies.
        'account' => null,
    ],

    'posting' => [
        // Hard cap per line, on its base amount in minor units: a typo with six extra zeros
        // becomes a validation error, not a row. null disables the cap.
        'max_line_amount' => 100_000_000_000_000,

        // How far past today (ledger timezone) an entry may be dated.
        // null = unlimited. Future-dated entries are a common fraud and
        // fat-finger vector; keep this small.
        'max_future_days' => 31,
    ],

    'periods' => [
        // Refuse to (soft-)close a period while an earlier one is still open.
        'sequential_close' => true,

        // Refuse to close a period before its last day has passed.
        'allow_early_close' => false,
    ],

    'numbering' => [
        // Give every entry a gapless number per ledger and fiscal year.
        // Costs: postings within one ledger-year serialize on one row lock.
        // Both settings apply to fiscal years with no posting yet: a year
        // keeps the numbering its first posting had, so its late entries
        // (year-end close, adjustments) follow it after a change. A year's
        // first postings wait for each other, so processes on old and new
        // settings (a rolling deploy) cannot start it twice.
        'enabled' => true,
        // The entry-number prefix (SERIES-FY-000001): no '-', and short enough
        // that the number fits 32 characters with ten digits (16 characters
        // with a four-digit fiscal year). nextNumber() refuses every series
        // entries used, and a fiscal year's first entry refuses a counter
        // that already numbered documents.
        'series' => 'JE',
    ],

    /*
    | Checks run by `php artisan accounting:verify`. Add your own domain
    | invariants (e.g. "AR control balance equals open invoices") by
    | implementing Invariants\Invariant and listing the class here.
    */
    'invariants' => [
        Checks\EntriesBalance::class,
        Checks\LedgerBalances::class,
        Checks\TransfersMatchTheirAccounts::class,
        Checks\EntriesWithinTheirPeriod::class,
        Checks\ReversalsMirrorOriginals::class,
        Checks\ClosedPeriodsUnchanged::class,
        Checks\NumbersAreGapless::class,
        Checks\NeverNegativeBalances::class,
        Checks\EmptyHoldingsCarryNoValue::class,
    ],
];
