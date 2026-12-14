<?php

namespace Jd1378\Accounting\Posting;

/**
 * One line of a draft. $amount is signed (debit > 0, credit < 0) in minor
 * units of $currency (null = the ledger's functional currency). $functional,
 * when set, fixes the functional amount instead of converting at a rate:
 * used by reversals, revaluation and the year-end close.
 */
final class DraftLine
{
    public function __construct(
        public readonly string $accountCode,
        public readonly int $amount,
        public readonly ?string $partyType = null,
        public readonly ?string $partyId = null,
        public readonly ?string $memo = null,
        public readonly ?string $currency = null,
        public readonly ?int $functional = null,
    ) {
    }
}
