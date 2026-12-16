<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Every entry has all its transfers (at least one), numbered 1 to their
 * count, and every transfer is
 * well-formed: amounts >= 0, not both zero, the ledger's base currency,
 * base = amount in the base currency, a party type exactly when a party id,
 * not the same account and party on both sides, a known kind. On
 * PostgreSQL and MySQL these are CHECK constraints and foreign keys; on
 * SQLite this is the only check.
 */
final class EntriesAreWellFormed implements Invariant
{
    public function name(): string
    {
        return 'entries_well_formed';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        $counts = $db->table('accounting_entries as e')
            ->leftJoin('accounting_transfers as t', 't.entry_id', '=', 'e.id')
            ->where('e.ledger_id', $ledger->getKey())
            ->groupBy('e.id', 'e.transfer_count')
            ->havingRaw('count(t.id) <> e.transfer_count or e.transfer_count < 1 or min(t.seq) < 1 or max(t.seq) > e.transfer_count')
            ->selectRaw('e.id as id, e.transfer_count as declared, count(t.id) as n')
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();
        foreach ($counts->take(Breach::LIST_LIMIT) as $r) {
            $what = (int) $r->n === (int) $r->declared && (int) $r->n > 0 ? "has a transfer numbered outside 1..{$r->declared}" : "has {$r->n} of its {$r->declared} transfers";
            yield new Breach($this->name(), $ledger->getKey(), "entry {$r->id} {$what}", [
                'entry_id' => $r->id, 'declared' => (int) $r->declared, 'transfers' => (int) $r->n,
            ]);
        }
        if ($counts->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'incomplete entries');
        }

        $bad = $db->table('accounting_transfers as t')
            ->where('t.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->where('t.amount', '<', 0)
                ->orWhere('t.base_amount', '<', 0)
                ->orWhere(fn ($q) => $q->where('t.amount', 0)->where('t.base_amount', 0))
                ->orWhere('t.base_currency', '<>', $ledger->base_currency)
                ->orWhere(fn ($q) => $q->whereColumn('t.currency', 't.base_currency')->whereColumn('t.amount', '<>', 't.base_amount'))
                ->orWhereRaw('(t.debit_party_type is null) <> (t.debit_party_id is null)')
                ->orWhereRaw('(t.credit_party_type is null) <> (t.credit_party_id is null)')
                ->orWhere(fn ($q) => $q->whereColumn('t.debit_account_id', 't.credit_account_id')
                    ->whereRaw("coalesce(t.debit_party_type, '') = coalesce(t.credit_party_type, '')")
                    ->whereRaw("coalesce(t.debit_party_id, '') = coalesce(t.credit_party_id, '')"))
                // SQLite keeps 10.5 in an integer column.
                ->when($db->getDriverName() === 'sqlite', fn ($q) => $q->orWhereRaw("typeof(t.amount) <> 'integer' or typeof(t.base_amount) <> 'integer'"))
                ->orWhereNotIn('t.kind', array_map(fn (TransferKind $k) => $k->value, TransferKind::cases())))
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('t.id');
        foreach ($bad->take(Breach::LIST_LIMIT) as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "transfer {$id} is malformed", ['transfer_id' => (int) $id]);
        }
        if ($bad->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'malformed transfers');
        }
    }
}
