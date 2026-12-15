<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Periods\JalaliMonthlyCalendar;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Tests\TestCase;

/** A Persian fiscal year from 1 Mehr: the config start month reaches the Jalali calendar. */
class JalaliFiscalYearTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        if (! class_exists(\IntlCalendar::class)) {
            $this->markTestSkipped('ext-intl not installed');
        }
        parent::defineEnvironment($app);
        $app['config']->set('accounting.calendar', JalaliMonthlyCalendar::class);
        $app['config']->set('accounting.fiscal_year_start_month', 7);
    }

    public function test_a_mehr_year_closes_on_the_last_day_of_shahrivar(): void
    {
        $this->assertSame('1404', app(PeriodCalendar::class)->fiscalYear('1405-06'));

        $this->freezeAt('2026-10-10 10:00:00');
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-03-10'));   // 1404-12-19
        $this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-09-22'));     // 1405-06-31, still fiscal 1404
        $this->accounting->post($this->ledger, $this->sale('S3', 70, '2026-09-23'));      // 1405-07-01, fiscal 1405

        $close = $this->accounting->postYearEndClose($this->ledger, '1404', '3900');

        $this->assertSame('2026-09-22', $close->entry_date->toDateString());
        $this->assertSame('1405-06', $close->period->key);
        $this->assertSame(1_500, $this->bal('3900'));
        $this->assertSame(70, $this->bal('4000'));
    }
}
