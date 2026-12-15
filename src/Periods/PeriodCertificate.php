<?php

namespace Jd1378\Accounting\Periods;

use Jd1378\Accounting\Support\Ints;

/** What a closed period held at the instant it closed. */
final class PeriodCertificate
{
    private function __construct(
        public readonly int $entryCount,
        public readonly string $checksum,
    ) {
    }

    /**
     * Hashed as they stream, so a period with a million parties is never
     * held in memory.
     *
     * @param  iterable<object{account_id: string, currency: string, party_key: string, net_amount: mixed, base_debit: mixed, base_credit: mixed}>  $rows
     *                                                                                                                                                  in PeriodManager::certificateOrder()
     */
    public static function of(iterable $rows, int $entryCount): self
    {
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$entryCount], JSON_THROW_ON_ERROR));
        foreach ($rows as $r) {
            // One JSON array per row: no party id can imitate a separator.
            hash_update($hash, "\n".json_encode([
                (string) $r->account_id, (string) $r->currency, (string) $r->party_key,
                Ints::fromDb($r->net_amount), Ints::fromDb($r->base_debit), Ints::fromDb($r->base_credit),
            ], JSON_THROW_ON_ERROR));
        }

        return new self($entryCount, hash_final($hash));
    }
}
