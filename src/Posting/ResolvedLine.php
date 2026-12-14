<?php

namespace Jd1378\Accounting\Posting;

use Jd1378\Accounting\Enums\TransferKind;

/**
 * A line with its side decided: signed debit-positive amounts.
 *
 * @internal
 */
final class ResolvedLine
{
    public function __construct(
        public readonly string $accountCode,
        public readonly string $currency,
        /** Signed, debit > 0, minor units of $currency. */
        public readonly int $amount,
        /** Signed, debit > 0, the line's effect in the base currency. */
        public readonly int $baseAmount,
        public readonly ?string $partyType = null,
        public readonly ?string $partyId = null,
        public readonly ?string $memo = null,
        public readonly TransferKind $kind = TransferKind::Normal,
    ) {
    }

    public function isDebit(): bool
    {
        return $this->amount > 0 || ($this->amount === 0 && $this->baseAmount > 0);
    }

    public function partyKey(): string
    {
        return $this->partyId === null ? '' : "{$this->partyType}:{$this->partyId}";
    }
}
