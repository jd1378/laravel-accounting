<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * An entry before it is posted. Build it from the business event, then hand
 * it to Accounting::post(). Amounts are positive integers in the ledger
 * currency's minor unit; debit()/credit() give them their sign.
 *
 *   EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
 *       ->debit('1200', 11_000, party: $invoice->customer)
 *       ->credit('4000', 10_000)
 *       ->credit('2300', 1_000);
 */
final class EntryDraft
{
    /** @var list<DraftLine> */
    private array $lines = [];

    private ?Model $actor = null;

    /** @var array<string, mixed>|null */
    private ?array $meta = null;

    private ?string $reversesEntryId = null;

    private function __construct(
        public readonly string $sourceType,
        public readonly string $sourceId,
        public readonly string $role,
        public readonly CarbonImmutable $date,
        public readonly string $description,
    ) {
        if ($sourceType === '' || $sourceId === '' || $role === '') {
            throw new InvalidArgumentException('An entry needs a source type, source id and posting role.');
        }
    }

    /**
     * @param  Model  $source  the document that causes the entry (invoice, payment...)
     * @param  string  $role  which posting of that document this is ('issue', 'payment', 'cogs'...);
     *                        together with the source it is the idempotency key
     */
    public static function for(Model $source, string $role, DateTimeInterface|string $date, string $description): self
    {
        if (! $source->exists) {
            throw new InvalidArgumentException('Post from a saved source document: its key is the idempotency key.');
        }

        return new self($source->getMorphClass(), (string) $source->getKey(), $role, self::date($date), $description);
    }

    /** For sources that are not Eloquent models (an external event id, a batch run...). */
    public static function forRef(string $sourceType, string $sourceId, string $role, DateTimeInterface|string $date, string $description): self
    {
        return new self($sourceType, $sourceId, $role, self::date($date), $description);
    }

    public function debit(string $accountCode, int $amount, ?Model $party = null, ?string $memo = null): self
    {
        return $this->add($accountCode, $this->positive($amount), $party, $memo);
    }

    public function credit(string $accountCode, int $amount, ?Model $party = null, ?string $memo = null): self
    {
        return $this->add($accountCode, -$this->positive($amount), $party, $memo);
    }

    /** A line with a raw signed amount and party reference (used by reversal). */
    public function signedLine(DraftLine $line): self
    {
        $this->lines[] = $line;

        return $this;
    }

    public function by(?Model $actor): self
    {
        $this->actor = $actor;

        return $this;
    }

    /** @param  array<string, mixed>  $meta */
    public function meta(array $meta): self
    {
        $this->meta = $meta;

        return $this;
    }

    /** @internal set by Poster::reverse() */
    public function reversing(string $entryId): self
    {
        $this->reversesEntryId = $entryId;

        return $this;
    }

    /** @return list<DraftLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function actor(): ?Model
    {
        return $this->actor;
    }

    /** @return array<string, mixed>|null */
    public function metaData(): ?array
    {
        return $this->meta;
    }

    public function reversesEntryId(): ?string
    {
        return $this->reversesEntryId;
    }

    /**
     * What makes two postings "the same": the accounts, amounts, parties and
     * the reversal link, order-insensitive. Description, memo, meta and date
     * are left out so a retry with reworded text or a retry after midnight is
     * still recognized as a retry.
     */
    public function fingerprint(): string
    {
        $parts = array_map(
            fn (DraftLine $l) => implode("\x1f", [$l->accountCode, (string) $l->amount, $l->partyType ?? '', $l->partyId ?? '']),
            $this->lines,
        );
        sort($parts, SORT_STRING);

        return hash('sha256', ($this->reversesEntryId ?? '')."\x1e".implode("\x1e", $parts));
    }

    private function add(string $accountCode, int $amount, ?Model $party, ?string $memo): self
    {
        $this->lines[] = new DraftLine(
            $accountCode,
            $amount,
            $party?->getMorphClass(),
            $party === null ? null : (string) $party->getKey(),
            $memo,
        );

        return $this;
    }

    private function positive(int $amount): int
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException("debit()/credit() take a positive amount in minor units (got {$amount}).");
        }

        return $amount;
    }

    private static function date(DateTimeInterface|string $date): CarbonImmutable
    {
        // The accounting date is a calendar date, not an instant: keep the
        // Y-m-d as written and drop the time.
        $ymd = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            throw new InvalidArgumentException("Entry date must be Y-m-d (got {$ymd}).");
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC');
    }
}
