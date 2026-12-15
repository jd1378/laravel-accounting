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
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Invariants\InvariantChecker;
use Jd1378\Accounting\Invariants\InvariantReport;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\EntryPreview;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balance;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Reports\IncomeStatement;
use Jd1378\Accounting\Reports\StatementLine;
use Jd1378\Accounting\Reports\TrialBalance;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Dates;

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

    // ---- Setup -----------------------------------------------------------

    /**
     * Declare a currency and the decimals of its minor unit, the unit amounts
     * are stored in (USD 2, IRR 0, USDT 6; at most 8). Idempotent; decimals
     * never change. The ledger never converts: decimals are for display.
     */
    public function defineCurrency(string $code, int $decimals, ?string $name = null): Currency
    {
        return $this->currencies->define($code, $decimals, $name);
    }

    /**
     * @param  string  $baseCurrency  the currency the books balance and report in
     *                                (IAS 21 "functional currency"); define it first
     */
    public function createLedger(
        string $name,
        string $baseCurrency,
        string $timezone = 'UTC',
        ?Model $owner = null,
        DateTimeInterface|string|null $startsOn = null,
    ): Ledger {
        $this->currencies->decimals($baseCurrency);
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException("Unknown timezone {$timezone}.");
        }
        if ($owner !== null && ! $owner->exists) {
            throw new InvalidArgumentException('A ledger owner must be a saved model.');
        }
        self::fits($name, 255, 'A ledger name');
        if ($owner !== null) {
            self::fits($owner->getMorphClass(), 100, "A ledger owner's morph type");
            self::fits((string) $owner->getKey(), 64, "A ledger owner's key");
        }

        return Ledger::query()->create([
            'name' => $name,
            'base_currency' => $baseCurrency,
            'timezone' => $timezone,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner === null ? null : (string) $owner->getKey(),
            'starts_on' => $startsOn === null ? null : Dates::ymd($startsOn),
        ]);
    }

    /**
     * Create the accounts of a chart that do not exist yet (idempotent: safe
     * to run on every deploy). Existing accounts are left untouched. Parents
     * must come before their children.
     *
     * @param  list<array{
     *     code: string, name: string, type: AccountType|string,
     *     parent?: string|null,                         // a group account of the same type
     *     postable?: bool,                              // false = group account (default true)
     *     parties?: PartyRule|'none'|'optional'|'required',   // default 'none'
     *     fixed_currency?: string|null,                 // only this currency
     *     revaluable?: bool,                            // re-measured by revalue()
     *     never_negative?: bool,                        // ordinary postings may not take it below 0
     *     contra?: bool,                                // e.g. accumulated depreciation
     * }>  $chart
     */
    public function seedChart(Ledger $ledger, array $chart): void
    {
        $codes = array_map(fn (array $row) => (string) $row['code'], $chart);
        if (count($codes) !== count(array_unique($codes))) {
            $dupes = array_keys(array_filter(array_count_values($codes), fn (int $n) => $n > 1));
            throw new InvalidArgumentException('A chart lists account code '.implode(', ', $dupes).' more than once.');
        }
        // firstOrCreate() inserts under a savepoint and re-reads on a unique
        // violation, so two deploys seeding at once both succeed.
        AccountingDb::connection()->transaction(function () use ($ledger, $chart) {
            foreach ($chart as $row) {
                self::fits((string) $row['code'], 32, 'An account code');
                self::fits((string) $row['name'], 255, 'An account name');
                $type = $row['type'] instanceof AccountType ? $row['type']
                    : (AccountType::tryFrom($row['type']) ?? throw new InvalidArgumentException("Unknown account type {$row['type']}."));
                $parties = $row['parties'] ?? PartyRule::None;
                $parties = $parties instanceof PartyRule ? $parties
                    : (PartyRule::tryFrom($parties) ?? throw new InvalidArgumentException("Unknown parties rule {$parties}."));
                $parentId = isset($row['parent']) ? $ledger->account($row['parent'])->getKey() : null;
                if (isset($row['fixed_currency'])) {
                    $this->currencies->decimals((string) $row['fixed_currency']); // an unknown one is InvalidEntry, not a foreign-key error
                }

                Account::query()->firstOrCreate(
                    ['ledger_id' => $ledger->getKey(), 'code' => $row['code']],
                    [
                        'name' => $row['name'],
                        'type' => $type,
                        'parent_id' => $parentId,
                        'is_postable' => $row['postable'] ?? true,
                        'parties' => $parties,
                        'fixed_currency' => $row['fixed_currency'] ?? null,
                        'revaluable' => $row['revaluable'] ?? false,
                        'never_negative' => $row['never_negative'] ?? false,
                        'contra' => $row['contra'] ?? false,
                    ],
                );
            }
        });
    }

    // ---- Writing ---------------------------------------------------------

    /**
     * Post an entry; when it belongs to a source document, inside the
     * transaction that saves that document. $entry->wasRecentlyCreated is true when it was just written; a replay
     * with the same lines returns the existing entry with false.
     */
    public function post(Ledger $ledger, EntryDraft $draft): Entry
    {
        return $this->poster->post($ledger, $draft);
    }

    /**
     * What post() would store (sides decided, exchange rows, transfers),
     * without writing. Checks the draft and its accounts, not the period,
     * never_negative balances or an entry already posted under the key.
     */
    public function preview(Ledger $ledger, EntryDraft $draft): EntryPreview
    {
        return $this->poster->preview($ledger, $draft);
    }

    /** Post the exact mirror of an entry (at most once). See Poster::reverse(). */
    public function reverse(Entry $entry, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        return $this->poster->reverse($entry, $reason, $actor, $date);
    }

    /** Withdrawal-style holds: place, then settle or release. */
    public function holds(Ledger $ledger): Holds
    {
        return new Holds($this->poster, $this->balances, $ledger);
    }

    /**
     * A gapless number for your own documents. Call it inside the transaction
     * that saves the document. The entry-number series (numbering.series, and
     * any series the ledger's entries were numbered in) is the ledger's own and
     * refused here, and a series has no '-', so SequenceAllocator::format()
     * never gives two counters the same text.
     */
    public function nextNumber(Ledger $ledger, string $series, string $scope): int
    {
        SequenceAllocator::assertSeries($series);
        // Entries are numbered per fiscal year, from 1: a series that numbered
        // entries has a first number in one of the ledger's fiscal years.
        $firsts = $ledger->periods()->distinct()->pluck('fiscal_year')
            ->map(fn ($year) => SequenceAllocator::format($series, (string) $year, 1));
        if ($series === (string) config('accounting.numbering.series', 'JE')
            || $ledger->entries()->whereIn('number', $firsts->all())->exists()) {
            throw new InvalidArgumentException("Series {$series} numbers journal entries; use another series for your documents.");
        }
        self::fits($series, 32, 'A series');
        self::fits($scope, 32, 'A scope');

        return $this->sequences->next($ledger, $series, $scope);
    }

    // ---- Periods ---------------------------------------------------------

    /**
     * Create period rows ahead of time, from a scheduled job (avoids lock
     * contention). Skips periods before the books start or behind a close.
     */
    public function preparePeriods(Ledger $ledger, DateTimeInterface $from, DateTimeInterface $to): void
    {
        $this->periods->ensureRange(
            $ledger,
            CarbonImmutable::parse($from->format('Y-m-d'), 'UTC'),
            CarbonImmutable::parse($to->format('Y-m-d'), 'UTC'),
        );
    }

    /** Soft close: only adjusting entries post; reversible with reopenPeriod(). */
    public function softClosePeriod(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        return $this->periods->softClose($ledger, $key, $actor);
    }

    /** Undo a soft close (never a hard one), and every later one. Records the actor, when given. */
    public function reopenPeriod(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        return $this->periods->reopen($ledger, $key, $actor);
    }

    /** Hard close: final and irreversible; certifies what the period holds. */
    public function hardClosePeriod(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        return $this->periods->hardClose($ledger, $key, $actor);
    }

    /**
     * Re-measure revaluable accounts on $date, today or earlier. $toBaseAmount
     * says what an amount in another currency is worth in the base currency:
     * fn (Account $account, string $currency, int $amount): int
     * $amount is signed debit-positive (negative for a liability) and the
     * result keeps that sign; another sign, or a value for no units, is refused.
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $toBaseAmount, ?Model $actor = null): ?Entry
    {
        return $this->periodEnd->revalue($ledger, $date, $toBaseAmount, $actor);
    }

    /**
     * Post the closing entry of a fiscal year: revenue and expenses into the
     * retained earnings account. It closes no period (see hardClosePeriod).
     */
    public function postYearEndClose(Ledger $ledger, string $fiscalYear, string $retainedEarnings, ?Model $actor = null): ?Entry
    {
        return $this->periodEnd->postYearEndClose($ledger, $fiscalYear, $retainedEarnings, $actor);
    }

    public function periodKey(DateTimeInterface $date): string
    {
        return $this->periods->calendar()->key(CarbonImmutable::parse($date->format('Y-m-d'), 'UTC'));
    }

    // ---- Reading ---------------------------------------------------------

    /**
     * An account's balance in one currency (default: its fixed currency, else
     * the base currency): how much it holds, and those rows' value in the
     * base currency. Natural sign.
     */
    public function balance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null, ?string $currency = null): Balance
    {
        if ($currency !== null) {
            $this->currencies->decimals($currency); // a typo is refused, not read as an empty balance
        }

        return $this->balances->of($account, $asOf, $party, $currency);
    }

    /** An account's value in the base currency, across every currency it holds. Natural sign. */
    public function baseBalance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int
    {
        return $this->balances->base($account, $asOf, $party);
    }

    public function trialBalance(Ledger $ledger, DateTimeInterface|string|null $asOf = null): TrialBalance
    {
        return $this->balances->trialBalance($ledger, $asOf);
    }

    /** Revenue and expenses over a date range, without year-end closing entries. */
    public function incomeStatement(Ledger $ledger, DateTimeInterface|string $from, DateTimeInterface|string $to): IncomeStatement
    {
        return $this->balances->incomeStatement($ledger, $from, $to);
    }

    /**
     * An account's movements with a running balance: one line per entry
     * (with the accounts on the other side), or every row when $detailed.
     *
     * @param  string|null  $currency  null = base amounts; a code = amounts in that currency
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(Account $account, DateTimeInterface|string $from, DateTimeInterface|string $to, ?Model $party = null, ?string $currency = null, bool $detailed = false): LazyCollection
    {
        if ($currency !== null) {
            $this->currencies->decimals($currency); // a typo is refused, not read as an empty statement
        }
        return $this->balances->statement($account, $from, $to, $party, $currency, $detailed);
    }

    /** @param  iterable<Ledger>|null  $ledgers */
    public function verify(?iterable $ledgers = null): InvariantReport
    {
        return $this->invariants->run($ledgers);
    }

    /**
     * Erase a ledger and everything in it. Check your legal retention duty
     * first: books must usually be kept for years, and erasure normally means
     * anonymizing parties, not deleting the ledger. The package keeps no
     * trace of a purge: log who ran it, and why, in your application.
     * It waits for postings in flight (and new ones wait for it), and a
     * ledger that no longer exists is refused.
     */
    public function purgeLedger(Ledger $ledger): void
    {
        if (! $ledger->exists) {
            throw new InvalidArgumentException('Purge a saved ledger.');
        }
        $db = AccountingDb::connection();
        $db->transaction(function () use ($db, $ledger) {
            $id = $ledger->getKey();
            // The posting/close lock, exclusively: postings share it.
            if ($db->table('accounting_ledgers')->where('id', $id)->lockForUpdate()->first(['id']) === null) {
                throw new InvalidArgumentException("Ledger {$id} does not exist; it may have been purged already.");
            }
            if ($db->getDriverName() === 'pgsql') {
                $db->select("select set_config('accounting.purge_ledger', ?, true)", [$id]);
            }
            $periodIds = $db->table('accounting_periods')->where('ledger_id', $id)->pluck('id');
            $accountIds = $db->table('accounting_accounts')->where('ledger_id', $id)->pluck('id');

            $db->table('accounting_transfers')->where('ledger_id', $id)->delete();
            $db->table('accounting_period_balances')->whereIn('period_id', $periodIds)->delete();
            $db->table('accounting_balance_locks')->whereIn('account_id', $accountIds)->delete();
            // Reversals first: they reference their originals.
            $db->table('accounting_entries')->where('ledger_id', $id)->whereNotNull('reverses_entry_id')->delete();
            $db->table('accounting_entries')->where('ledger_id', $id)->delete();
            $db->table('accounting_periods')->where('ledger_id', $id)->delete();
            $db->table('accounting_sequences')->where('ledger_id', $id)->delete();
            $db->table('accounting_accounts')->where('ledger_id', $id)->update(['parent_id' => null]);
            $db->table('accounting_accounts')->where('ledger_id', $id)->delete();
            $db->table('accounting_ledgers')->where('id', $id)->delete();
        });
        $ledger->exists = false;
    }

    /** Refused here, not as a database error (or silently kept whole on SQLite). */
    private static function fits(string $value, int $max, string $what): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException("{$what} is not valid UTF-8.");
        }
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} has at most {$max} characters.");
        }
    }
}
