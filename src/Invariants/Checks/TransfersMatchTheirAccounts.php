<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Every side of every transfer has its entry and its account and agrees
 * with that account: same ledger, postable, the account's fixed currency,
 * and its party rule. A cross-ledger side is a tenant leak. The exchange
 * account only carries generated rows: a `normal` row on it was written
 * directly. Accounts themselves keep the row rules SQLite has no CHECK
 * for: a known type and party rule, and only assets and liabilities
 * revaluable.
 */
final class TransfersMatchTheirAccounts implements Invariant
{
    public function name(): string
    {
        return 'transfers_match_their_accounts';
    }

    public function check(Ledger $ledger): iterable
    {
        $accounts = AccountingDb::connection()->table('accounting_accounts')
            ->where('ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->whereNotIn('type', array_map(fn (AccountType $t) => $t->value, AccountType::cases()))
                ->orWhereNotIn('parties', array_map(fn (PartyRule $p) => $p->value, PartyRule::cases()))
                ->orWhere(fn ($q) => $q->where('revaluable', true)->whereNotIn('type', [AccountType::Asset->value, AccountType::Liability->value])))
            ->limit(Breach::LIST_LIMIT + 1)
            ->get(['id', 'code']);
        foreach ($accounts->take(Breach::LIST_LIMIT) as $a) {
            yield new Breach($this->name(), $ledger->getKey(), "account {$a->code} has an invalid type, parties rule or revaluable flag", ['account_id' => $a->id]);
        }
        if ($accounts->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'accounts breaking their row rules');
        }

        $exchange = config('accounting.exchange.account');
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
                ->orWhere(fn ($q) => $q->where('a.parties', 'none')->whereNotNull('s.party_id'))
                ->when($exchange !== null, fn ($q) => $q->orWhere(fn ($q) => $q->where('a.code', (string) $exchange)->where('s.kind', 'normal'))))
            ->select(['s.transfer_id', 's.side', 's.account_id'])
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();
        if ($rows->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'transfer sides breaking their account\'s rules');
        }

        foreach ($rows->take(Breach::LIST_LIMIT) as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "{$r->side} side of transfer {$r->transfer_id} breaks its account's rules", [
                'transfer_id' => (int) $r->transfer_id, 'side' => $r->side, 'account_id' => $r->account_id,
            ]);
        }
    }
}
