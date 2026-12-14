<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * A reversal is the exact mirror of its original (same accounts and parties,
 * opposite amounts) and is never itself reversed.
 */
final class ReversalsMirrorOriginals implements Invariant
{
    public function name(): string
    {
        return 'reversals_mirror_originals';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        $chained = $db->table('accounting_entries as r')
            ->join('accounting_entries as o', 'o.id', '=', 'r.reverses_entry_id')
            ->where('r.ledger_id', $ledger->getKey())
            ->whereNotNull('o.reverses_entry_id')
            ->pluck('r.id');
        foreach ($chained as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$id} reverses a reversal", ['entry_id' => $id]);
        }

        $unmatched = $db->table('accounting_entries as r')
            ->join('accounting_transfer_sides as l', function ($j) {
                $j->on('l.entry_id', '=', 'r.id')->orOn('l.entry_id', '=', 'r.reverses_entry_id');
            })
            ->where('r.ledger_id', $ledger->getKey())
            ->whereNotNull('r.reverses_entry_id')
            ->groupBy('r.id', 'l.account_id', 'l.currency', 'l.party_type', 'l.party_id')
            ->havingRaw('sum(l.base_amount) <> 0 or sum(l.amount) <> 0')
            ->distinct()
            ->limit(1000)
            ->pluck('r.id');
        foreach ($unmatched->unique() as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "reversal {$id} is not the mirror of its original", ['entry_id' => $id]);
        }
    }
}
