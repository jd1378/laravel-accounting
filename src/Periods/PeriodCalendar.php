<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;

/**
 * Maps accounting dates to periods. Implementations must be pure and
 * consistent: bounds(key(d)) contains d for every date d, and periods tile
 * time with no gap or overlap.
 */
interface PeriodCalendar
{
    /** The key of the period containing $date, e.g. "2026-12". */
    public function key(CarbonImmutable $date): string;

    /**
     * Inclusive start and exclusive end of the period, as calendar dates.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function bounds(string $key): array;

    /** The fiscal year the period belongs to, e.g. "2026". */
    public function fiscalYear(string $key): string;

    /**
     * Inclusive start and exclusive end of a fiscal year.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function fiscalYearBounds(string $fiscalYear): array;
}
