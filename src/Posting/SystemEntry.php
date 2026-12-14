<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry the package builds itself (reversal, revaluation, year-end close).
 * Not reachable from application code: nothing public can claim to be a
 * reversal or write to the exchange account directly.
 *
 * @internal
 */
final class SystemEntry
{
    /**
     * @param  list<ResolvedLine>  $lines  balanced per currency, paired by the Pairer
     * @param  list<PairedTransfer>|null  $transfers  already paired (a reversal mirrors stored rows)
     */
    public function __construct(
        public readonly string $sourceType,
        public readonly string $sourceId,
        public readonly string $purpose,
        public readonly CarbonImmutable $date,
        public readonly string $description,
        public readonly array $lines = [],
        public readonly ?array $transfers = null,
        public readonly bool $adjusting = false,
        public readonly ?Model $actor = null,
        public readonly ?string $reversesEntryId = null,
    ) {
    }

    public function fingerprint(): string
    {
        $parts = [];
        if ($this->transfers !== null) {
            foreach ($this->transfers as $t) {
                $parts[] = implode("\x1f", ['t', $t->debit->accountCode, $t->debit->partyKey(), $t->credit->accountCode,
                    $t->credit->partyKey(), $t->currency, $t->amount, $t->baseAmount]);
            }
        } else {
            foreach ($this->lines as $l) {
                $parts[] = implode("\x1f", ['l', $l->accountCode, $l->partyKey(), $l->currency, $l->amount, $l->baseAmount]);
            }
        }
        sort($parts, SORT_STRING);

        return hash('sha256', 'v2'."\x1e".($this->reversesEntryId ?? '')."\x1e".implode("\x1e", $parts));
    }
}
