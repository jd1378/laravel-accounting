<?php

namespace Jd1378\Accounting\Posting;

/**
 * One line of a draft. $amount is signed (debit > 0, credit < 0) in minor
 * units of $currency (null = the ledger's base currency). $baseAmount is the
 * line's signed value in the base currency: required for a foreign currency,
 * equal to $amount (or null) for the base currency.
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
        public readonly ?int $baseAmount = null,
    ) {
    }
}
