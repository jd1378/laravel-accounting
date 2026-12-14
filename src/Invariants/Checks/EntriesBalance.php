<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Every entry has all its transfers and every transfer is well-formed
 * (amounts >= 0, not both zero, base = amount in the base currency, not
 * the same account and party on both sides). On PostgreSQL and MySQL the
 * row rules are CHECK constraints; on SQLite this is the only check.
 */
final class EntriesBalance implements Invariant
{
    public function name(): string
    {
        return 'entries_balance';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        $counts = $db->table('accounting_entries as e')
            ->leftJoin('accounting_transfers as t', 't.entry_id', '=', 'e.id')
            ->where('e.ledger_id', $ledger->getKey())
            ->groupBy('e.id', 'e.transfer_count')
            ->havingRaw('count(t.id) <> e.transfer_count')
            ->selectRaw('e.id as id, e.transfer_count as declared, count(t.id) as n')
            ->limit(1000)
            ->get();
        foreach ($counts as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$r->id} has {$r->n} of its {$r->declared} transfers", [
                'entry_id' => $r->id, 'declared' => (int) $r->declared, 'transfers' => (int) $r->n,
            ]);
        }

        $bad = $db->table('accounting_transfers as t')
            ->where('t.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->where('t.amount', '<', 0)
                ->orWhere('t.base_amount', '<', 0)
                ->orWhere(fn ($q) => $q->where('t.amount', 0)->where('t.base_amount', 0))
                ->orWhere(fn ($q) => $q->whereColumn('t.currency', 't.base_currency')->whereColumn('t.amount', '<>', 't.base_amount'))
                ->orWhere(fn ($q) => $q->whereColumn('t.debit_account_id', 't.credit_account_id')
                    ->whereRaw("coalesce(t.debit_party_id, '') = coalesce(t.credit_party_id, '')")))
            ->limit(1000)
            ->pluck('t.id');
        foreach ($bad as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "transfer {$id} is malformed", ['transfer_id' => (int) $id]);
        }
    }
}
