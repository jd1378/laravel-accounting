<?php

namespace Jd1378\Accounting\Reports;

/**
 * An account's balance in one currency, natural sign (positive when the
 * account holds what its type normally holds).
 */
final class Balance
{
    public function __construct(
        public readonly string $currency,
        /** How much of $currency, minor units. */
        public readonly int $amount,
        /** Those rows' effect in the ledger's base currency (their carrying value). */
        public readonly int $baseAmount,
    ) {
    }
}
