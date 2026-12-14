<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Every side of every transfer has its entry and its account and agrees
 * with that account: same ledger, postable, the account's fixed currency,
 * and its party rule. A cross-ledger side is a tenant leak.
 */
final class TransfersMatchTheirAccounts implements Invariant
{
    public function name(): string
    {
        return 'transfers_match_their_accounts';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->leftJoin('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->leftJoin('accounting_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->whereNull('a.id')
                ->orWhereNull('e.id')
                ->orWhereColumn('a.ledger_id', '<>', 's.ledger_id')
                ->orWhereColumn('e.ledger_id', '<>', 's.ledger_id')
                ->orWhereColumn('e.entry_date', '<>', 's.entry_date')
                ->orWhere('a.is_postable', false)
                ->orWhere(fn ($q) => $q->whereNotNull('a.fixed_currency')->whereColumn('a.fixed_currency', '<>', 's.currency'))
                ->orWhere(fn ($q) => $q->where('a.parties', 'required')->whereNull('s.party_id'))
                ->orWhere(fn ($q) => $q->where('a.parties', 'none')->whereNotNull('s.party_id')))
            ->select(['s.transfer_id', 's.side', 's.account_id'])
            ->limit(1000)
            ->get();

        foreach ($rows as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "{$r->side} side of transfer {$r->transfer_id} breaks its account's rules", [
                'transfer_id' => (int) $r->transfer_id, 'side' => $r->side, 'account_id' => $r->account_id,
            ]);
        }
    }
}
