<?php

namespace Jd1378\Accounting\Periods;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Models\PeriodBalance;
use Jd1378\Accounting\Support\AccountingDb;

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
     * Inside the caller's transaction: share-lock the ledger, find or create
     * the period of $date, and refuse when that date is behind any close.
     */
    public function openForPosting(Ledger $ledger, CarbonImmutable $date): Period
    {
        Ledger::query()->whereKey($ledger->getKey())->sharedLock()->firstOrFail();

        // Accounting dates are calendar dates: compare Y-m-d strings, never
        // instants (the ledger, app and UTC timezones may all differ).
        if ($ledger->starts_on !== null && $date->toDateString() < $ledger->starts_on->toDateString()) {
            throw new PeriodClosed("{$date->toDateString()} is before the books start ({$ledger->starts_on->toDateString()}).");
        }

        $period = $this->ensure($ledger, $this->calendar->key($date));

        if ($period->isClosed() || $this->closedThrough($ledger) > $date->toDateString()) {
            throw new PeriodClosed("{$date->toDateString()} is inside a closed period; post the correction in an open period.");
        }

        return $period;
    }

    /** Find or create the period row for $key (race-safe). */
    public function ensure(Ledger $ledger, string $key): Period
    {
        [$start, $end] = $this->calendar->bounds($key);

        Period::query()->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'ledger_id' => $ledger->getKey(),
            'key' => $key,
            'fiscal_year' => $this->calendar->fiscalYear($key),
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'status' => PeriodStatus::Open->value,
            'created_at' => CarbonImmutable::now(),
        ]);

        return Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('key', $key)
            ->firstOrFail();
    }

    /** The exclusive end date of the latest closed period, or '' if none. */
    public function closedThrough(Ledger $ledger): string
    {
        $end = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('status', PeriodStatus::Closed->value)
            ->max('ends_on');

        return $end === null ? '' : substr((string) $end, 0, 10);
    }

    /**
     * Close a period for good: certify what it holds (per-account totals,
     * entry count, checksum) and refuse every later write dated inside it.
     * Idempotent: closing a closed period returns it unchanged.
     */
    public function close(Ledger $ledger, string $key, ?Model $closedBy = null): Period
    {
        return AccountingDb::connection()->transaction(function () use ($ledger, $key, $closedBy) {
            Ledger::query()->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();

            $period = $this->ensure($ledger, $key);
            if ($period->isClosed()) {
                return $period;
            }

            if (! config('accounting.periods.allow_early_close', false)
                && $ledger->today()->toDateString() < $period->ends_on->toDateString()) {
                throw new PeriodNotClosable("Period {$key} has not ended yet.");
            }

            if (config('accounting.periods.sequential_close', true)) {
                $earlierOpen = Period::query()
                    ->where('ledger_id', $ledger->getKey())
                    ->where('status', PeriodStatus::Open->value)
                    ->where('starts_on', '<', $period->starts_on->toDateString())
                    ->orderBy('starts_on')
                    ->value('key');
                if ($earlierOpen !== null) {
                    throw new PeriodNotClosable("Close {$earlierOpen} before {$key}.");
                }
            }

            $certificate = $this->certify($period);

            foreach ($certificate->totals as $accountId => [$debit, $credit]) {
                PeriodBalance::query()->insert([
                    'period_id' => $period->getKey(),
                    'account_id' => $accountId,
                    'debit_total' => $debit,
                    'credit_total' => $credit,
                ]);
            }

            $period->forceFill([
                'status' => PeriodStatus::Closed,
                'closed_at' => CarbonImmutable::now(),
                'closed_by_type' => $closedBy?->getMorphClass(),
                'closed_by_id' => $closedBy === null ? null : (string) $closedBy->getKey(),
                'entry_count' => $certificate->entryCount,
                'checksum' => $certificate->checksum,
            ])->save();

            return $period;
        });
    }

    /**
     * The ONE computation of a period's certificate: close() writes it and the
     * ClosedPeriodsUnchanged invariant recomputes it, so the two cannot drift.
     */
    public function certify(Period $period): PeriodCertificate
    {
        $rows = AccountingDb::connection()->table('accounting_lines as l')
            ->join('accounting_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('e.period_id', $period->getKey())
            ->groupBy('l.account_id')
            ->orderBy('l.account_id')
            ->selectRaw('l.account_id as account_id')
            ->selectRaw('coalesce(sum(case when l.amount > 0 then l.amount else 0 end), 0) as debit')
            ->selectRaw('coalesce(sum(case when l.amount < 0 then -l.amount else 0 end), 0) as credit')
            ->get();

        $totals = [];
        foreach ($rows as $r) {
            $totals[(string) $r->account_id] = [(int) $r->debit, (int) $r->credit];
        }

        $entryCount = AccountingDb::connection()->table('accounting_entries')
            ->where('period_id', $period->getKey())
            ->count();

        return PeriodCertificate::of($totals, $entryCount);
    }
}
