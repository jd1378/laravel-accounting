<?php

namespace Jd1378\Accounting\Tests\Fixtures;

use Carbon\CarbonImmutable;
use Jd1378\Accounting\Periods\MonthlyCalendar;
use Jd1378\Accounting\Periods\PeriodCalendar;

/** An application's calendar with an easy mistake: its ends are the last day, not the day after. */
class LastDayCalendar implements PeriodCalendar
{
    /** Whether only fiscalYearBounds() makes the mistake. */
    public static bool $yearsOnly = false;

    private MonthlyCalendar $months;

    public function __construct(int $fiscalYearStartMonth = 1)
    {
        $this->months = new MonthlyCalendar($fiscalYearStartMonth);
    }

    public function key(CarbonImmutable $date): string
    {
        return $this->months->key($date);
    }

    public function bounds(string $key): array
    {
        [$start, $end] = $this->months->bounds($key);

        return [$start, self::$yearsOnly ? $end : $end->subDay()];
    }

    public function fiscalYear(string $key): string
    {
        return $this->months->fiscalYear($key);
    }

    public function fiscalYearBounds(string $fiscalYear): array
    {
        [$start, $end] = $this->months->fiscalYearBounds($fiscalYear);

        return [$start, $end->subDay()];
    }
}
