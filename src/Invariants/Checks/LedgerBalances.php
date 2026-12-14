<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/** The ledger's sides sum to zero in base amounts and in every currency (the trial balance balances). */
final class LedgerBalances implements Invariant
{
    public function name(): string
    {
        return 'ledger_balances';
    }

    public function check(Ledger $ledger): iterable
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides')
            ->where('ledger_id', $ledger->getKey())
            ->groupBy('currency')
            ->selectRaw('currency, sum(amount) as amount, sum(base_amount) as base')
            ->get();
        $base = 0;
        foreach ($rows as $r) {
            $base += Ints::fromDb($r->base);
            if (Ints::fromDb($r->amount) !== 0) {
                yield new Breach($this->name(), $ledger->getKey(), "ledger does not balance in {$r->currency}", ['currency' => $r->currency]);
            }
        }
        if ($base !== 0) {
            yield new Breach($this->name(), $ledger->getKey(), 'ledger does not balance in the base currency', ['sum' => $base]);
        }
    }
}
