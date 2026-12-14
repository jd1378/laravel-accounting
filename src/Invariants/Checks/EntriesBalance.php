<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/** Every entry has its declared lines (at least two) and balances in value and in every currency. */
final class EntriesBalance implements Invariant
{
    public function name(): string
    {
        return 'entries_balance';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_entries as e')
            ->leftJoin('accounting_lines as l', 'l.entry_id', '=', 'e.id')
            ->where('e.ledger_id', $ledger->getKey())
            ->groupBy('e.id', 'e.line_count')
            ->havingRaw('count(l.id) <> e.line_count or count(l.id) < 2 or coalesce(sum(l.base_amount), 0) <> 0')
            ->selectRaw('e.id as id, e.line_count as declared, count(l.id) as n, coalesce(sum(l.base_amount), 0) as total')
            ->get();

        foreach ($rows as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$r->id} is not balanced", [
                'entry_id' => $r->id, 'declared_lines' => (int) $r->declared, 'lines' => (int) $r->n, 'sum' => (int) $r->total,
            ]);
        }

        $perCurrency = AccountingDb::connection()->table('accounting_lines')
            ->where('ledger_id', $ledger->getKey())
            ->groupBy('entry_id', 'currency')
            ->havingRaw('sum(amount) <> 0')
            ->select(['entry_id', 'currency'])
            ->limit(1000)
            ->get();
        foreach ($perCurrency as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$r->entry_id} does not balance in {$r->currency}", [
                'entry_id' => $r->entry_id, 'currency' => $r->currency,
            ]);
        }
    }
}
