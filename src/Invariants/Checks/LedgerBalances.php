<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * The sides view every report reads sums to zero in base amounts and in
 * every currency, so every report sees balanced books. Stored rows balance
 * by construction (EntriesAreWellFormed checks them): this catches a view that no
 * longer shows each transfer from both sides. (It reads only the view: a
 * report query that drops a side on its own is not caught here.)
 */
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
            $base = Ints::add($base, Ints::fromDb($r->base));
            if (Ints::fromDb($r->amount) !== 0) {
                yield new Breach($this->name(), $ledger->getKey(), "ledger does not balance in {$r->currency}", ['currency' => $r->currency]);
            }
        }
        if ($base !== 0) {
            yield new Breach($this->name(), $ledger->getKey(), 'ledger does not balance in the base currency', ['sum' => $base]);
        }
    }
}
