<?php

namespace Jd1378\Accounting\Reports;

use Carbon\CarbonImmutable;

final class StatementLine
{
    public function __construct(
        public readonly CarbonImmutable $date,
        public readonly string $entryId,
        public readonly ?string $number,
        public readonly string $description,
        public readonly ?string $memo,
        public readonly int $debit,
        public readonly int $credit,
        /** Natural-sign running balance after this line. */
        public readonly int $balance,
    ) {
    }
}
