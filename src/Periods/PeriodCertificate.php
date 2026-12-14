<?php

namespace Jd1378\Accounting\Periods;

/** What a closed period held at the instant it closed. */
final class PeriodCertificate
{
    /**
     * @param  array<string, array{0: int, 1: int, 2: int}>  $totals  "account id|currency|party key" => [net amount, base debit, base credit]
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
        $canonical = [$entryCount];
        foreach ($totals as $key => [$net, $baseDebit, $baseCredit]) {
            $canonical[] = [(string) $key, $net, $baseDebit, $baseCredit];
        }

        // JSON: no party id can imitate a separator, so different totals never share a checksum.
        return new self($totals, $entryCount, hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)));
    }
}
