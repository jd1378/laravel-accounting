<?php

namespace Jd1378\Accounting\Reports;

use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Support\Ints;

final class TrialBalanceRow
{
    public function __construct(
        public readonly string $accountId,
        public readonly string $code,
        public readonly string $name,
        public readonly AccountType $type,
        /** Signed base-currency sum, debit positive. */
        public readonly int $net,
        public readonly bool $contra = false,
        /** The group account it rolls up into, if any. */
        public readonly ?string $parentId = null,
    ) {
    }

    public function debit(): int
    {
        return max($this->net, 0);
    }

    public function credit(): int
    {
        return max(Ints::neg($this->net), 0);
    }

    /**
     * Positive when the account holds what it normally holds (for a contra
     * account, the opposite of its type). To total a group, sum `net` over
     * its descendants and give the total the group's sign: a contra child's
     * balance() has the opposite sign of its siblings'.
     */
    public function balance(): int
    {
        return $this->type->naturalBalance($this->net, $this->contra);
    }
}
