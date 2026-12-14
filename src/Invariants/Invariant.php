<?php

namespace Jd1378\Accounting\Invariants;

use Jd1378\Accounting\Models\Ledger;

/**
 * A narrow check the trial balance is blind to. A balanced ledger can still
 * hold a double payout or a payout to the wrong party: every bad write is
 * itself balanced. Write one invariant per thing that must be true, and
 * never "fix" the books from inside a check: report, then post a correction.
 */
interface Invariant
{
    public function name(): string;

    /** @return iterable<Breach> */
    public function check(Ledger $ledger): iterable;
}
