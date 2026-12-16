<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * No account is past half of what a 64-bit integer holds, in units or in
 * base value. Posting does not sum an account on every increase, so nothing
 * else says so before the balance stops fitting, and from then on reading
 * it, withdrawing from it and hard-closing its period all fail. Warned of at
 * half, there is time to act.
 */
final class BalancesFit implements Invariant
{
    /** 2^62. */
    private const HALF = '4611686018427387904';

    public function name(): string
    {
        return 'balances_fit';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->groupBy('s.account_id', 'a.code', 's.currency')
            ->havingRaw('abs(sum(s.amount)) >= '.self::HALF.' or abs(sum(s.base_amount)) >= '.self::HALF)
            ->selectRaw('a.code as code, s.currency as currency, sum(s.amount) as amount, sum(s.base_amount) as base')
            ->orderBy('a.code')
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();

        foreach ($rows->take(Breach::LIST_LIMIT) as $r) {
            yield new Breach($this->name(), $ledger->getKey(), "account {$r->code} holds {$r->amount} {$r->currency} (base {$r->base}), more than half of what a 64-bit integer holds", [
                // Strings: past the limit they are no PHP int.
                'account' => $r->code, 'currency' => $r->currency, 'amount' => (string) $r->amount, 'base_amount' => (string) $r->base,
            ], Severity::Attention);
        }
        if ($rows->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'balances close to the 64-bit limit', Severity::Attention);
        }
    }
}
