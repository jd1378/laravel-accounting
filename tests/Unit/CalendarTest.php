<?php

namespace Jd1378\Accounting\Tests\Unit;

use Carbon\CarbonImmutable;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Periods\JalaliMonthlyCalendar;
use Jd1378\Accounting\Periods\MonthlyCalendar;
use Jd1378\Accounting\Periods\PeriodCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalendarTest extends TestCase
{
    public function test_monthly_keys_and_bounds(): void
    {
        $cal = new MonthlyCalendar();
        [$start, $end] = $cal->bounds('2026-12');

        $this->assertSame('2026-02', $cal->key(CarbonImmutable::parse('2026-02-28')));
        $this->assertSame(['2026-12-01', '2027-01-01'], [$start->toDateString(), $end->toDateString()]);
        $this->assertSame('2026', $cal->fiscalYear('2026-12'));
    }

    public function test_fiscal_year_starting_in_july(): void
    {
        $cal = new MonthlyCalendar(7);

        $this->assertSame('2025', $cal->fiscalYear('2026-06'));
        $this->assertSame('2026', $cal->fiscalYear('2026-07'));
    }

    public function test_jalali_new_year(): void
    {
        $cal = $this->jalali();

        $this->assertSame('1404-12', $cal->key(CarbonImmutable::parse('2026-03-20')));
        $this->assertSame('1405-01', $cal->key(CarbonImmutable::parse('2026-03-21')));
        [$start, $end] = $cal->bounds('1405-01');
        $this->assertSame(['2026-03-21', '2026-04-21'], [$start->toDateString(), $end->toDateString()]);
        $this->assertSame('1405', $cal->fiscalYear('1405-01'));
    }

    /**
     * ICU's Persian calendar against Borkowski's algorithm (the one jalaali-js
     * uses, matching the official astronomical calendar): every Nowruz and
     * month start from 1300 to 1500. Fails on an ICU build with bad data.
     */
    public function test_jalali_matches_the_reference_calendar(): void
    {
        $cal = $this->jalali();
        for ($jy = 1300; $jy <= 1500; $jy++) {
            $day = self::nowruz($jy);
            $this->assertSame([$day->toDateString(), self::nowruz($jy + 1)->toDateString()],
                array_map(fn ($d) => $d->toDateString(), $cal->fiscalYearBounds((string) $jy)), "year {$jy}");
            for ($m = 1; $m <= 12; $m++) {
                $key = sprintf('%04d-%02d', $jy, $m);
                $this->assertSame($day->toDateString(), $cal->bounds($key)[0]->toDateString(), $key);
                $this->assertSame($key, $cal->key($day), $day->toDateString());
                $day = $day->addDays($m <= 6 ? 31 : 30);
            }
        }
    }

    /** 1 Farvardin of $jy in the Gregorian calendar, by Borkowski's breaks table (valid -61..3177). */
    private static function nowruz(int $jy): CarbonImmutable
    {
        $breaks = [-61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178];
        $gy = $jy + 621;
        $leapJ = -14;
        $jp = $breaks[0];
        $jump = 0;
        for ($i = 1; $i < count($breaks); $i++) {
            $jm = $breaks[$i];
            $jump = $jm - $jp;
            if ($jy < $jm) {
                break;
            }
            $leapJ += intdiv($jump, 33) * 8 + intdiv($jump % 33, 4);
            $jp = $jm;
        }
        $n = $jy - $jp;
        $leapJ += intdiv($n, 33) * 8 + intdiv($n % 33 + 3, 4);
        if ($jump % 33 === 4 && $jump - $n === 4) {
            $leapJ++;
        }
        $leapG = intdiv($gy, 4) - intdiv((intdiv($gy, 100) + 1) * 3, 4) - 150;

        return CarbonImmutable::create($gy, 3, 20 + $leapJ - $leapG, 0, 0, 0, 'UTC');
    }

    public function test_jalali_fiscal_year_starting_in_mehr(): void
    {
        if (! class_exists(\IntlCalendar::class)) {
            $this->markTestSkipped('ext-intl not installed');
        }
        $cal = new JalaliMonthlyCalendar(7);

        $this->assertSame('1404', $cal->fiscalYear('1405-06'));
        $this->assertSame('1405', $cal->fiscalYear('1405-07'));
        $this->assertSame(['2026-09-23', '2027-09-23'], array_map(fn ($d) => $d->toDateString(), $cal->fiscalYearBounds('1405')));
    }

    public function test_account_type_directions(): void
    {
        $this->assertTrue(AccountType::Asset->isDebitNormal());
        $this->assertFalse(AccountType::Revenue->isDebitNormal());
        $this->assertSame(100, AccountType::Revenue->naturalBalance(-100));
        // A contra revenue account (sales returns) normally holds a debit.
        $this->assertSame(-100, AccountType::Revenue->naturalBalance(-100, contra: true));
        $this->assertSame(100, AccountType::Revenue->naturalBalance(100, contra: true));
        $this->assertFalse(AccountType::Expense->isPermanent());
    }

    /** Every day falls inside the bounds of its own period, and periods tile. */
    #[DataProvider('calendars')]
    public function test_periods_tile_time(string $which): void
    {
        $cal = $which === 'jalali' ? $this->jalali() : new MonthlyCalendar(4);
        $day = CarbonImmutable::parse('2024-01-01', 'UTC');
        $prevEnd = null;
        $prevKey = null;

        for ($i = 0; $i < 1200; $i++, $day = $day->addDay()) {
            $key = $cal->key($day);
            [$start, $end] = $cal->bounds($key);
            $d = $day->toDateString();
            $this->assertTrue($start->toDateString() <= $d && $d < $end->toDateString(), "{$d} outside {$key}");
            if ($key !== $prevKey) {
                if ($prevEnd !== null) {
                    $this->assertSame($prevEnd, $start->toDateString(), "gap before {$key}");
                }
                $prevKey = $key;
                $prevEnd = $end->toDateString();
            }
        }
    }

    public static function calendars(): array
    {
        return [['monthly'], ['jalali']];
    }

    private function jalali(): PeriodCalendar
    {
        if (! class_exists(\IntlCalendar::class)) {
            $this->markTestSkipped('ext-intl not installed');
        }

        return new JalaliMonthlyCalendar();
    }

    public function test_fiscal_year_bounds_contain_their_periods(): void
    {
        foreach ([new MonthlyCalendar(1), new MonthlyCalendar(7), new JalaliMonthlyCalendar(), new JalaliMonthlyCalendar(7), new JalaliMonthlyCalendar(12)] as $cal) {
            $day = CarbonImmutable::parse('2026-01-01', 'UTC');
            for ($i = 0; $i < 1200; $i += 9) {
                $d = $day->addDays($i);
                $key = $cal->key($d);
                [$start, $end] = $cal->fiscalYearBounds($cal->fiscalYear($key));
                $this->assertTrue($start->lte($d) && $d->lt($end), get_class($cal)." {$d->toDateString()}");
            }
        }
        $this->assertSame(['2026-07-01', '2027-07-01'], array_map(fn ($d) => $d->toDateString(), (new MonthlyCalendar(7))->fiscalYearBounds('2026')));
        $this->assertSame(['2026-03-21', '2027-03-21'], array_map(fn ($d) => $d->toDateString(), (new JalaliMonthlyCalendar())->fiscalYearBounds('1405')));
    }

    public function test_a_fiscal_year_name_round_trips_below_year_1000(): void
    {
        $cal = new MonthlyCalendar();

        $this->assertSame('0999', $cal->fiscalYear('0999-03'));
        $this->assertSame('0999-01-01', $cal->fiscalYearBounds('0999')[0]->toDateString());
    }

    public function test_malformed_keys_and_years_are_refused(): void
    {
        foreach ([fn () => (new MonthlyCalendar())->bounds('2026-13'), fn () => (new MonthlyCalendar())->fiscalYearBounds('26'),
            fn () => new MonthlyCalendar(13), fn () => new JalaliMonthlyCalendar(0), fn () => new JalaliMonthlyCalendar(13),
            // A trailing newline would make a second idempotency key for one year-end close.
            fn () => (new MonthlyCalendar())->fiscalYearBounds("2026\n"), fn () => (new MonthlyCalendar())->bounds("2026-07\n"),
            fn () => (new JalaliMonthlyCalendar())->fiscalYearBounds("1405\n"), fn () => (new JalaliMonthlyCalendar())->bounds("1405-07\n")] as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
