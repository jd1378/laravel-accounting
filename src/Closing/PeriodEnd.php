<?php

namespace Jd1378\Accounting\Closing;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Posting\ResolvedLine;
use Jd1378\Accounting\Posting\SystemEntry;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Dates;
use Jd1378\Accounting\Support\Ints;
use OverflowException;

/**
 * Period-end adjustments built from balances: foreign-currency revaluation
 * and the fiscal year-end close. Both post as adjustments (so they reach a
 * soft-closed period) and both are re-runnable: a run posts only what is
 * still left to adjust, as a supplementary entry, and nothing when nothing
 * is left.
 */
final class PeriodEnd
{
    public function __construct(private readonly Poster $poster, private readonly PeriodManager $periods)
    {
    }

    /**
     * Bring every revaluable account's base amount, per currency and party,
     * to what $toBaseAmount says its balance in that currency is worth on
     * $date. The difference goes to the exchange account. The rate stays in
     * your code:
     *
     *   fn (Account $account, string $currency, int $amount): int
     *
     * $amount is the balance's units signed debit-positive (negative for a
     * liability), and the result carries the same sign: a magnitude would
     * rewrite a liability as an asset, so a result of the other sign, or a
     * value for no units, is refused. A balance with neither units nor base
     * value is skipped. A run dated after today is refused: the
     * closing rate of a later date is not known yet, and postings dated
     * before the run but written after it would leave its re-measurement
     * behind on units that are gone by its date.
     *
     * The callback runs under the ledger's exclusive lock, so postings to the
     * ledger wait for it: have the rates ready, do not fetch them in it.
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $toBaseAmount, ?Model $actor = null): ?Entry
    {
        $day = Dates::ymd($date);
        if ($day > $ledger->today()->toDateString()) {
            throw new InvalidEntry("A revaluation is dated on or before today, at a closing rate already known ({$day} is later).");
        }

        return $this->locked($ledger, fn (Ledger $locked) => $this->revalueLocked($locked, $day, $toBaseAmount, $actor));
    }

    private function revalueLocked(Ledger $ledger, string $day, callable $toBaseAmount, ?Model $actor): ?Entry
    {
        $later = Poster::revaluationStandingAfter($ledger->getKey(), $day, null, $day)?->entry_date;
        // The refusals name the first date that is not refused again, so
        // reversals are looked up as of the latest standing run, not of $day.
        $from = $later?->toDateString() ?? $day;
        // A later reversal of a revaluation dated on or before $from would undo
        // a difference a run on $from measures against, once more, on its own date.
        $laterReversal = Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('entry_date', '>', $from)
            ->whereHas('reverses', fn ($q) => $q->where('source_type', Poster::REVALUATION_SOURCE)->where('entry_date', '<=', $from))
            ->max('entry_date'); // the latest: any earlier date named would be refused again
        if ($laterReversal !== null) {
            $laterReversal = substr((string) $laterReversal, 0, 10);
            throw new InvalidEntry("A reversal of an earlier revaluation is dated {$laterReversal}; revalue on or after it.");
        }
        if ($later !== null) {
            // An earlier revaluation would shift the book values a later one
            // already brought to target, on every date it stands.
            throw new InvalidEntry("A revaluation dated {$from} exists; revalue on or after it.");
        }

        $exchange = (string) $ledger->exchange_account;
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->where('a.revaluable', true)
            ->where('a.code', '<>', $exchange)
            ->where('s.currency', '<>', $ledger->base_currency)
            ->where('s.entry_date', '<=', $day)
            ->groupBy('s.account_id', 'a.code', 's.currency', 's.party_type', 's.party_id')
            // An empty balance (an ended hold, a settled invoice) has nothing to re-measure.
            ->havingRaw('sum(s.amount) <> 0 or sum(s.base_amount) <> 0')
            ->selectRaw('s.account_id as account_id, a.code as code, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.amount) as amount, sum(s.base_amount) as base_amount')
            ->get();

        $accounts = Account::query()->where('ledger_id', $ledger->getKey())->where('revaluable', true)->get()->keyBy('id');
        $lines = [];
        $toExchange = [];
        $totals = [];
        foreach ($rows as $r) {
            $units = Ints::fromDb($r->amount);
            $target = $toBaseAmount($accounts[$r->account_id], (string) $r->currency, $units);
            if (! is_int($target)) {
                throw new InvalidEntry('The revaluation callback must return an integer base amount.');
            }
            if ($target >= 2 ** 62 || $target <= -(2 ** 62)) {
                // BalancesFit warns from 2^62 on: a run must not put a balance where verify reports it.
                throw new InvalidEntry("The revaluation callback returned {$target} for {$units} {$r->currency} on {$r->code}: a base value stays below 2^62 in size.");
            }
            if ($target !== 0 && ($units === 0 || ($target < 0) !== ($units < 0))) {
                throw new InvalidEntry("The revaluation callback returned {$target} for {$units} {$r->currency} on {$r->code}: it takes and returns a debit-positive signed amount, and 0 for no units.");
            }
            // BalancesFit adds up an account's parties; each can fit where their total does not.
            $totals[$r->account_id][$r->currency] = self::add($totals[$r->account_id][$r->currency] ?? 0, $target);
            $diff = $target - Ints::fromDb($r->base_amount);
            if (! is_int($diff)) {
                throw new InvalidEntry('Revaluation difference overflows a 64-bit integer.');
            }
            if ($diff !== 0) {
                $lines[] = new ResolvedLine($r->code, (string) $r->currency, 0, $diff, $r->party_type, $r->party_id, 'Revaluation', TransferKind::Revaluation);
                $toExchange[$r->currency] = self::add($toExchange[$r->currency] ?? 0, self::neg($diff));
            }
        }
        foreach ($totals as $accountId => $perCurrency) {
            foreach ($perCurrency as $currency => $total) {
                if ($total >= 2 ** 62 || $total <= -(2 ** 62)) {
                    throw new InvalidEntry("The revaluation would bring {$accounts[$accountId]->code} to {$total} in {$currency} over all its parties: an account's base value stays below 2^62 in size.");
                }
            }
        }
        if ($lines !== []) {
            // Only now: a ledger with nothing to revalue needs no exchange account.
            $this->poster->exchangeAccount($ledger);
        }
        // One exchange line per currency: the account never meets itself.
        foreach ($toExchange as $currency => $base) {
            if ($base !== 0) {
                $lines[] = new ResolvedLine($exchange, (string) $currency, 0, $base, null, null, 'Revaluation', TransferKind::Revaluation);
            }
        }

        return $this->post($ledger, Poster::REVALUATION_SOURCE, "{$ledger->getKey()}:{$day}", 'revaluation', $day, "Currency revaluation {$day}", $lines, $actor);
    }

    /**
     * Post the year-end close: move every revenue and expense base balance
     * (per currency and party) into the retained earnings account, dated on
     * the last day of the year. It locks no period; income statements leave
     * these entries out.
     * Years close in order: a year whose predecessor has unclosed revenue or
     * expenses is refused (closing it would sweep the earlier year too).
     */
    public function postYearEndClose(Ledger $ledger, string $fiscalYear, string $retainedEarnings, ?Model $actor = null): ?Entry
    {
        return $this->locked($ledger, fn (Ledger $locked) => $this->closeYearLocked($locked, $fiscalYear, $retainedEarnings, $actor));
    }

    private function closeYearLocked(Ledger $ledger, string $fiscalYear, string $retainedEarningsCode, ?Model $actor): ?Entry
    {
        $calendar = $ledger->calendar();
        PeriodManager::assertStorableYear($calendar, $fiscalYear);
        // Share-locked like a posting's accounts: a rule changed meanwhile is
        // waited for and seen here, or waits for this close.
        $retained = Account::query()->sharedLock()->findOrFail($ledger->account($retainedEarningsCode)->getKey());
        if ($retained->type !== AccountType::Equity || $retained->contra || $retained->fixed_currency !== null || $retained->parties === PartyRule::Required
            || ! $retained->is_postable || $retained->isArchived() || $retained->never_negative) {
            // never_negative: a loss may take it below zero, and verify would report that for good.
            throw new InvalidEntry('Retained earnings must be a postable, unarchived, non-contra equity account open to every currency, without a required party, that may go negative (a loss).');
        }
        // Every run of a year closes into one account: a supplement into
        // another would split the year's earnings without a word.
        // Read from the runs' own record: one whose revenue equals its
        // expenses has no row on the retained earnings account.
        $earlier = Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', Poster::FISCAL_YEAR_SOURCE)
            ->where('source_id', "{$ledger->getKey()}:{$fiscalYear}")
            ->first()?->meta['retained_earnings'] ?? null;
        if ($earlier !== null && $earlier !== $retained->code) {
            throw new InvalidEntry("Fiscal year {$fiscalYear} was closed into {$earlier}; close it into the same account again.");
        }

        [$start, $end] = $calendar->fiscalYearBounds($fiscalYear);
        $endDay = $end->toDateString();
        if (! config('accounting.periods.allow_early_close', false) && $ledger->today()->toDateString() < $endDay) {
            throw new InvalidEntry("Fiscal year {$fiscalYear} has not ended yet.");
        }

        // Years close in order: at the end of every earlier year, revenue and
        // expense accounts must be empty, or that year was not closed. (A year
        // with nothing to close, e.g. an idle one, needs no closing entry.)
        $earlierYears = AccountingDb::connection()->table('accounting_periods')
            ->where('ledger_id', $ledger->getKey())
            ->where('starts_on', '<', $start->toDateString())
            ->distinct()
            ->pluck('fiscal_year');
        $yearOf = [];
        foreach ($earlierYears as $year) {
            $yearOf[min($calendar->fiscalYearBounds((string) $year)[1]->toDateString(), $start->toDateString())] = (string) $year;
        }
        ksort($yearOf, SORT_STRING);
        $unclosed = $this->periods->firstUnclosedYearEnd($ledger, array_map('strval', array_keys($yearOf)));
        if ($unclosed !== null) {
            throw new InvalidEntry("Close fiscal year {$yearOf[$unclosed]} before {$fiscalYear}.");
        }
        $lastDay = $end->subDay()->toDateString();
        $this->poster->assertNotTooFarAhead($ledger, Dates::day($lastDay)); // reachable with allow_early_close

        // Every balance was zero at the year's start (checked above), so the
        // year's own rows are what is left to sweep.
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where('s.entry_date', '>=', $start->toDateString())
            ->where('s.entry_date', '<', $endDay)
            ->groupBy('a.code', 's.currency', 's.party_type', 's.party_id')
            ->havingRaw('sum(s.base_amount) <> 0')
            ->selectRaw('a.code as code, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.base_amount) as base_amount')
            ->get();

        $lines = [];
        $toRetained = [];
        foreach ($rows as $r) {
            $value = Ints::fromDb($r->base_amount);
            if ($value === 0) {
                continue;
            }
            $lines[] = $this->valueLine($ledger, $r->code, (string) $r->currency, self::neg($value), $r->party_type, $r->party_id);
            $toRetained[$r->currency] = self::add($toRetained[$r->currency] ?? 0, $value);
        }
        foreach ($toRetained as $currency => $value) {
            if ($value !== 0) {
                $lines[] = $this->valueLine($ledger, $retainedEarningsCode, (string) $currency, $value, null, null);
            }
        }

        return $this->post($ledger, Poster::FISCAL_YEAR_SOURCE, "{$ledger->getKey()}:{$fiscalYear}", Balances::YEAR_END_PURPOSE, $lastDay, "Close fiscal year {$fiscalYear}", $lines, $actor, ['retained_earnings' => $retained->code]);
    }

    /**
     * Read balances and post under the ledger's exclusive lock: no posting
     * can land between the computation and the entry built from it.
     *
     * @template T
     *
     * @param  callable(Ledger): T  $work  given the ledger as stored, locked
     * @return T
     */
    private function locked(Ledger $ledger, callable $work): mixed
    {
        return AccountingDb::connection()->transaction(function () use ($ledger, $work) {
            $ledger = $ledger->lockedRow(exclusive: true);
            AccountingDb::assertReadCommitted('Revaluation and the year-end close');
            // A new version of the ledger row, as a close writes: a REPEATABLE
            // READ posting whose snapshot predates this entry then fails to
            // serialize instead of missing it (entry ids are ordered against it).
            AccountingDb::connection()->table('accounting_ledgers')->where('id', $ledger->getKey())->update(['name' => AccountingDb::connection()->raw('name')]);

            return $work($ledger);
        });
    }

    /**
     * A closing line: moves base amount only; amounts in other currencies
     * stay where they are (a base-currency line moves both, as they are equal).
     */
    private function valueLine(Ledger $ledger, string $code, string $currency, int $value, ?string $partyType, ?string $partyId): ResolvedLine
    {
        return new ResolvedLine($code, $currency, $currency === $ledger->base_currency ? $value : 0, $value,
            $partyType, $partyId, null, TransferKind::Closing);
    }

    private static function add(int $a, int $b): int
    {
        try {
            return Ints::add($a, $b);
        } catch (OverflowException $e) {
            throw new InvalidEntry('Period-end totals overflow a 64-bit integer.', 0, $e);
        }
    }

    private static function neg(int $a): int
    {
        try {
            return Ints::neg($a);
        } catch (OverflowException $e) {
            throw new InvalidEntry('Period-end totals overflow a 64-bit integer.', 0, $e);
        }
    }

    /**
     * First run: purpose "$purpose". Later runs, when something is left:
     * "$purpose:2", "$purpose:3"... An unchanged re-run (or a retry) posts
     * nothing and returns the latest run that still stands (null if none).
     *
     * @param  list<ResolvedLine>  $lines
     * @param  array<string, mixed>|null  $meta
     */
    private function post(Ledger $ledger, string $sourceType, string $sourceId, string $purpose, string $day, string $description, array $lines, ?Model $actor, ?array $meta = null): ?Entry
    {
        // In run order, by the number in the purpose: created_at is the
        // writer's clock outside PostgreSQL, and two servers' clocks differ.
        $previous = Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->get()
            ->sortBy(fn (Entry $e) => (int) (explode(':', $e->purpose)[1] ?? 1));

        if ($lines === []) {
            return $previous->reverse()->first(fn (Entry $e) => ! $e->reversal()->exists());
        }

        $n = $previous->count();
        // Poster::postSystem() is private: no application code posts a system entry.
        $postSystem = \Closure::bind(fn (Ledger $l, SystemEntry $e) => $this->postSystem($l, $e), $this->poster, Poster::class);

        return $postSystem($ledger, new SystemEntry(
            $sourceType,
            $sourceId,
            $n === 0 ? $purpose : "{$purpose}:".($n + 1),
            Dates::day($day),
            $description,
            lines: $lines,
            adjusting: true,
            actor: $actor,
            meta: $meta,
        ));
    }
}
