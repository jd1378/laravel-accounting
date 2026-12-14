<?php

namespace Jd1378\Accounting\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** @internal */
final class Dates
{
    /**
     * An accounting date: a calendar date, not an instant. A DateTimeInterface
     * gives its own wall date (convert it to the ledger's timezone first); a
     * string must be a real Y-m-d day (no rollover of 2026-02-30, no year 0).
     */
    public static function day(DateTimeInterface|string $date): CarbonImmutable
    {
        $ymd = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;
        $parsed = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $ymd) && ! str_starts_with($ymd, '0000')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC') : false;
        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $ymd) {
            throw new InvalidArgumentException("Expected a Y-m-d date (got {$ymd}).");
        }

        return $parsed;
    }

    public static function ymd(DateTimeInterface|string $date): string
    {
        return self::day($date)->toDateString();
    }
}
