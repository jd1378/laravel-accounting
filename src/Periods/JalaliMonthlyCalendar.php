<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use IntlCalendar;
use InvalidArgumentException;
use RuntimeException;

/**
 * Persian (Solar Hijri) months via ICU. Keys look like "1405-09". Bounds are
 * Gregorian dates, so the database never needs to know the Persian calendar.
 * The fiscal year is named after the Persian year it starts in: with a start
 * month of 7 (Mehr), 1405-07 .. 1406-06 is fiscal year "1405".
 */
final class JalaliMonthlyCalendar implements PeriodCalendar
{
    public function __construct(private readonly int $fiscalYearStartMonth = 1)
    {
        if ($fiscalYearStartMonth < 1 || $fiscalYearStartMonth > 12) {
            throw new InvalidArgumentException('fiscal_year_start_month must be 1..12');
        }
        if (! class_exists(IntlCalendar::class)) {
            throw new RuntimeException('JalaliMonthlyCalendar needs ext-intl.');
        }
    }

    public function key(CarbonImmutable $date): string
    {
        $cal = $this->calendar();
        // Noon UTC of the calendar date: immune to any DST or offset edge.
        $cal->setTime((float) CarbonImmutable::create($date->year, $date->month, $date->day, 12, 0, 0, 'UTC')->getTimestampMs());

        $year = $cal->get(IntlCalendar::FIELD_YEAR);
        if ($year < 1) {
            throw new InvalidArgumentException("The Persian calendar starts on 0622-03-21 (got {$date->toDateString()}).");
        }

        return sprintf('%04d-%02d', $year, $cal->get(IntlCalendar::FIELD_MONTH) + 1);
    }

    public function bounds(string $key): array
    {
        [$y, $m] = $this->parse($key);
        $start = $this->gregorian($y, $m);
        $end = $m === 12 ? $this->gregorian($y + 1, 1) : $this->gregorian($y, $m + 1);

        return [$start, $end];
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

        $start = $this->fiscalYearStartMonth;

        return [$this->gregorian((int) $fiscalYear, $start), $this->gregorian((int) $fiscalYear + 1, $start)];
    }

    private function gregorian(int $year, int $month): CarbonImmutable
    {
        $cal = $this->calendar();
        $cal->clear();
        // Field-wise: the 6-argument set() is deprecated since PHP 8.3.
        $cal->set(IntlCalendar::FIELD_EXTENDED_YEAR, $year);
        $cal->set(IntlCalendar::FIELD_MONTH, $month - 1);
        $cal->set(IntlCalendar::FIELD_DAY_OF_MONTH, 1);
        $cal->set(IntlCalendar::FIELD_HOUR_OF_DAY, 12);
        $ms = $cal->getTime();
        if ($ms === false) {
            throw new RuntimeException("ICU could not resolve {$year}-{$month}");
        }

        return CarbonImmutable::createFromTimestampMs((int) $ms, 'UTC')->startOfDay();
    }

    private function calendar(): IntlCalendar
    {
        $cal = IntlCalendar::createInstance('UTC', 'fa_IR@calendar=persian');
        if ($cal === null) {
            throw new RuntimeException('ICU has no Persian calendar.');
        }

        return $cal;
    }

    /** @return array{0: int, 1: int} */
    private function parse(string $key): array
    {
        if (! preg_match('/\A(\d{4})-(0[1-9]|1[0-2])\z/', $key, $m)) {
            throw new InvalidArgumentException("Not a Jalali period key: {$key}");
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
