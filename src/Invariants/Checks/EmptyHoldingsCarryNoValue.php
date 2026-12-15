<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * A foreign-currency balance of an asset or liability account that is not
 * revaluable carries no base value once it holds no units. A residue means
 * a disposal or settlement relieved something other than the carrying
 * value, so the gain or loss stayed on the balance sheet instead of
 * reaching the exchange account (relieve at the carrying value and declare
 * the difference with exchangeGain() / exchangeLoss()). Revaluable accounts
 * are left out: the next revaluation clears such a residue into the
 * exchange account.
 */
final class EmptyHoldingsCarryNoValue implements Invariant
{
    public function name(): string
    {
        return 'empty_holdings_carry_no_value';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('a.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Asset->value, AccountType::Liability->value])
            ->where('a.revaluable', false)
            ->where('s.currency', '<>', $ledger->base_currency)
            ->groupBy('s.account_id', 'a.code', 's.currency', 's.party_type', 's.party_id')
            ->havingRaw('sum(s.amount) = 0 and sum(s.base_amount) <> 0')
            ->selectRaw('a.code as code, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.base_amount) as base')
            ->orderBy('a.code')
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();

        foreach ($rows->take(Breach::LIST_LIMIT) as $r) {
            $base = Ints::fromDb($r->base);
            $who = $r->party_id === null ? '' : " for {$r->party_type}:{$r->party_id}";
            yield new Breach($this->name(), $ledger->getKey(), "account {$r->code}{$who} holds no {$r->currency} but carries {$base} in the base currency", [
                'account' => $r->code, 'currency' => $r->currency, 'party_type' => $r->party_type,
                'party_id' => $r->party_id, 'base_amount' => $base,
            ], Severity::Attention);
        }
        if ($rows->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'empty holdings that carry a value', Severity::Attention);
        }
    }
}
