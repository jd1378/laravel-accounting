<?php

namespace Jd1378\Accounting\Posting;

use Jd1378\Accounting\Enums\TransferKind;

/** A transfer about to be stored (or shown by preview()). Amounts are >= 0. */
final class PairedTransfer
{
    public function __construct(
        public readonly ResolvedLine $debit,
        public readonly ResolvedLine $credit,
        public readonly string $currency,
        public readonly int $amount,
        public readonly int $baseAmount,
        public readonly TransferKind $kind,
    ) {
    }
}
