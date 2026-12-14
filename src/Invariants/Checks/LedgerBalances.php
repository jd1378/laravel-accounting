<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;

/** All lines of the ledger sum to zero in the base currency (the trial balance balances). */
final class LedgerBalances implements Invariant
{
    public function name(): string
    {
        return 'ledger_balances';
    }

    public function check(Ledger $ledger): iterable
    {
        $sum = (int) AccountingDb::connection()->table('accounting_lines')
            ->where('ledger_id', $ledger->getKey())
            ->sum('base_amount');

        if ($sum !== 0) {
            yield new Breach($this->name(), $ledger->getKey(), 'ledger lines do not sum to zero', ['sum' => $sum]);
        }
    }
}
