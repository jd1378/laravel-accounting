<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Period rows agree with the calendar, every entry's date is inside its
 * period, and nothing was recorded behind a close after that close.
 */
final class EntriesWithinTheirPeriod implements Invariant
{
    public function __construct(private readonly PeriodCalendar $calendar)
    {
    }

    public function name(): string
    {
        return 'entries_within_their_period';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        foreach (Period::query()->where('ledger_id', $ledger->getKey())->get() as $p) {
            [$start, $end] = $this->calendar->bounds($p->key);
            if ($start->toDateString() !== $p->starts_on->toDateString() || $end->toDateString() !== $p->ends_on->toDateString()) {
                yield new Breach($this->name(), $ledger->getKey(), "period {$p->key} bounds disagree with the calendar", [
                    'period' => $p->key, 'stored' => [$p->starts_on->toDateString(), $p->ends_on->toDateString()],
                    'calendar' => [$start->toDateString(), $end->toDateString()],
                ]);
            }
        }

        $outside = $db->table('accounting_entries as e')
            ->join('accounting_periods as p', 'p.id', '=', 'e.period_id')
            ->where('e.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->whereColumn('p.ledger_id', '<>', 'e.ledger_id')
                ->orWhereColumn('e.entry_date', '<', 'p.starts_on')
                ->orWhereColumn('e.entry_date', '>=', 'p.ends_on'))
            ->limit(1000)
            ->pluck('e.id');
        foreach ($outside as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$id} is dated outside its period", ['entry_id' => $id]);
        }

        $behind = $db->table('accounting_entries as e')
            ->join('accounting_periods as c', function ($j) {
                $j->on('c.ledger_id', '=', 'e.ledger_id')
                    ->where('c.status', '=', PeriodStatus::Closed->value)
                    ->whereColumn('c.ends_on', '>', 'e.entry_date')
                    ->whereColumn('e.created_at', '>', 'c.closed_at');
            })
            ->where('e.ledger_id', $ledger->getKey())
            ->distinct()
            ->limit(1000)
            ->pluck('e.id');
        foreach ($behind as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$id} was recorded behind a closed period", ['entry_id' => $id]);
        }
    }
}
