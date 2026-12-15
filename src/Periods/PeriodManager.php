<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Models\PeriodBalance;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Actor;
use Jd1378\Accounting\Support\Ints;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * Locking protocol: every posting holds the ledger row FOR SHARE until it
 * commits; closing a period takes it FOR UPDATE. So a close waits for
 * in-flight postings and a posting waits for an in-flight close, and the
 * "is this period open?" read can never be stale at commit time.
 */
final class PeriodManager
{
    public function __construct(private readonly PeriodCalendar $calendar)
    {
    }

    public function calendar(): PeriodCalendar
    {
        return $this->calendar;
    }

    /**
     * Inside the caller's transaction, first thing: share-lock the ledger and
     * return its current row. Lock order everywhere is ledger, then counter,
     * then period, so concurrent postings cannot deadlock on each other.
     */
    public function lockForPosting(Ledger $ledger): Ledger
    {
        return Ledger::query()->whereKey($ledger->getKey())->sharedLock()->firstOrFail();
    }

    /**
     * The period of $date for a ledger already locked by lockForPosting().
     * Refuses a date before the books start or behind a hard close; behind a
     * soft close, only an adjustment passes.
     */
    public function periodForPosting(Ledger $locked, CarbonImmutable $date, bool $adjustment = false): Period
    {
        $day = $date->toDateString();
        // Accounting dates are calendar dates: compare Y-m-d strings, never
        // instants (the ledger, app and UTC timezones may all differ).
        if ($locked->starts_on !== null && $day < $locked->starts_on->toDateString()) {
            throw new PeriodClosed("{$day} is before the books start ({$locked->starts_on->toDateString()}).");
        }
        if ($this->closedThrough($locked) > $day) {
            throw new PeriodClosed("{$day} is inside a closed period; post the correction in an open period.");
        }
        $behindSoftClose = $this->lockedThrough($locked) > $day;
        if (! $adjustment && $behindSoftClose) {
            throw new PeriodClosed("{$day} is inside a soft-closed period; only adjustments may post there.");
        }

        $key = $this->calendar->key($date);
        // A period created behind a soft close would be open there: it would
        // take no ordinary posting and, with sequential closing, block every
        // later close until closed. Without it, a fixed-date adjustment (the
        // year-end close, a revaluation) may need that row.
        if ($behindSoftClose && config('accounting.periods.sequential_close', true) && ! Period::query()->where('ledger_id', $locked->getKey())->where('key', $key)->exists()) {
            throw new PeriodClosed("{$day} is behind a soft close, in a period ({$key}) the books never had; date the adjustment in an existing period.");
        }
        $period = $this->ensure($locked, $key);
        if ($period->isClosed() || ($period->isSoftClosed() && ! $adjustment)) {
            throw new PeriodClosed("{$day} is inside a closed period; post the correction in an open period.");
        }

        return $period;
    }

    /** Whether an ordinary (non-adjustment) entry may be dated $day. */
    public function isOpenOn(Ledger $ledger, string $day): bool
    {
        return $this->accepts($ledger, $day, false);
    }

    /** Whether an entry (an adjustment when $adjustment) may be dated $day. */
    public function accepts(Ledger $ledger, string $day, bool $adjustment): bool
    {
        return ($ledger->starts_on === null || $ledger->starts_on->toDateString() <= $day)
            && ($adjustment ? $this->closedThrough($ledger) : $this->lockedThrough($ledger)) <= $day;
    }

    /**
     * Create the period rows covering [$from, $to] ahead of time. Run it
     * outside posting transactions (e.g. a monthly job): postings then only
     * read period rows, and two transactions that each post into several
     * new periods cannot deadlock on each other's uncommitted period rows.
     * Periods before the books start or behind a close are skipped: nothing
     * can post there, and an open row there would block later closes.
     */
    public function ensureRange(Ledger $ledger, CarbonImmutable $from, CarbonImmutable $to): void
    {
        if ($from->toDateString() > $to->toDateString()) {
            throw new InvalidArgumentException("Period range starts after it ends ({$from->toDateString()} > {$to->toDateString()}).");
        }
        $first = max($from->toDateString(), $ledger->starts_on?->toDateString() ?? '', $this->lockedThrough($ledger));
        if ($first > $to->toDateString()) {
            return;
        }
        $key = $this->calendar->key(CarbonImmutable::parse($first, 'UTC'));
        $last = $this->calendar->key($to);
        while (true) {
            $this->ensure($ledger, $key);
            if ($key === $last) {
                return;
            }
            $key = $this->calendar->key($this->calendar->bounds($key)[1]);
        }
    }

    /** Find or create the period row for $key (race-safe). */
    public function ensure(Ledger $ledger, string $key): Period
    {
        $existing = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('key', $key)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        // The overlap guard reads the periods other writers committed; a
        // REPEATABLE READ snapshot could miss one (and a racing insert's row).
        AccountingDb::assertReadCommitted('Creating a period');
        [$start, $end] = $this->calendar->bounds($key);
        Period::query()->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'ledger_id' => $ledger->getKey(),
            'key' => $key,
            'fiscal_year' => $this->calendar->fiscalYear($key),
            'starts_on' => $start->toDateString(),
            'ends_before' => $end->toDateString(),
            'status' => PeriodStatus::Open->value,
            'created_at' => UtcDateTime::now(),
        ]);

        return Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('key', $key)
            ->firstOrFail();
    }

    /** The exclusive end date of the latest hard-closed period, or '' if none. */
    public function closedThrough(Ledger $ledger): string
    {
        return $this->endOfLatest($ledger, [PeriodStatus::Closed]);
    }

    /** The exclusive end date of the latest soft- or hard-closed period, or ''. */
    public function lockedThrough(Ledger $ledger): string
    {
        return $this->endOfLatest($ledger, [PeriodStatus::SoftClosed, PeriodStatus::Closed]);
    }

    /** @param  list<PeriodStatus>  $statuses */
    private function endOfLatest(Ledger $ledger, array $statuses): string
    {
        $end = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('status', array_map(fn (PeriodStatus $s) => $s->value, $statuses))
            ->max('ends_before');

        return $end === null ? '' : substr((string) $end, 0, 10);
    }

    /**
     * Soft close: ordinary postings are refused, adjustments (accruals,
     * revaluation, audit adjustments, the year-end close) still post.
     * Reversible with reopen(). Idempotent on a soft-closed period; a
     * hard-closed one is refused.
     */
    public function softClose(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        Actor::assertStorable($actor);

        return AccountingDb::connection()->transaction(function () use ($ledger, $key, $actor) {
            $ledger = Ledger::query()->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();
            AccountingDb::assertReadCommitted('A soft close');
            $this->assertAfterStart($ledger, $key);
            $period = $this->ensure($ledger, $key);
            if ($period->isClosed()) {
                throw new PeriodNotClosable("Period {$key} is hard-closed; it cannot be soft-closed.");
            }
            if ($period->status !== PeriodStatus::Open) {
                return $period;
            }
            $this->assertEnded($ledger, $period);
            $this->assertNoEarlier($ledger, $period, [PeriodStatus::Open], 'Soft-close');

            $period->forceFill([
                'status' => PeriodStatus::SoftClosed,
                'soft_closed_at' => CarbonImmutable::now(),
                'soft_closed_by_type' => $actor?->getMorphClass(),
                'soft_closed_by_id' => $actor === null ? null : (string) $actor->getKey(),
            ])->save();

            // On PostgreSQL the trigger stamps the time: return what is stored.
            return $period->refresh();
        });
    }

    /**
     * Reopen a soft-closed period and every later soft-closed one, so a soft
     * close never sits after an open period (refused once it, or a later
     * one, is hard-closed). On an open or missing period it reopens the
     * later soft closes.
     */
    public function reopen(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        Actor::assertStorable($actor);

        return AccountingDb::connection()->transaction(function () use ($ledger, $key, $actor) {
            $ledger = Ledger::query()->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();
            AccountingDb::assertReadCommitted('A reopen');
            $this->assertAfterStart($ledger, $key);
            $existing = Period::query()->where('ledger_id', $ledger->getKey())->where('key', $key)->first();
            $softClosed = Period::query()
                ->where('ledger_id', $ledger->getKey())
                ->where('status', PeriodStatus::SoftClosed->value)
                ->where('starts_on', '>=', $this->calendar->bounds($key)[0]->toDateString())
                ->get();
            if ($existing?->status === PeriodStatus::Open && $softClosed->isEmpty()) {
                return $existing;
            }
            // Checked before a row is created: an open row behind a hard close
            // would block every later close.
            if ($existing?->isClosed() || $this->closedThrough($ledger) > $this->calendar->bounds($key)[0]->toDateString()) {
                throw new PeriodNotClosable("Period {$key} is behind a hard close and cannot reopen.");
            }
            $period = $existing ?? $this->ensure($ledger, $key);
            // The soft close stays on record next to the reopen.
            $softClosed->each(fn (Period $p) => $p->forceFill([
                'status' => PeriodStatus::Open,
                'reopened_at' => CarbonImmutable::now(),
                'reopened_by_type' => $actor?->getMorphClass(),
                'reopened_by_id' => $actor === null ? null : (string) $actor->getKey(),
            ])->save());

            return $period->refresh();
        });
    }

    /**
     * The year-end close is dated on the year's last day: once a hard close
     * covers that day it could never post, and every later year would be
     * refused. So no period that ends on or after a fiscal year's end closes
     * before that year's revenue and expenses are swept (a year with nothing
     * to sweep needs no close), whatever order periods close in.
     */
    private function assertYearClosed(Ledger $ledger, Period $period): void
    {
        // The latest year end on or before the period's end: its own year's,
        // or else the end of the year before it.
        [$yearStart, $yearEnd] = $this->calendar->fiscalYearBounds($this->calendar->fiscalYear($period->key));
        $latest = $period->ends_before->toDateString() === $yearEnd->toDateString() ? $yearEnd->toDateString() : $yearStart->toDateString();
        // Every year end this close would newly cover is checked, not only the
        // latest: a running total that is zero at one year end (a reversal in
        // the next year) says nothing about the year end before it. Year ends
        // already behind a hard close were checked by that close, and nothing
        // posts behind it since. A year without period rows holds no entries,
        // so its end has the same totals as the end before it.
        $closedThrough = $this->closedThrough($ledger);
        $yearEnds = [$latest];
        $years = AccountingDb::connection()->table('accounting_periods')
            ->where('ledger_id', $ledger->getKey())
            ->where('starts_on', '<', $latest)
            ->distinct()
            ->pluck('fiscal_year');
        foreach ($years as $year) {
            $yearEnds[] = $this->calendar->fiscalYearBounds((string) $year)[1]->toDateString();
        }
        $yearEnds = array_unique(array_filter($yearEnds, fn (string $end) => $end > $closedThrough && $end <= $latest));
        sort($yearEnds);

        foreach ($yearEnds as $end) {
            $unclosed = AccountingDb::connection()->table('accounting_transfer_sides as s')
                ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
                ->where('s.ledger_id', $ledger->getKey())
                ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
                ->where('s.entry_date', '<', $end)
                ->groupBy('s.account_id', 's.currency', 's.party_type', 's.party_id')
                ->havingRaw('sum(s.base_amount) <> 0')
                ->selectRaw('1')
                ->exists();
            if ($unclosed) {
                $year = $this->calendar->fiscalYear($this->calendar->key(CarbonImmutable::parse($end, 'UTC')->subDay()));
                throw new PeriodNotClosable("Post the year-end close of fiscal year {$year} before hard-closing {$period->key}.");
            }
        }
    }

    /** A period wholly before the books start holds nothing to close, and its row would block later closes. */
    private function assertAfterStart(Ledger $ledger, string $key): void
    {
        if ($ledger->starts_on !== null && $this->calendar->bounds($key)[1]->toDateString() <= $ledger->starts_on->toDateString()) {
            throw new PeriodNotClosable("Period {$key} is before the books start ({$ledger->starts_on->toDateString()}).");
        }
    }

    private function assertEnded(Ledger $ledger, Period $period): void
    {
        if (! config('accounting.periods.allow_early_close', false)
            && $ledger->today()->toDateString() < $period->ends_before->toDateString()) {
            throw new PeriodNotClosable("Period {$period->key} has not ended yet.");
        }
    }

    /** @param  list<PeriodStatus>  $blocking */
    private function assertNoEarlier(Ledger $ledger, Period $period, array $blocking, string $verb): void
    {
        if (! config('accounting.periods.sequential_close', true)) {
            return;
        }
        // An earlier row that blocks is refused before any gap gets a row: a
        // stray entry dated far back (no books start) would otherwise make
        // every close create a row per month since then under the ledger lock.
        $this->refuseEarlier($ledger, $period, $blocking, $verb);
        // A month nobody posted in has no row yet; give every period between
        // the books' start (or first period) and this one a row, so an
        // earlier open month cannot be skipped by its absence.
        $first = substr((string) Period::query()->where('ledger_id', $ledger->getKey())->min('starts_on'), 0, 10);
        if ($ledger->starts_on !== null && $ledger->starts_on->toDateString() < $first) {
            $first = $ledger->starts_on->toDateString();
        }
        if ($first < $period->starts_on->toDateString()) {
            $this->ensureRange($ledger, CarbonImmutable::parse($first, 'UTC'), $period->starts_on->subDay());
        }
        $this->refuseEarlier($ledger, $period, $blocking, $verb);
    }

    /** @param  list<PeriodStatus>  $blocking */
    private function refuseEarlier(Ledger $ledger, Period $period, array $blocking, string $verb): void
    {
        // A row wholly before the books start holds nothing and can never
        // close (rows made before the start was set or moved later): skip it.
        $earlier = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('status', array_map(fn (PeriodStatus $s) => $s->value, $blocking))
            ->where('starts_on', '<', $period->starts_on->toDateString())
            ->when($ledger->starts_on !== null, fn ($q) => $q->where('ends_before', '>', $ledger->starts_on->toDateString()))
            ->orderBy('starts_on')
            ->value('key');
        if ($earlier !== null) {
            throw new PeriodNotClosable("{$verb} {$earlier} before {$period->key}.");
        }
    }

    /**
     * Close a period for good: certify what it holds (per-account totals,
     * entry count, checksum) and refuse every later write dated inside it.
     * Idempotent: closing a closed period returns it unchanged.
     */
    public function hardClose(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        Actor::assertStorable($actor);

        return AccountingDb::connection()->transaction(function () use ($ledger, $key, $actor) {
            $ledger = Ledger::query()->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();

            $this->assertAfterStart($ledger, $key);
            $period = $this->ensure($ledger, $key);
            if ($period->isClosed()) {
                return $period;
            }

            $this->assertEnded($ledger, $period);
            $this->assertNoEarlier($ledger, $period, [PeriodStatus::Open, PeriodStatus::SoftClosed], 'Close');
            AccountingDb::assertReadCommitted('A hard close');
            $this->assertYearClosed($ledger, $period);

            // Rows a raw writer left in a period that is not closed yet are
            // no certificate: replace them with the real one.
            AccountingDb::connection()->table('accounting_period_balances')->where('period_id', $period->getKey())->delete();
            $certificate = $this->certify($period);

            $rows = [];
            foreach ($certificate->totals as $key2 => [$net, $baseDebit, $baseCredit]) {
                [$accountId, $currency, $partyKey] = explode('|', $key2, 3);
                $rows[] = [
                    'period_id' => $period->getKey(),
                    'account_id' => $accountId,
                    'currency' => $currency,
                    'party_key' => $partyKey,
                    'net_amount' => $net,
                    'base_debit' => $baseDebit,
                    'base_credit' => $baseCredit,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                PeriodBalance::query()->insert($chunk);
            }

            $period->forceFill([
                'status' => PeriodStatus::Closed,
                'closed_at' => CarbonImmutable::now(),
                'closed_by_type' => $actor?->getMorphClass(),
                'closed_by_id' => $actor === null ? null : (string) $actor->getKey(),
                'entry_count' => $certificate->entryCount,
                'checksum' => $certificate->checksum,
            ])->save();

            return $period->refresh();
        });
    }

    /**
     * The ONE computation of a period's certificate: hardClose() writes it and the
     * ClosedPeriodsUnchanged invariant recomputes it, so the two cannot drift.
     */
    public function certify(Period $period): PeriodCertificate
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_entries as e', 'e.id', '=', 's.entry_id')
            ->where('e.period_id', $period->getKey())
            ->groupBy('s.account_id', 's.currency', 's.party_type', 's.party_id')
            ->selectRaw('s.account_id as account_id, s.currency as currency, s.party_type as party_type, s.party_id as party_id')
            ->selectRaw('coalesce(sum(s.amount), 0) as net_amount')
            ->selectRaw('coalesce(sum(case when s.base_amount > 0 then s.base_amount else 0 end), 0) as base_debit')
            ->selectRaw('coalesce(sum(case when s.base_amount < 0 then -s.base_amount else 0 end), 0) as base_credit')
            ->get();

        $totals = [];
        foreach ($rows as $r) {
            $party = $r->party_id === null ? '' : "{$r->party_type}:{$r->party_id}";
            $totals["{$r->account_id}|{$r->currency}|{$party}"] = [Ints::fromDb($r->net_amount), Ints::fromDb($r->base_debit), Ints::fromDb($r->base_credit)];
        }

        $entryCount = AccountingDb::connection()->table('accounting_entries')
            ->where('period_id', $period->getKey())
            ->count();

        return PeriodCertificate::of($totals, $entryCount);
    }
}
