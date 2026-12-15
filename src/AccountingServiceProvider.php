<?php

namespace Jd1378\Accounting;

use Illuminate\Support\ServiceProvider;
use Jd1378\Accounting\Closing\PeriodEnd;
use Jd1378\Accounting\Console\VerifyCommand;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Periods\JalaliMonthlyCalendar;
use Jd1378\Accounting\Periods\MonthlyCalendar;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Sequences\SequenceAllocator;

class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/accounting.php', 'accounting');

        $this->app->singleton(PeriodCalendar::class, function ($app) {
            $class = config('accounting.calendar', MonthlyCalendar::class);

            $startMonth = (int) config('accounting.fiscal_year_start_month', 1);

            return match ($class) {
                MonthlyCalendar::class => new MonthlyCalendar($startMonth),
                JalaliMonthlyCalendar::class => new JalaliMonthlyCalendar($startMonth),
                default => $app->make($class),
            };
        });
        $this->app->singleton(CurrencyBook::class);
        $this->app->singleton(PeriodEnd::class);
        $this->app->singleton(PeriodManager::class);
        $this->app->singleton(SequenceAllocator::class);
        $this->app->singleton(Poster::class);
        $this->app->singleton(Balances::class);
        $this->app->singleton(Accounting::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/accounting.php' => config_path('accounting.php'),
        ], 'accounting-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'accounting-migrations');

        if (config('accounting.run_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([VerifyCommand::class]);
        }
    }
}
