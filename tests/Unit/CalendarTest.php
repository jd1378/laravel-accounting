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
}
