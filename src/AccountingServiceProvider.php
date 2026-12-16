<?php

namespace Jd1378\Accounting;

use Illuminate\Support\ServiceProvider;
use Jd1378\Accounting\Closing\PeriodEnd;
use Jd1378\Accounting\Console\VerifyCommand;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Sequences\SequenceAllocator;

class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/accounting.php', 'accounting');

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

        // Not publishesMigrations(): it renames them to today's date, so
        // publishing again after an upgrade would copy the old ones once more.
        $this->publishes([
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
