<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry the package builds itself (reversal, revaluation, year-end close).
 * Internal: it skips the draft checks (account rules such as postable,
 * archived, party and the exchange account are not checked here; the
 * package builds the lines, and a revaluation or a year-end close must still
 * reach archived and exchange accounts). Only the package posts one:
 * Poster::postSystem() is private, and EntryDraft refuses the reserved
 * source types.
 *
 * @internal
 */
final class SystemEntry
{
    /**
     * @param  list<ResolvedLine>  $lines  balanced per currency, paired by the Pairer
     * @param  list<PairedTransfer>|null  $transfers  already paired (a reversal mirrors stored rows)
     * @param  array<string, mixed>|null  $meta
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
        public readonly ?array $meta = null,
    ) {
    }

    public function fingerprint(): string
    {
        $parts = [];
        if ($this->transfers !== null) {
            foreach ($this->transfers as $t) {
                $parts[] = json_encode(['t', $t->debit->accountCode, $t->debit->partyType, $t->debit->partyId, $t->credit->accountCode,
                    $t->credit->partyType, $t->credit->partyId, $t->currency, $t->amount, $t->baseAmount, $t->kind->value], JSON_THROW_ON_ERROR);
            }
        } else {
            foreach ($this->lines as $l) {
                $parts[] = json_encode(['l', $l->accountCode, $l->partyType, $l->partyId, $l->currency, $l->amount, $l->baseAmount, $l->kind->value], JSON_THROW_ON_ERROR);
            }
        }
        sort($parts, SORT_STRING);

        return hash('sha256', json_encode(['v4', $this->reversesEntryId, $this->adjusting, $parts], JSON_THROW_ON_ERROR));
    }
}
