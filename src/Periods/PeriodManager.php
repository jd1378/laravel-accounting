<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Actor;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * Locking protocol: every posting holds the ledger row FOR SHARE until it
 * commits; closing a period takes it FOR UPDATE. So a close waits for
 * in-flight postings and a posting waits for an in-flight close, and the
 * "is this period open?" read can never be stale at commit time. The full
 * lock order is in ARCHITECTURE.md ("Lock order").
 *
 * Period rows are written here only, through the query builder: the Period
 * model refuses Eloquent writes.
 */
final class PeriodManager
{
    /** How far ahead ensureRange() goes. */
    private const PREPARE_YEARS = 10;

    /** Inside the caller's transaction, first thing: share-lock the ledger and return its current row. */
    public function lockForPosting(Ledger $ledger): Ledger
    {
        return $ledger->lockedRow();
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
        if ($day < $locked->starts_on->toDateString()) {
            throw new PeriodClosed("{$day} is before the books start ({$locked->starts_on->toDateString()}).");
        }
        [$closedThrough, $lockedThrough] = $this->watermarks($locked);
        if ($closedThrough > $day) {
            throw new PeriodClosed("{$day} is inside a closed period; post the correction in an open period.");
        }
        if (! $adjustment && $lockedThrough > $day) {
            throw new PeriodClosed("{$day} is inside a soft-closed period; only adjustments may post there.");
        }

        return $this->ensure($locked, $locked->calendar()->key($date));
    }

    /** Whether an entry (an adjustment when $adjustment) may be dated $day. */
    public function accepts(Ledger $ledger, string $day, bool $adjustment): bool
    {
        [$closedThrough, $lockedThrough] = $this->watermarks($ledger);

        return $ledger->starts_on->toDateString() <= $day && ($adjustment ? $closedThrough : $lockedThrough) <= $day;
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
        $horizon = $ledger->today()->addYears(self::PREPARE_YEARS)->toDateString();
        if ($to->toDateString() > $horizon) {
            // A typo in the year would write thousands of rows, which freeze the ledger's calendar.
            throw new InvalidArgumentException("Periods are prepared at most ".self::PREPARE_YEARS." years ahead (until {$horizon}, got {$to->toDateString()}).");
        }
        AccountingDb::connection()->transaction(function () use ($ledger, $from, $to) {
            // The ledger first, as every other path that creates a period.
            $ledger = $this->lockForPosting($ledger);
            $calendar = $ledger->calendar();
            $first = max($from->toDateString(), $ledger->starts_on->toDateString(), $this->watermarks($ledger)[1]);
            if ($first > $to->toDateString()) {
                return;
            }
            $key = $calendar->key(CarbonImmutable::parse($first, 'UTC'));
            $last = $calendar->key($to);
            while (true) {
                $this->ensure($ledger, $key);
                if ($key === $last) {
                    return;
                }
                $key = $calendar->key($calendar->bounds($key)[1]);
            }
        });
    }

    /** Find or create the period row for $key (race-safe). The caller holds the ledger lock. */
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
        $calendar = $ledger->calendar();
        self::assertStorableYear($calendar, $calendar->fiscalYear($key));
        [$start, $end] = $calendar->bounds($key);
        AccountingDb::connection()->table('accounting_periods')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'ledger_id' => $ledger->getKey(),
            'key' => $key,
            'fiscal_year' => $calendar->fiscalYear($key),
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

    /** Dates are stored and compared as Y-m-d text: a fiscal year that starts before 0001 or ends after 9999 has none. @internal */
    public static function assertStorableYear(PeriodCalendar $calendar, string $fiscalYear): void
    {
        [$start, $end] = $calendar->fiscalYearBounds($fiscalYear);
        if ($start->year < 1 || $end->year > 9999) {
            throw new InvalidArgumentException("Fiscal year {$fiscalYear} is not within the years 0001 to 9999.");
        }
    }

    /** The exclusive end date of the latest hard-closed period, or '' if none. */
    public function closedThrough(Ledger $ledger): string
    {
        return $this->watermarks($ledger)[0];
    }

    /**
     * The exclusive end dates of the latest hard-closed period and of the
     * latest soft- or hard-closed one ('' for none), in one read.
     *
     * @return array{0: string, 1: string}
     */
    private function watermarks(Ledger $ledger): array
    {
        $row = AccountingDb::connection()->table('accounting_periods')
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('status', [PeriodStatus::SoftClosed->value, PeriodStatus::Closed->value])
            ->selectRaw('max(case when status = ? then ends_before end) as closed, max(ends_before) as locked', [PeriodStatus::Closed->value])
            ->first();

        return [substr((string) ($row->closed ?? ''), 0, 10), substr((string) ($row->locked ?? ''), 0, 10)];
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
            AccountingDb::assertReadCommitted('A soft close');
            $ledger->calendar()->bounds($key); // refuses a malformed key before it reaches the database
            if (($done = $this->alreadyIn($ledger, $key, PeriodStatus::SoftClosed)) !== null) {
                $this->assertAfterStart($ledger, $key);

                return $done;
            }
            $ledger = $ledger->lockedRow(exclusive: true);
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

            $this->write([$period->getKey()], [
                'status' => PeriodStatus::SoftClosed->value,
                'soft_closed_at' => UtcDateTime::now(),
                'soft_closed_by_type' => $actor?->getMorphClass(),
                'soft_closed_by_id' => $actor === null ? null : (string) $actor->getKey(),
            ]);

            // On PostgreSQL the trigger stamps the time: return what is stored.
            return $period->refresh();
        });
    }

    /**
     * Reopen a soft-closed period and every later soft-closed one, so a soft
     * close never sits after an open period (refused once it, or a later
     * one, is hard-closed). On an open or missing period it reopens the
     * later soft closes; a missing one with none after it is refused. Returns the period named; the periods' rows keep
     * only the latest reopen, so record the reason, and which periods a
     * cascade reopened, in your application.
     */
    public function reopen(Ledger $ledger, string $key, ?Model $actor = null): Period
    {
        Actor::assertStorable($actor);

        return AccountingDb::connection()->transaction(function () use ($ledger, $key, $actor) {
            AccountingDb::assertReadCommitted('A reopen');
            $this->assertAfterStart($ledger, $key);
            $start = $ledger->calendar()->bounds($key)[0]->toDateString();
            $softClosed = fn () => Period::query()
                ->where('ledger_id', $ledger->getKey())
                ->where('status', PeriodStatus::SoftClosed->value)
                ->where('starts_on', '>=', $start)
                ->pluck('id')->all();
            // Nothing to reopen: no exclusive lock either (see alreadyIn()).
            if (($open = $this->alreadyIn($ledger, $key, PeriodStatus::Open)) !== null && $softClosed() === []) {
                return $open;
            }
            $ledger = $ledger->lockedRow(exclusive: true);
            $this->assertAfterStart($ledger, $key);
            $existing = Period::query()->where('ledger_id', $ledger->getKey())->where('key', $key)->first();
            $softClosed = $softClosed();
            if ($existing?->status === PeriodStatus::Open && $softClosed === []) {
                return $existing;
            }
            // Checked before a row is created: an open row behind a hard close
            // would block every later close.
            if ($existing?->isClosed() || $this->closedThrough($ledger) > $start) {
                throw new PeriodNotClosable("Period {$key} is behind a hard close and cannot reopen.");
            }
            if ($existing === null && $softClosed === []) {
                // Its row would freeze the ledger's calendar for nothing.
                throw new PeriodNotClosable("Period {$key} was never closed; there is nothing to reopen.");
            }
            $period = $existing ?? $this->ensure($ledger, $key);
            // The soft close stays on record next to the reopen.
            if ($softClosed !== []) {
                $this->write($softClosed, [
                    'status' => PeriodStatus::Open->value,
                    'reopened_at' => UtcDateTime::now(),
                    'reopened_by_type' => $actor?->getMorphClass(),
                    'reopened_by_id' => $actor === null ? null : (string) $actor->getKey(),
                ]);
            }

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
        $calendar = $ledger->calendar();
        // The latest year end on or before the period's end: its own year's,
        // or else the end of the year before it.
        [$yearStart, $yearEnd] = $calendar->fiscalYearBounds($calendar->fiscalYear($period->key));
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
            $yearEnds[] = $calendar->fiscalYearBounds((string) $year)[1]->toDateString();
        }
        $yearEnds = array_unique(array_filter($yearEnds, fn (string $end) => $end > $closedThrough && $end <= $latest));
        sort($yearEnds);

        $end = $this->firstUnclosedYearEnd($ledger, $yearEnds);
        if ($end !== null) {
            $year = $calendar->fiscalYear($calendar->key(CarbonImmutable::parse($end, 'UTC')->subDay()));
            throw new PeriodNotClosable("Post the year-end close of fiscal year {$year} before hard-closing {$period->key}.");
        }
    }

    /**
     * The first of $yearEnds (ascending exclusive dates) at which a revenue
     * or expense balance, per account, currency and party, is not zero; null
     * if none. One pass over the rows, bucketed by year. Year ends behind the
     * last hard close were checked by the close that covered them, and
     * nothing posts behind it since, so every such balance is zero at the
     * latest of them: the pass starts there, not at the books start. @internal
     *
     * @param  list<string>  $yearEnds
     */
    public function firstUnclosedYearEnd(Ledger $ledger, array $yearEnds): ?string
    {
        $from = $this->yearEndClosedThrough($ledger);
        $yearEnds = array_values(array_filter($yearEnds, fn (string $end) => $from === null || $end > $from));
        $db = AccountingDb::connection();
        // Named, so the per-account indexes serve the scan.
        $accounts = $db->table('accounting_accounts')
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->pluck('id')->all();
        if ($yearEnds === [] || $accounts === []) {
            return null;
        }

        $bucket = 'case';
        foreach ($yearEnds as $i => $end) {
            $bucket .= " when s.entry_date < ? then {$i}";
        }
        $first = null;
        foreach (array_chunk($accounts, AccountingDb::IDS_PER_QUERY) as $ids) {
            $rows = $db->table('accounting_transfer_sides as s')
                ->where('s.ledger_id', $ledger->getKey())
                ->whereIn('s.account_id', $ids)
                ->where('s.entry_date', '<', end($yearEnds))
                ->when($from !== null, fn ($q) => $q->where('s.entry_date', '>=', $from))
                ->selectRaw("s.account_id, s.currency, s.party_type, s.party_id, {$bucket} end as bucket, s.base_amount", $yearEnds);
            // Each balance at the end of each bucket that has rows: a bucket
            // without rows leaves it as the bucket before it left it.
            $running = $db->query()->fromSub($rows, 'r')
                ->groupBy('account_id', 'currency', 'party_type', 'party_id', 'bucket')
                ->selectRaw('bucket, sum(sum(base_amount)) over (partition by account_id, currency, party_type, party_id order by bucket) as balance');
            $found = $db->query()->fromSub($running, 'b')->where('balance', '<>', 0)->min('bucket');
            $first = $found === null ? $first : min($first ?? (int) $found, (int) $found);
        }

        return $first === null ? null : $yearEnds[$first];
    }

    /** The latest fiscal year end on or before the last hard close's end, or null if none is closed. */
    private function yearEndClosedThrough(Ledger $ledger): ?string
    {
        $closedThrough = $this->closedThrough($ledger);
        if ($closedThrough === '') {
            return null;
        }
        $calendar = $ledger->calendar();
        [$start, $end] = $calendar->fiscalYearBounds($calendar->fiscalYear($calendar->key(CarbonImmutable::parse($closedThrough, 'UTC')->subDay())));

        return $end->toDateString() === $closedThrough ? $closedThrough : $start->toDateString();
    }

    /**
     * The period, if it is already in $status: an idempotent close returns
     * it without the exclusive ledger lock, which would stall every posting
     * of the ledger for nothing. A hard close is final; a soft close ends
     * only by a reopen, which the caller cannot tell from one just after.
     */
    private function alreadyIn(Ledger $ledger, string $key, PeriodStatus $status): ?Period
    {
        $period = Period::query()->where('ledger_id', $ledger->getKey())->where('key', $key)->first();

        return $period?->status === $status ? $period : null;
    }

    /** A period wholly before the books start holds nothing to close, and its row would block later closes. */
    private function assertAfterStart(Ledger $ledger, string $key): void
    {
        if ($ledger->calendar()->bounds($key)[1]->toDateString() <= $ledger->starts_on->toDateString()) {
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

    /**
     * With sequential_close on, every period from the books start up to this
     * one must have a row that is not $blocking. A month nobody posted in has
     * no row: it blocks too, so it cannot be skipped by its absence (close
     * it, which creates its row). Read-only: nothing is created here.
     *
     * @param  list<PeriodStatus>  $blocking
     */
    private function assertNoEarlier(Ledger $ledger, Period $period, array $blocking, string $verb): void
    {
        if (! config('accounting.periods.sequential_close', true)) {
            return;
        }
        $start = $ledger->starts_on->toDateString();
        $rows = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('starts_on', '<', $period->starts_on->toDateString())
            ->where('ends_before', '>', $start)
            ->get()->keyBy('key');
        $calendar = $ledger->calendar();
        $key = $calendar->key(CarbonImmutable::parse($start, 'UTC'));
        while ($calendar->bounds($key)[0]->toDateString() < $period->starts_on->toDateString()) {
            $row = $rows[$key] ?? null;
            if ($row === null || in_array($row->status, $blocking, true)) {
                throw new PeriodNotClosable("{$verb} {$key} before {$period->key}.");
            }
            $key = $calendar->key($calendar->bounds($key)[1]);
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
            AccountingDb::assertReadCommitted('A hard close');
            $ledger->calendar()->bounds($key); // as in softClose()
            if (($done = $this->alreadyIn($ledger, $key, PeriodStatus::Closed)) !== null) {
                return $done;
            }
            $ledger = $ledger->lockedRow(exclusive: true);
            $this->assertAfterStart($ledger, $key);
            $period = $this->ensure($ledger, $key);
            if ($period->isClosed()) {
                return $period;
            }

            $this->assertEnded($ledger, $period);
            $this->assertNoEarlier($ledger, $period, [PeriodStatus::Open, PeriodStatus::SoftClosed], 'Close');
            $this->assertYearClosed($ledger, $period);

            // Rows a raw writer left in a period that is not closed yet are
            // no certificate: replace them with the real one. Written by the
            // database from the totals certify() hashes, never held in PHP,
            // and hashed as stored rather than summed a second time (on
            // PostgreSQL the period guard then checks them against the rows).
            $db = AccountingDb::connection();
            $stray = $db->table('accounting_period_balances')->where('period_id', $period->getKey());
            // Looked for first: PostgreSQL asks for the DELETE privilege even
            // when no row matches, and the application's role has none.
            if ($stray->exists()) {
                $stray->delete();
            }
            $db->table('accounting_period_balances')->insertUsing(
                ['period_id', 'account_id', 'currency', 'party_key', 'net_amount', 'base_debit', 'base_credit'],
                $db->query()->fromSub($this->liveTotals($period), 't')
                    ->selectRaw('? as period_id', [$period->getKey()])
                    ->addSelect(['t.account_id', 't.currency', 't.party_key', 't.net_amount', 't.base_debit', 't.base_credit']),
            );
            $entryCount = $db->table('accounting_entries')->where('period_id', $period->getKey())->count();
            $certificate = PeriodCertificate::of(self::storedTotals($period)->cursor(), $entryCount);

            $this->write([$period->getKey()], [
                'status' => PeriodStatus::Closed->value,
                'closed_at' => UtcDateTime::now(),
                'closed_by_type' => $actor?->getMorphClass(),
                'closed_by_id' => $actor === null ? null : (string) $actor->getKey(),
                'entry_count' => $certificate->entryCount,
                'checksum' => $certificate->checksum,
            ]);

            return $period->refresh();
        });
    }

    /**
     * A period's certificate from its rows, as the ClosedPeriodsUnchanged
     * invariant recomputes it. hardClose() stores the same liveTotals() and
     * hashes them as stored, so the two cannot drift.
     */
    public function certify(Period $period): PeriodCertificate
    {
        $entryCount = AccountingDb::connection()->table('accounting_entries')
            ->where('period_id', $period->getKey())
            ->count();

        $totals = AccountingDb::connection()->query()->fromSub($this->liveTotals($period), 't')->select('t.*');

        return PeriodCertificate::of(self::certificateOrder($totals)->cursor(), $entryCount);
    }

    /** The certificate rows stored for $period, in certificate order. @internal */
    public static function storedTotals(Period $period): Builder
    {
        return self::certificateOrder(AccountingDb::connection()->table('accounting_period_balances')
            ->where('period_id', $period->getKey())
            ->select(['account_id', 'currency', 'party_key', 'net_amount', 'base_debit', 'base_credit']));
    }

    /** Per account, currency and party: what the period's transfers sum to. */
    private function liveTotals(Period $period): Builder
    {
        $db = AccountingDb::connection();
        $partyKey = in_array($db->getDriverName(), ['mysql', 'mariadb'], true)
            ? "case when s.party_id is null then '' else concat(s.party_type, ':', s.party_id) end"
            : "case when s.party_id is null then '' else s.party_type || ':' || s.party_id end";

        return $db->table('accounting_transfer_sides as s')
            ->join('accounting_entries as e', 'e.id', '=', 's.entry_id')
            ->where('e.period_id', $period->getKey())
            ->groupBy('s.account_id', 's.currency', 's.party_type', 's.party_id')
            ->selectRaw("s.account_id as account_id, s.currency as currency, {$partyKey} as party_key")
            ->selectRaw('coalesce(sum(s.amount), 0) as net_amount')
            ->selectRaw('coalesce(sum(case when s.base_amount > 0 then s.base_amount else 0 end), 0) as base_debit')
            ->selectRaw('coalesce(sum(case when s.base_amount < 0 then -s.base_amount else 0 end), 0) as base_credit');
    }

    /** One deterministic order for live and stored totals: byte order (PostgreSQL's default collation is not). */
    private static function certificateOrder(Builder $query): Builder
    {
        $c = $query->getConnection()->getDriverName() === 'pgsql' ? ' collate "C"' : '';

        return $query->orderByRaw("account_id{$c}, currency{$c}, party_key{$c}");
    }

    /** @param  list<string>  $ids  @param  array<string, mixed>  $values */
    private function write(array $ids, array $values): void
    {
        AccountingDb::connection()->table('accounting_periods')->whereIn('id', $ids)->update($values);
    }
}
