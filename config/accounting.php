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
    | MonthlyCalendar: Gregorian months, fiscal year starting at
    | `fiscal_year_start_month`. JalaliMonthlyCalendar: Persian months (ext-intl).
    */
    'calendar' => MonthlyCalendar::class,
    'fiscal_year_start_month' => 1,

    'exchange' => [
        // Code of the currency trading account. Every entry that exchanges
        // currencies, and every revaluation, nets each currency through it.
        // Its balance per currency is your open position in that currency;
        // its base-currency balance is your exchange result (realized and
        // unrealized). A revenue-type "Exchange gains and losses" account
        // puts that result in P&L. Must accept every currency and need no
        // party. null = entries cannot mix currencies.
        'trading_account' => null,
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
        'enabled' => true,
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
        Checks\LinesMatchTheirEntry::class,
        Checks\EntriesWithinTheirPeriod::class,
        Checks\ReversalsMirrorOriginals::class,
        Checks\ClosedPeriodsUnchanged::class,
        Checks\NumbersAreGapless::class,
    ],
];
