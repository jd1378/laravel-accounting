<?php

namespace Jd1378\Accounting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Jd1378\Accounting\Closing\PeriodEnd;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Invariants\InvariantChecker;
use Jd1378\Accounting\Invariants\InvariantReport;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Reports\StatementLine;
use Jd1378\Accounting\Reports\TrialBalance;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;

/** The package's public API. Also available as the Accounting facade. */
final class Accounting
{
    public function __construct(
        private readonly Poster $poster,
        private readonly PeriodManager $periods,
        private readonly Balances $balances,
        private readonly SequenceAllocator $sequences,
        private readonly InvariantChecker $invariants,
        private readonly CurrencyBook $currencies,
        private readonly PeriodEnd $periodEnd,
    ) {
    }

    /**
     * Declare a currency and how many decimals its booked smallest unit has
     * (USD 2, IRR 0, USDT 6; at most 8). Idempotent; the scale never changes.
     * The ledger never converts: scale is for display and exports.
     */
    public function defineCurrency(string $code, int $scale, ?string $name = null): Currency
    {
        return $this->currencies->define($code, $scale, $name);
    }

    /** @param  string  $currency  the functional currency (define it first) */
    public function createLedger(
        string $name,
        string $currency,
        string $timezone = 'UTC',
        ?Model $owner = null,
        DateTimeInterface|string|null $startsOn = null,
    ): Ledger {
        $this->currencies->scale($currency);
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException("Unknown timezone {$timezone}.");
        }

        return Ledger::query()->create([
            'name' => $name,
            'currency' => $currency,
            'timezone' => $timezone,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner === null ? null : (string) $owner->getKey(),
            'starts_on' => $startsOn instanceof DateTimeInterface ? $startsOn->format('Y-m-d') : $startsOn,
        ]);
    }

    /**
     * Create the accounts of a chart that do not exist yet (idempotent: safe
     * to run on every deploy). Existing accounts are left untouched.
     *
     * Parents must come before their children.
     *
     * @param  list<array{code: string, name: string, type: AccountType|string, parent?: string|null, postable?: bool, requires_party?: bool, currency?: string|null, revalue?: bool}>  $chart
     */
    public function seedChart(Ledger $ledger, array $chart): void
    {
        AccountingDb::connection()->transaction(function () use ($ledger, $chart) {
            foreach ($chart as $row) {
                $type = $row['type'] instanceof AccountType ? $row['type'] : AccountType::from($row['type']);
                $parentId = isset($row['parent']) ? $ledger->account($row['parent'])->getKey() : null;

                Account::query()->firstOrCreate(
                    ['ledger_id' => $ledger->getKey(), 'code' => $row['code']],
                    [
                        'name' => $row['name'],
                        'type' => $type,
                        'parent_id' => $parentId,
                        'is_postable' => $row['postable'] ?? true,
                        'requires_party' => $row['requires_party'] ?? false,
                        'currency' => $row['currency'] ?? null,
                        'revalue' => $row['revalue'] ?? false,
                    ],
                );
            }
        });
    }

    public function post(Ledger $ledger, EntryDraft $draft): Entry
    {
        return $this->poster->post($ledger, $draft);
    }

    public function reverse(Entry $entry, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        return $this->poster->reverse($entry, $reason, $actor, $date);
    }

    /** Hard close: final; certifies the period. */
    public function closePeriod(Ledger $ledger, string $key, ?Model $closedBy = null): Period
    {
        return $this->periods->close($ledger, $key, $closedBy);
    }

    /** Soft close: only adjustments post; reversible with reopenPeriod(). */
    public function softClosePeriod(Ledger $ledger, string $key): Period
    {
        return $this->periods->softClose($ledger, $key);
    }

    public function reopenPeriod(Ledger $ledger, string $key): Period
    {
        return $this->periods->reopen($ledger, $key);
    }

    /**
     * Revalue foreign-currency monetary accounts on $date. $valueOf gives the
     * functional value of a foreign balance: fn (Account, string $currency, int $units): int
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $valueOf, ?Model $actor = null): ?Entry
    {
        return $this->periodEnd->revalue($ledger, $date, $valueOf, $actor);
    }

    /** Close revenue and expenses of a fiscal year into retained earnings. */
    public function closeYear(Ledger $ledger, string $fiscalYear, string $retainedEarningsCode, ?Model $actor = null): ?Entry
    {
        return $this->periodEnd->closeYear($ledger, $fiscalYear, $retainedEarningsCode, $actor);
    }

    /**
     * Create the period rows for [$from, $to] ahead of time (outside posting
     * transactions, e.g. from a monthly scheduled job). Recommended when one
     * transaction may post into several periods: see PeriodManager::ensureRange.
     */
    public function openPeriods(Ledger $ledger, DateTimeInterface $from, DateTimeInterface $to): void
    {
        $this->periods->ensureRange(
            $ledger,
            CarbonImmutable::parse($from->format('Y-m-d'), 'UTC'),
            CarbonImmutable::parse($to->format('Y-m-d'), 'UTC'),
        );
    }

    public function periodKey(DateTimeInterface $date): string
    {
        return $this->periods->calendar()->key(CarbonImmutable::parse($date->format('Y-m-d'), 'UTC'));
    }

    public function balance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int
    {
        return $this->balances->of($account, $asOf, $party);
    }

    /** Balance in a currency's own units (e.g. USDT held), natural sign. */
    public function balanceIn(Account $account, string $currency, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int
    {
        return $this->balances->inCurrency($account, $currency, $asOf, $party);
    }

    public function trialBalance(Ledger $ledger, DateTimeInterface|string|null $asOf = null): TrialBalance
    {
        return $this->balances->trialBalance($ledger, $asOf);
    }

    /** Revenue and expenses over a date range, without year-end closing entries. */
    public function incomeStatement(Ledger $ledger, DateTimeInterface|string $from, DateTimeInterface|string $to): TrialBalance
    {
        return $this->balances->incomeStatement($ledger, $from, $to);
    }

    /**
     * @param  string|null  $currency  null = functional value; a code = that currency's units
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(Account $account, DateTimeInterface|string $from, DateTimeInterface|string $to, ?Model $party = null, ?string $currency = null): LazyCollection
    {
        return $this->balances->statement($account, $from, $to, $party, $currency);
    }

    /**
     * A gapless number for your own documents (invoices, receipts...). Call it
     * inside the transaction that saves the document.
     */
    public function nextNumber(Ledger $ledger, string $series, string $scope): int
    {
        return $this->sequences->next($ledger, $series, $scope);
    }

    /** @param  iterable<Ledger>|null  $ledgers */
    public function verify(?iterable $ledgers = null): InvariantReport
    {
        return $this->invariants->run($ledgers);
    }

    /**
     * Erase a ledger and everything in it, e.g. for a tenant's right to
     * erasure. Check your legal retention duty first: in most jurisdictions
     * books must be kept for years, and erasure means anonymizing the parties,
     * not deleting the ledger.
     */
    public function purgeLedger(Ledger $ledger): void
    {
        $db = AccountingDb::connection();
        $db->transaction(function () use ($db, $ledger) {
            if ($db->getDriverName() === 'pgsql') {
                $db->select("select set_config('accounting.purge_ledger', ?, true)", [$ledger->getKey()]);
            }
            $id = $ledger->getKey();
            $periodIds = $db->table('accounting_periods')->where('ledger_id', $id)->pluck('id');

            $db->table('accounting_lines')->where('ledger_id', $id)->delete();
            $db->table('accounting_period_balances')->whereIn('period_id', $periodIds)->delete();
            // Reversals first: they reference their originals.
            $db->table('accounting_entries')->where('ledger_id', $id)->whereNotNull('reverses_entry_id')->delete();
            $db->table('accounting_entries')->where('ledger_id', $id)->delete();
            $db->table('accounting_periods')->where('ledger_id', $id)->delete();
            $db->table('accounting_sequences')->where('ledger_id', $id)->delete();
            $db->table('accounting_accounts')->where('ledger_id', $id)->update(['parent_id' => null]);
            $db->table('accounting_accounts')->where('ledger_id', $id)->delete();
            $db->table('accounting_ledgers')->where('id', $id)->delete();
        });
    }
}
