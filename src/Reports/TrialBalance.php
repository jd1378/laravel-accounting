<?php

namespace Jd1378\Accounting\Reports;

use Jd1378\Accounting\Support\Ints;

final class TrialBalance
{
    /** @param  list<TrialBalanceRow>  $rows */
    public function __construct(public readonly array $rows)
    {
    }

    public function totalDebit(): int
    {
        return Ints::sum(array_map(fn (TrialBalanceRow $r) => $r->debit(), $this->rows));
    }

    public function totalCredit(): int
    {
        return Ints::sum(array_map(fn (TrialBalanceRow $r) => $r->credit(), $this->rows));
    }

    /**
     * Always true when every entry balances. It proves nothing about whether
     * the right accounts were used: see the invariants for that.
     */
    public function isBalanced(): bool
    {
        return $this->totalDebit() === $this->totalCredit();
    }
}
