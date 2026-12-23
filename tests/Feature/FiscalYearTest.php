<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Tests\Fixtures\LastDayCalendar;
use Jd1378\Accounting\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** A fiscal year from July to June: year-end close and hard close across a mid-calendar boundary. */
class FiscalYearTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('accounting.fiscal_year_start_month', 7);
    }

    /** @param  bool  $yearsOnly  whether only fiscalYearBounds() returns the last day */
    #[DataProvider('lastDayMistakes')]
    public function test_a_calendar_whose_ends_are_the_last_day_is_refused(bool $yearsOnly): void
    {
        LastDayCalendar::$yearsOnly = $yearsOnly;
        $ledger = $this->accounting->createLedger('Own calendar', 'USD', '2026-01-01', 'UTC', calendar: LastDayCalendar::class);
        $this->accounting->seedChart($ledger, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);

        // Before: a close that never ended, or a year-end close without its last day.
        foreach ([
            fn () => $this->accounting->post($ledger, $this->sale('S1', 100, '2026-01-31')),
            fn () => $this->accounting->softClosePeriod($ledger, '2026-01'),
            fn () => $this->accounting->preparePeriods($ledger, '2026-01-01', '2026-03-31'),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("call {$i} accepted the calendar");
            } catch (LogicException $e) {
                $this->assertStringContainsString(LastDayCalendar::class, $e->getMessage());
                $this->assertStringContainsString('the day after the last', $e->getMessage());
            }
        }
        $this->assertSame(0, $ledger->entries()->count());
    }

    public function test_a_fiscal_year_ending_past_9999_is_refused_for_its_range_not_the_calendar(): void
    {
        // A July year 9999 ends in 10000, a year the calendar cannot name.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Fiscal year 9999 is not within the years 0001 to 9999.');
        $this->accounting->postYearEndClose($this->ledger, '9999', '3900');
    }

    public static function lastDayMistakes(): array
    {
        return ['periods' => [false], 'fiscal years only' => [true]];
    }

    public function test_a_july_year_closes_on_june_30_and_its_last_period_after_that(): void
    {
        $this->startBooksOn('2026-10-01');
        $this->freezeAt('2027-07-20 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-10-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 500, '2027-03-10'));
        $this->accounting->post($this->ledger, $this->sale('S3', 70, '2027-07-05'));      // fiscal year 2027

        foreach (['2026-10', '2026-11', '2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'] as $month) {
            $this->accounting->hardClosePeriod($this->ledger, $month);
        }
        try {
            $this->accounting->hardClosePeriod($this->ledger, '2027-06');
            $this->fail('closed the last period of fiscal year 2026 before its year-end close');
        } catch (PeriodNotClosable $e) {
            $this->assertStringContainsString('year-end close of fiscal year 2026', $e->getMessage());
        }

        $close = $this->accounting->postYearEndClose($this->ledger, '2026', '3900');

        $this->assertSame('2027-06-30', $close->entry_date->toDateString());
        $this->assertSame('2027-06', $close->period->key);
        $this->assertSame(1_500, $this->bal('3900'));
        $this->assertSame(70, $this->bal('4000'));                       // fiscal year 2027 stays open
        $this->assertSame(1_500, $this->accounting->incomeStatement($this->ledger, '2026-07-01', '2027-06-30')->netIncome());
        $this->assertSame(1_570, $this->accounting->incomeStatement($this->ledger, '2026-07-01', '2027-07-31')->netIncome());

        $this->assertSame('closed', $this->accounting->hardClosePeriod($this->ledger, '2027-06')->status->value);
        $this->assertSame('2027', app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2027-07')->fiscal_year);
        $this->assertSame(1_570, $this->bal('1100'));
        $this->assertTrue($this->accounting->verify()->ok());
    }
}
