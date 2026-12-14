<?php

namespace Jd1378\Accounting\Posting;

/** One line of a draft. amount is signed minor units: debit > 0, credit < 0. */
final class DraftLine
{
    public function __construct(
        public readonly string $accountCode,
        public readonly int $amount,
        public readonly ?string $partyType = null,
        public readonly ?string $partyId = null,
        public readonly ?string $memo = null,
    ) {
    }
}
