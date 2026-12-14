<?php

namespace Jd1378\Accounting\Reports;

/** Revenue and expense accounts over a date range, in the base currency. */
final class IncomeStatement
{
    /** @param  list<TrialBalanceRow>  $rows */
    public function __construct(public readonly array $rows)
    {
    }

    /** Revenue minus expenses: positive is a profit. */
    public function netIncome(): int
    {
        return -array_sum(array_map(fn (TrialBalanceRow $r) => $r->net, $this->rows));
    }
}
