<?php

namespace Jd1378\Accounting\Posting;

/**
 * One line as written: an account goes up (increase) or down by $amount.
 *
 * @internal built by EntryDraft
 */
final class DraftLine
{
    public function __construct(
        public readonly string $accountCode,
        public readonly bool $increase,
        public readonly int $amount,
        public readonly ?string $partyType,
        public readonly ?string $partyId,
        public readonly ?string $currency,
        public readonly ?int $baseAmount,
        public readonly ?string $memo,
        /** The ledger of the Account model given, if one was: it must be the ledger posted to. */
        public readonly ?string $ledgerId = null,
    ) {
    }
}
