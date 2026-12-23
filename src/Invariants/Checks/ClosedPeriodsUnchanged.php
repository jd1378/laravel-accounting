<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Periods\PeriodCertificate;
use Jd1378\Accounting\Periods\PeriodManager;

/**
 * A closed period still holds what its close certified: the same entry
 * count and the same totals per account, currency and party; and the stored
 * period totals (used by balance roll-forward) still match. An edit that
 * keeps those (a description, source, actor, memo or date inside the period
 * rewritten, a transfer moved between entries) is not seen here. A hard
 * close is final: a period that is not closed but still carries its close
 * record or certificate rows was un-closed by a bypass, is reported, and is
 * still compared with the certificate it kept. Only a bypass (disabled
 * trigger, raw SQL, non-pgsql driver) can break this.
 *
 * A period hard-closed before it ended is reported too: with sequential
 * close it refuses every posting up to its end, and no reopen or delete can
 * take it back. Without allow_early_close the package never closes a period
 * before it ended; with it, one that has not begun is reported for attention.
 * A day of grace absorbs clocks that differ.
 */
final class ClosedPeriodsUnchanged implements Invariant
{
    public function __construct(private readonly PeriodManager $periods)
    {
    }

    public function name(): string
    {
        return 'closed_periods_unchanged';
    }

    public function check(Ledger $ledger): iterable
    {
        $closed = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q->where('status', PeriodStatus::Closed->value)
                ->orWhereNotNull('closed_at')
                ->orWhereNotNull('checksum')
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('accounting_period_balances as b')
                    ->whereColumn('b.period_id', 'accounting_periods.id')))
            ->orderBy('starts_on')
            ->get();

        $early = config('accounting.periods.allow_early_close', false);
        $tomorrow = $ledger->today()->addDay()->toDateString();
        foreach ($closed as $period) {
            // Raw: the cast throws on an unknown status, which EntriesWithinTheirPeriod reports.
            $status = (string) $period->getRawOriginal('status');
            if ($status === PeriodStatus::Closed->value
                && ($early ? $period->starts_on->toDateString() : $period->ends_before->toDateString()) > $tomorrow) {
                yield new Breach($this->name(), $ledger->getKey(), $early
                    ? "period {$period->key} was hard-closed before it began ({$period->starts_on->toDateString()}); postings up to its end are refused"
                    : "period {$period->key} was hard-closed before it ended ({$period->ends_before->toDateString()}), which allow_early_close is off for; postings up to its end are refused", [
                        'period' => $period->key, 'starts_on' => $period->starts_on->toDateString(), 'ends_before' => $period->ends_before->toDateString(),
                    ], $early ? Severity::Attention : Severity::Integrity);
            }
            if ($status !== PeriodStatus::Closed->value) {
                yield new Breach($this->name(), $ledger->getKey(), "period {$period->key} is {$status} but carries a hard-close record or certificate; a hard close is final", [
                    'period' => $period->key,
                ]);
                if ($period->checksum === null) {
                    continue;
                }
            }
            $live = $this->periods->certify($period);

            if ($live->checksum !== $period->checksum || $live->entryCount !== $period->entry_count) {
                yield new Breach($this->name(), $ledger->getKey(), "closed period {$period->key} changed since its close", [
                    'period' => $period->key,
                    'certified_entries' => $period->entry_count, 'live_entries' => $live->entryCount,
                ]);
            }

            // Streamed and hashed like the live totals: never held in memory.
            if (PeriodCertificate::of(PeriodManager::storedTotals($period)->cursor(), $live->entryCount)->checksum !== $live->checksum) {
                yield new Breach($this->name(), $ledger->getKey(), "stored totals of period {$period->key} disagree with its lines", [
                    'period' => $period->key,
                ]);
            }
        }
    }
}
