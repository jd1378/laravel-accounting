<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use IntlCalendar;
use InvalidArgumentException;
use RuntimeException;

/**
 * Persian (Solar Hijri) months via ICU; the fiscal year starts on 1 Farvardin.
 * Keys look like "1405-09". Bounds are Gregorian dates, so the database
 * never needs to know the Persian calendar.
 */
final class JalaliMonthlyCalendar implements PeriodCalendar
{
    public function __construct()
    {
        if (! class_exists(IntlCalendar::class)) {
            throw new RuntimeException('JalaliMonthlyCalendar needs ext-intl.');
        }
    }

    public function key(CarbonImmutable $date): string
    {
        $cal = $this->calendar();
        // Noon UTC of the calendar date: immune to any DST or offset edge.
        $cal->setTime((float) CarbonImmutable::create($date->year, $date->month, $date->day, 12, 0, 0, 'UTC')->getTimestampMs());

        return sprintf('%04d-%02d', $cal->get(IntlCalendar::FIELD_YEAR), $cal->get(IntlCalendar::FIELD_MONTH) + 1);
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
        return sprintf('%04d', $this->parse($key)[0]);
    }

    public function fiscalYearBounds(string $fiscalYear): array
    {
        if (! preg_match('/\A\d{4}\z/', $fiscalYear)) {
            throw new InvalidArgumentException("Not a fiscal year: {$fiscalYear}");
        }

        return [$this->gregorian((int) $fiscalYear, 1), $this->gregorian((int) $fiscalYear + 1, 1)];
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
