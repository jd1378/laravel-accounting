<?php

namespace Jd1378\Accounting\Periods;

/** What a closed period held at the instant it closed. */
final class PeriodCertificate
{
    /**
     * @param  array<string, array{0: int, 1: int}>  $totals  account id => [debit, credit]
     */
    private function __construct(
        public readonly array $totals,
        public readonly int $entryCount,
        public readonly string $checksum,
    ) {
    }

    /** @param  array<string, array{0: int, 1: int}>  $totals */
    public static function of(array $totals, int $entryCount): self
    {
        ksort($totals, SORT_STRING);
        $canonical = $entryCount;
        foreach ($totals as $account => [$debit, $credit]) {
            $canonical .= "|{$account}:{$debit}:{$credit}";
        }

        return new self($totals, $entryCount, hash('sha256', (string) $canonical));
    }
}
