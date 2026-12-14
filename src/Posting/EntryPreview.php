<?php

namespace Jd1378\Accounting\Posting;

/**
 * What post() would store, without writing anything: the lines with their
 * debit/credit side decided (including generated exchange and rounding
 * lines), and the transfers they pair into. For tests and review.
 */
final class EntryPreview
{
    /**
     * @param  list<ResolvedLine>  $lines
     * @param  list<PairedTransfer>  $transfers
     */
    public function __construct(public readonly array $lines, public readonly array $transfers)
    {
    }

    /** @return list<string> e.g. "Dr 1150 100000000 USDT (base 10000)" */
    public function journal(): array
    {
        return array_map(fn (ResolvedLine $l) => sprintf(
            '%s %s %d %s (base %d)%s',
            $l->isDebit() ? 'Dr' : 'Cr',
            $l->accountCode,
            abs($l->amount),
            $l->currency,
            abs($l->baseAmount),
            $l->partyId === null ? '' : " [{$l->partyType}:{$l->partyId}]",
        ), $this->lines);
    }
}
