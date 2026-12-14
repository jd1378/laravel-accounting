<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Gregorian calendar months. The fiscal year is named after the calendar year
 * it starts in: with a July start, 2026-07 .. 2027-06 is fiscal year "2026".
 */
final class MonthlyCalendar implements PeriodCalendar
{
    public function __construct(private readonly int $fiscalYearStartMonth = 1)
    {
        if ($fiscalYearStartMonth < 1 || $fiscalYearStartMonth > 12) {
            throw new InvalidArgumentException('fiscal_year_start_month must be 1..12');
        }
    }

    /** By the date's own wall date (Y-m), whatever its timezone. */
    public function key(CarbonImmutable $date): string
    {
        return $date->format('Y-m');
    }

    public function bounds(string $key): array
    {
        [$y, $m] = $this->parse($key);
        $start = CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'UTC');

        return [$start, $start->addMonthNoOverflow()];
    }

    public function fiscalYear(string $key): string
    {
        [$y, $m] = $this->parse($key);

        return sprintf('%04d', $m >= $this->fiscalYearStartMonth ? $y : $y - 1);
    }

    public function fiscalYearBounds(string $fiscalYear): array
    {
        if (! preg_match('/\A\d{4}\z/', $fiscalYear)) {
            throw new InvalidArgumentException("Not a fiscal year: {$fiscalYear}");
        }
        $start = CarbonImmutable::create((int) $fiscalYear, $this->fiscalYearStartMonth, 1, 0, 0, 0, 'UTC');

        return [$start, $start->addMonthsNoOverflow(12)];
    }

    /** @return array{0: int, 1: int} */
    private function parse(string $key): array
    {
        if (! preg_match('/\A(\d{4})-(0[1-9]|1[0-2])\z/', $key, $m)) {
            throw new InvalidArgumentException("Not a monthly period key: {$key}");
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
