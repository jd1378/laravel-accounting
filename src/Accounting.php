<?php

namespace Jd1378\Accounting;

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
use Jd1378\Accounting\Periods\MonthlyCalendar;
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
use Jd1378\Accounting\Support\ModelKey;
use Jd1378\Accounting\Support\Text;

/** The package's public API. Also available as the Accounting facade. */
class Accounting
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
     *
     * @param  int  $decimals
     */
    public function defineCurrency(string $code, mixed $decimals, ?string $name = null): Currency
    {
        return $this->currencies->define($code, $decimals, $name);
    }

    /**
     * Base currency and timezone are fixed once the ledger has an entry,
     * calendar and fiscal year start once it has a period, the exchange
     * account once it holds a transfer. The books start can move while no
     * period is hard-closed, never past an entry; a start years too early
     * means closing every empty month in between first.
     *
     * @param  string  $baseCurrency  the currency the books balance and report in
     *                                (IAS 21 "functional currency"); define it first
     * @param  DateTimeInterface|string  $startsOn  the books start (Y-m-d): no entry is dated
     *                                              before it, and closes never reach behind it
     * @param  string  $timezone  the ledger's business day: what today() is, the
     *                            future-date cap, close gates and revaluation dates
     * @param  class-string<\Jd1378\Accounting\Periods\PeriodCalendar>|null  $calendar  null = accounting.calendar
     * @param  int|null  $fiscalYearStartMonth  null = accounting.fiscal_year_start_month
     * @param  string|null  $exchangeAccount  code; null = accounting.exchange.account
     */
    public function createLedger(
        string $name,
        string $baseCurrency,
        DateTimeInterface|string $startsOn,
        string $timezone,
        ?Model $owner = null,
        ?string $calendar = null,
        ?int $fiscalYearStartMonth = null,
        ?string $exchangeAccount = null,
    ): Ledger {
        $this->currencies->decimals($baseCurrency);
        if ($owner !== null && ! $owner->exists) {
            throw new InvalidArgumentException('A ledger owner must be a saved model.');
        }
        Text::assertStorable($name, 'A ledger name', 255);
        $exchangeAccount ??= config('accounting.exchange.account');
        if ($exchangeAccount !== null) {
            Text::assertStorable((string) $exchangeAccount, 'An exchange account code', 32);
        }
        if ($owner !== null) {
            ModelKey::of($owner, 'A ledger owner');
        }

        return Ledger::query()->create([
            'name' => $name,
            'base_currency' => $baseCurrency,
            'timezone' => $timezone,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner === null ? null : (string) $owner->getKey(),
            'starts_on' => Dates::ymd($startsOn),
            'calendar' => $calendar ?? config('accounting.calendar', MonthlyCalendar::class),
            'fiscal_year_start_month' => $fiscalYearStartMonth ?? (int) config('accounting.fiscal_year_start_month', 1),
            'exchange_account' => $exchangeAccount === null ? null : (string) $exchangeAccount,
        ]);
    }

    /**
     * Create the accounts of a chart that do not exist yet (idempotent: safe
     * to run on every deploy). Parents must come before their children. An
     * unknown key, or a flag that is not a bool, is refused (a typo must not
     * create a wallet without its rule). An existing account keeps its name,
     * parent and revaluable flag, but one whose type or posting rules differ
     * from its row is refused: change those on the model, which knows when
     * they are frozen.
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
        $keys = ['code', 'name', 'type', 'parent', 'postable', 'parties', 'fixed_currency', 'revaluable', 'never_negative', 'contra'];
        foreach ($chart as $i => $row) {
            if (! is_array($row) || ! isset($row['code'], $row['name'], $row['type'])) {
                throw new InvalidArgumentException("Chart row {$i} needs a code, a name and a type.");
            }
            if (($unknown = array_diff(array_keys($row), $keys)) !== []) {
                throw new InvalidArgumentException('A chart row has unknown key(s) '.implode(', ', $unknown).'; known: '.implode(', ', $keys).'.');
            }
            foreach (['postable', 'revaluable', 'never_negative', 'contra'] as $flag) {
                if (array_key_exists($flag, $row) && ! is_bool($row[$flag])) {
                    throw new InvalidArgumentException("Chart row {$row['code']}: {$flag} must be true or false.");
                }
            }
        }
        $codes = array_map(fn (array $row) => (string) $row['code'], $chart);
        if (count($codes) !== count(array_unique($codes))) {
            $dupes = array_keys(array_filter(array_count_values($codes), fn (int $n) => $n > 1));
            throw new InvalidArgumentException('A chart lists account code '.implode(', ', $dupes).' more than once.');
        }
        // firstOrCreate() inserts under a savepoint and re-reads on a unique
        // violation, so two deploys seeding at once both succeed.
        AccountingDb::connection()->transaction(function () use ($ledger, $chart) {
            // First in the lock order, and a purge is waited for, then named.
            $ledger = $ledger->lockedRow();
            foreach ($chart as $row) {
                Text::assertStorable((string) $row['code'], 'An account code', 32);
                Text::assertStorable((string) $row['name'], 'An account name', 255);
                $type = $row['type'] instanceof AccountType ? $row['type']
                    : (AccountType::tryFrom($row['type']) ?? throw new InvalidArgumentException("Unknown account type {$row['type']}."));
                $parties = $row['parties'] ?? PartyRule::None;
                $parties = $parties instanceof PartyRule ? $parties
                    : (PartyRule::tryFrom($parties) ?? throw new InvalidArgumentException("Unknown parties rule {$parties}."));
                $parentId = isset($row['parent']) ? $ledger->account($row['parent'])->getKey() : null;
                if (isset($row['fixed_currency'])) {
                    $this->currencies->decimals((string) $row['fixed_currency']); // an unknown one is InvalidEntry, not a foreign-key error
                }

                $rules = [
                    'type' => $type,
                    'is_postable' => $row['postable'] ?? true,
                    'parties' => $parties,
                    'fixed_currency' => $row['fixed_currency'] ?? null,
                    'never_negative' => $row['never_negative'] ?? false,
                    'contra' => $row['contra'] ?? false,
                ];
                $account = Account::query()->firstOrCreate(
                    ['ledger_id' => $ledger->getKey(), 'code' => $row['code']],
                    $rules + ['name' => $row['name'], 'parent_id' => $parentId, 'revaluable' => $row['revaluable'] ?? false],
                );
                $differ = array_keys(array_filter($rules, fn ($value, string $key) => $account->{$key} !== $value, ARRAY_FILTER_USE_BOTH));
                if ($differ !== []) {
                    throw new InvalidArgumentException("Account {$row['code']} exists with other ".implode(', ', $differ).' than its chart row; change it on the Account model.');
                }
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

    /** Post the exact mirror of an entry of $ledger (at most once). See Poster::reverse(). */
    public function reverse(Ledger $ledger, Entry $entry, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        return $this->poster->reverse($ledger, $entry, $reason, $actor, $date);
    }

    /** Withdrawal-style holds: place, then settle or release. */
    public function holds(Ledger $ledger): Holds
    {
        return new Holds($this->poster, $ledger);
    }

    /**
     * A gapless number for your own documents. Call it inside the transaction
     * that saves the document. The entry-number series (numbering.series, and
     * any series the ledger's entries were numbered in) is the ledger's own and
     * refused here, and a series has no '-', so SequenceAllocator::format()
     * ("INV-2026-000042") never gives two counters the same text.
     */
    public function nextNumber(Ledger $ledger, string $series, string $scope): int
    {
        return $this->sequences->next($ledger, $series, $scope);
    }

    // ---- Periods ---------------------------------------------------------

    /**
     * Create period rows ahead of time, from a scheduled job (avoids lock
     * contention). Skips periods before the books start or behind a close.
     */
    public function preparePeriods(Ledger $ledger, DateTimeInterface|string $from, DateTimeInterface|string $to): void
    {
        $this->periods->ensureRange($ledger, Dates::day($from), Dates::day($to));
    }

    /** Soft close: only adjusting entries post; reversible with reopenPeriod(). */
    public function softClosePeriod(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        return $this->periods->softClose($ledger, $key, $actor);
    }

    /**
     * Undo a soft close (never a hard one), and every later one. Records the
     * actor, when given; record the reason, and the periods it reopened, in
     * your application.
     */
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

    /** The key of the ledger's period that contains $date, e.g. "2026-11". */
    public function periodKey(Ledger $ledger, DateTimeInterface|string $date): string
    {
        return $ledger->calendar()->key(Dates::day($date));
    }

    // ---- Reading ---------------------------------------------------------

    /**
     * An account's balance in one currency (default: its fixed currency, else
     * the base currency): how much it holds, and those rows' value in the
     * base currency. Natural sign. Without $asOf, future-dated entries count
     * too: pass $ledger->today() for what is there today. Without $party, all
     * parties and the rows without one count together.
     */
    public function balance(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null, ?string $currency = null): Balance
    {
        if ($currency !== null) {
            $this->currencies->decimals($currency); // a typo is refused, not read as an empty balance
        }

        return $this->balances->of($account, $asOf, $party, $currency);
    }

    /**
     * Every currency an account holds a balance in (units or value), one
     * Balance each, by currency code. Same $asOf and $party as balance().
     *
     * @return list<Balance>
     */
    public function balances(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): array
    {
        return $this->balances->all($account, $asOf, $party);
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
     * (with the accounts on the other side), or one per line as written when
     * $detailed.
     *
     * @param  string|null  $currency  null = the account's fixed currency's amounts when it has one,
     *                                 else base amounts across currencies; a code = amounts in that currency
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(Account $account, DateTimeInterface|string $from, DateTimeInterface|string $to, ?Model $party = null, ?string $currency = null, bool $detailed = false): LazyCollection
    {
        if ($currency !== null) {
            $this->currencies->decimals($currency); // a typo is refused, not read as an empty statement
        }
        return $this->balances->statement($account, $from, $to, $party, $currency, $detailed);
    }

    /**
     * Check the invariants. A report that checked no ledger, or was given one
     * that no longer exists, is not ok() (severity unchecked).
     *
     * @param  iterable<Ledger>|null  $ledgers  null = every ledger
     */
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
     * ledger that no longer exists is refused. One transaction, sized by the
     * ledger's rows. Rows of yours that reference the ledger's rows (foreign
     * keys to entries) must go first: delete them and call this inside one
     * outer transaction, since a partial purge is refused at commit.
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
            $ledger->lockedRow(exclusive: true);
            // A posting that committed during that wait must be erased too.
            AccountingDb::assertReadCommitted('A purge');
            if ($db->getDriverName() === 'pgsql') {
                $db->select("select set_config('accounting.purge_ledger', ?, true)", [$id]);
            }
            $idsIn = fn (string $table) => $db->table($table)->where('ledger_id', $id)->select('id');

            $db->table('accounting_transfers')->where('ledger_id', $id)->delete();
            $db->table('accounting_period_balances')->whereIn('period_id', $idsIn('accounting_periods'))->delete();
            $db->table('accounting_balance_locks')->whereIn('account_id', $idsIn('accounting_accounts'))->delete();
            // Reversals first: they reference their originals.
            $db->table('accounting_entries')->where('ledger_id', $id)->whereNotNull('reverses_entry_id')->delete();
            $db->table('accounting_entries')->where('ledger_id', $id)->delete();
            $db->table('accounting_periods')->where('ledger_id', $id)->delete();
            $db->table('accounting_sequences')->where('ledger_id', $id)->delete();
            $db->table('accounting_accounts')->where('ledger_id', $id)->update(['parent_id' => null]);
            $db->table('accounting_accounts')->where('ledger_id', $id)->delete();
            $db->table('accounting_ledgers')->where('id', $id)->delete();
        });
        // Once committed: an outer transaction that rolls back keeps the ledger.
        $db->afterCommit(function () use ($ledger) {
            $ledger->exists = false;
        });
    }
}
