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
        foreach ([new MonthlyCalendar(1), new MonthlyCalendar(7), new JalaliMonthlyCalendar()] as $cal) {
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
            fn () => new MonthlyCalendar(13),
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
