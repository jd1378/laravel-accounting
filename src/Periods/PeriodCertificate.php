<?php

namespace Jd1378\Accounting\Periods;

/** What a closed period held at the instant it closed. */
final class PeriodCertificate
{
    /**
     * @param  array<string, array{0: int, 1: int, 2: int}>  $totals  "account id|currency" => [functional debit, functional credit, net in currency]
     */
    private function __construct(
        public readonly array $totals,
        public readonly int $entryCount,
        public readonly string $checksum,
    ) {
    }

    /** @param  array<string, array{0: int, 1: int, 2: int}>  $totals */
    public static function of(array $totals, int $entryCount): self
    {
        ksort($totals, SORT_STRING);
        $canonical = $entryCount;
        foreach ($totals as $key => [$debit, $credit, $fxNet]) {
            $canonical .= "/{$key}:{$debit}:{$credit}:{$fxNet}";
        }

        return new self($totals, $entryCount, hash('sha256', (string) $canonical));
    }
}
