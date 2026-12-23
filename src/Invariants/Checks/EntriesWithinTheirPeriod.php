<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Period rows have a known status and agree with the ledger's calendar, and every entry's date is
 * inside its period and not before the books start. (A write into a closed period is caught exactly by
 * ClosedPeriodsUnchanged. A write into an open period before a later closed
 * one, possible with sequential_close off, is not caught: comparing
 * created_at with closed_at would trust two app servers' clocks.)
 */
final class EntriesWithinTheirPeriod implements Invariant
{
    public function name(): string
    {
        return 'entries_within_their_period';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();
        $calendar = $ledger->calendar();

        foreach (Period::query()->where('ledger_id', $ledger->getKey())->get() as $p) {
            try {
                [$start, $end] = $calendar->bounds($p->key);
            } catch (\InvalidArgumentException) {
                yield new Breach($this->name(), $ledger->getKey(), "period {$p->key} is not a key of the calendar", ['period' => $p->key]);

                continue;
            }
            if ($start->toDateString() !== $p->starts_on->toDateString() || $end->toDateString() !== $p->ends_before->toDateString()) {
                yield new Breach($this->name(), $ledger->getKey(), "period {$p->key} bounds disagree with the calendar", [
                    'period' => $p->key, 'stored' => [$p->starts_on->toDateString(), $p->ends_before->toDateString()],
                    'calendar' => [$start->toDateString(), $end->toDateString()],
                ]);
            }
            // Year-end closing and the hard close of a year's last period group by it.
            $year = $calendar->fiscalYear($p->key);
            if ($year !== (string) $p->fiscal_year) {
                yield new Breach($this->name(), $ledger->getKey(), "period {$p->key} is stored in fiscal year {$p->fiscal_year}; the calendar says {$year}", [
                    'period' => $p->key, 'stored' => (string) $p->fiscal_year, 'calendar' => $year,
                ]);
            }
        }

        // Read raw: the model's cast throws on an unknown status.
        $unknown = $db->table('accounting_periods')
            ->where('ledger_id', $ledger->getKey())
            ->whereNotIn('status', array_column(PeriodStatus::cases(), 'value'))
            ->pluck('status', 'key');
        foreach ($unknown as $key => $status) {
            yield new Breach($this->name(), $ledger->getKey(), "period {$key} has the unknown status '{$status}'", ['period' => (string) $key, 'status' => $status]);
        }

        // A left join: an entry whose period row is gone is in no period, and
        // no close or roll-forward would ever count it.
        $outside = $db->table('accounting_entries as e')
            ->leftJoin('accounting_periods as p', 'p.id', '=', 'e.period_id')
            ->where('e.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->whereNull('p.id')
                ->orWhereColumn('p.ledger_id', '<>', 'e.ledger_id')
                ->orWhereColumn('e.entry_date', '<', 'p.starts_on')
                ->orWhereColumn('e.entry_date', '>=', 'p.ends_before'))
            ->limit(Breach::LIST_LIMIT + 1)
            ->selectRaw('e.id as entry_id, p.id as period_id')
            ->get();
        foreach ($outside->take(Breach::LIST_LIMIT) as $r) {
            yield new Breach($this->name(), $ledger->getKey(), $r->period_id === null ? "entry {$r->entry_id} belongs to no period" : "entry {$r->entry_id} is dated outside its period", ['entry_id' => $r->entry_id]);
        }
        if ($outside->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'entries dated outside their period');
        }

        // The PostgreSQL entry guard refuses these; elsewhere a raw write or
        // a raw change of starts_on can leave one.
        $early = $db->table('accounting_entries')
            ->where('ledger_id', $ledger->getKey())
            ->where('entry_date', '<', $ledger->starts_on->toDateString())
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('id');
        foreach ($early->take(Breach::LIST_LIMIT) as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$id} is dated before the books start ({$ledger->starts_on->toDateString()})", ['entry_id' => $id]);
        }
        if ($early->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'entries dated before the books start');
        }
    }
}
