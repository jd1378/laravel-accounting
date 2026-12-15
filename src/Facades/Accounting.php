<?php

namespace Jd1378\Accounting\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Jd1378\Accounting\Models\Currency defineCurrency(string $code, int $decimals, ?string $name = null)
 * @method static \Jd1378\Accounting\Models\Ledger createLedger(string $name, string $baseCurrency, \DateTimeInterface|string $startsOn, string $timezone, ?\Illuminate\Database\Eloquent\Model $owner = null, ?string $calendar = null, ?int $fiscalYearStartMonth = null, ?string $exchangeAccount = null)
 * @method static void seedChart(\Jd1378\Accounting\Models\Ledger $ledger, array $chart)
 * @method static \Jd1378\Accounting\Models\Entry post(\Jd1378\Accounting\Models\Ledger $ledger, \Jd1378\Accounting\Posting\EntryDraft $draft)
 * @method static \Jd1378\Accounting\Posting\EntryPreview preview(\Jd1378\Accounting\Models\Ledger $ledger, \Jd1378\Accounting\Posting\EntryDraft $draft)
 * @method static \Jd1378\Accounting\Models\Entry reverse(\Jd1378\Accounting\Models\Ledger $ledger, \Jd1378\Accounting\Models\Entry $entry, string $reason, ?\Illuminate\Database\Eloquent\Model $actor = null, \DateTimeInterface|string|null $date = null)
 * @method static \Jd1378\Accounting\Holds holds(\Jd1378\Accounting\Models\Ledger $ledger)
 * @method static int nextNumber(\Jd1378\Accounting\Models\Ledger $ledger, string $series, string $scope)
 * @method static void preparePeriods(\Jd1378\Accounting\Models\Ledger $ledger, \DateTimeInterface|string $from, \DateTimeInterface|string $to)
 * @method static \Jd1378\Accounting\Models\Period softClosePeriod(\Jd1378\Accounting\Models\Ledger $ledger, string $key, ?\Illuminate\Database\Eloquent\Model $actor = null)
 * @method static \Jd1378\Accounting\Models\Period reopenPeriod(\Jd1378\Accounting\Models\Ledger $ledger, string $key, ?\Illuminate\Database\Eloquent\Model $actor = null)
 * @method static \Jd1378\Accounting\Models\Period hardClosePeriod(\Jd1378\Accounting\Models\Ledger $ledger, string $key, ?\Illuminate\Database\Eloquent\Model $actor = null)
 * @method static \Jd1378\Accounting\Models\Entry|null revalue(\Jd1378\Accounting\Models\Ledger $ledger, \DateTimeInterface|string $date, callable $toBaseAmount, ?\Illuminate\Database\Eloquent\Model $actor = null)
 * @method static \Jd1378\Accounting\Models\Entry|null postYearEndClose(\Jd1378\Accounting\Models\Ledger $ledger, string $fiscalYear, string $retainedEarnings, ?\Illuminate\Database\Eloquent\Model $actor = null)
 * @method static string periodKey(\Jd1378\Accounting\Models\Ledger $ledger, \DateTimeInterface|string $date)
 * @method static \Jd1378\Accounting\Reports\Balance balance(\Jd1378\Accounting\Models\Account $account, \DateTimeInterface|string|null $asOf = null, ?\Illuminate\Database\Eloquent\Model $party = null, ?string $currency = null)
 * @method static list<\Jd1378\Accounting\Reports\Balance> balances(\Jd1378\Accounting\Models\Account $account, \DateTimeInterface|string|null $asOf = null, ?\Illuminate\Database\Eloquent\Model $party = null)
 * @method static int baseBalance(\Jd1378\Accounting\Models\Account $account, \DateTimeInterface|string|null $asOf = null, ?\Illuminate\Database\Eloquent\Model $party = null)
 * @method static \Jd1378\Accounting\Reports\TrialBalance trialBalance(\Jd1378\Accounting\Models\Ledger $ledger, \DateTimeInterface|string|null $asOf = null)
 * @method static \Jd1378\Accounting\Reports\IncomeStatement incomeStatement(\Jd1378\Accounting\Models\Ledger $ledger, \DateTimeInterface|string $from, \DateTimeInterface|string $to)
 * @method static \Illuminate\Support\LazyCollection statement(\Jd1378\Accounting\Models\Account $account, \DateTimeInterface|string $from, \DateTimeInterface|string $to, ?\Illuminate\Database\Eloquent\Model $party = null, ?string $currency = null, bool $detailed = false)
 * @method static \Jd1378\Accounting\Invariants\InvariantReport verify(?iterable $ledgers = null)
 * @method static void purgeLedger(\Jd1378\Accounting\Models\Ledger $ledger)
 *
 * @see \Jd1378\Accounting\Accounting
 */
class Accounting extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Jd1378\Accounting\Accounting::class;
    }
}
