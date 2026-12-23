<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * A ledger's calendar, with its bounds checked against its own key() once per
 * key. An end that is the last day instead of the day after would make a
 * close loop forever on the same period, or a year-end close leave out its
 * last day, and nothing else would notice.
 *
 * @internal
 */
final class CheckedCalendar implements PeriodCalendar
{
    /** @var array<string, array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private array $bounds = [];

    /** @var array<string, array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private array $yearBounds = [];

    public function __construct(private readonly PeriodCalendar $calendar)
    {
    }

    public function key(CarbonImmutable $date): string
    {
        return $this->calendar->key($date);
    }

    public function bounds(string $key): array
    {
        return $this->bounds[$key] ??= $this->checked("bounds('{$key}')", $this->calendar->bounds($key), $key, $this->key(...));
    }

    public function fiscalYear(string $key): string
    {
        return $this->calendar->fiscalYear($key);
    }

    public function fiscalYearBounds(string $fiscalYear): array
    {
        return $this->yearBounds[$fiscalYear] ??= $this->checked("fiscalYearBounds('{$fiscalYear}')", $this->calendar->fiscalYearBounds($fiscalYear), $fiscalYear,
            fn (CarbonImmutable $day) => $this->calendar->fiscalYear($this->key($day)));
    }

    /**
     * $bounds hold $name from its first day up to, not including, its end:
     * the day before each bound is outside it on one side and inside on the
     * other. Bounds whose own days the calendar cannot name (a fiscal year
     * ending in the year 10000) are left unchecked: they are past its range,
     * which assertStorableYear() names.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $bounds
     * @param  callable(CarbonImmutable): string  $nameOf
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function checked(string $call, array $bounds, string $name, callable $nameOf): array
    {
        [$start, $end] = $bounds;
        $named = static function (CarbonImmutable $day) use ($nameOf): ?string {
            try {
                return $nameOf($day);
            } catch (InvalidArgumentException) {
                return null;
            }
        };
        if ($start < $end) {
            [$first, $last] = [$named($start), $named($end->subDay())];
            if ($first === null || $last === null) {
                return $bounds;
            }
            if ($first === $name && $last === $name && $named($start->subDay()) !== $name && $named($end) !== $name) {
                return $bounds;
            }
        }
        throw new LogicException(sprintf(
            '%s::%s returned %s to %s, which key() disagrees with: a calendar returns the first day and the day after the last.',
            $this->calendar::class, $call, $start->toDateString(), $end->toDateString(),
        ));
    }
}
