<?php

namespace Jd1378\Accounting\Reports;

/**
 * An account's balance in one currency, natural sign: positive when the
 * account holds what it normally holds (for a contra account, the opposite
 * of its type, e.g. accumulated depreciation positive when credit).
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
