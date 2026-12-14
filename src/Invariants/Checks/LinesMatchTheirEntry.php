<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Each line agrees with its entry (ledger, date) and posts to a postable
 * account of the same ledger, with a party where the account needs one.
 * A cross-ledger line is a tenant leak.
 */
final class LinesMatchTheirEntry implements Invariant
{
    public function name(): string
    {
        return 'lines_match_their_entry';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_lines as l')
            ->join('accounting_entries as e', 'e.id', '=', 'l.entry_id')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
            ->join('accounting_ledgers as g', 'g.id', '=', 'l.ledger_id')
            ->where(fn ($q) => $q->where('l.ledger_id', $ledger->getKey())->orWhere('e.ledger_id', $ledger->getKey()))
            ->where(fn ($q) => $q
                ->whereColumn('l.ledger_id', '<>', 'e.ledger_id')
                ->orWhereColumn('l.entry_date', '<>', 'e.entry_date')
                ->orWhereColumn('a.ledger_id', '<>', 'l.ledger_id')
                ->orWhere('a.is_postable', false)
                ->orWhere(fn ($q) => $q->where('a.requires_party', true)->where(fn ($q) => $q->whereNull('l.party_id')->orWhereNull('l.party_type')))
                ->orWhere(fn ($q) => $q->whereNotNull('a.fixed_currency')->whereColumn('a.fixed_currency', '<>', 'l.currency'))
                ->orWhere(fn ($q) => $q->whereColumn('l.currency', 'g.base_currency')->whereColumn('l.amount', '<>', 'l.base_amount')))
            ->select(['l.id', 'l.entry_id', 'l.account_id'])
            ->limit(1000)
            ->get();

        foreach ($rows as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "line {$r->id} disagrees with its entry or account", [
                'line_id' => (int) $r->id, 'entry_id' => $r->entry_id, 'account_id' => $r->account_id,
            ]);
        }
    }
}
