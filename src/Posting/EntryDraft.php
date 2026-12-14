<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * An entry before it is posted. Build it from the business event, then hand
 * it to Accounting::post(). Amounts are positive integers in minor units;
 * debit()/credit() give them their sign.
 *
 *   EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
 *       ->debit('1200', 11_000, party: $invoice->customer)
 *       ->credit('4000', 10_000)
 *       ->credit('2300', 1_000);
 *
 * Another currency: give the line's currency, its amount in that currency's
 * minor units, and what it is worth in the ledger's base currency. You
 * convert, with the rate source you trust; the ledger does no decimal math.
 *
 *   EntryDraft::forRef('swap', $id, 'convert', $date, 'Buy 100 USDT')
 *       ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 60_000_000_0)
 *       ->credit('1100', 60_000_000_0);                    // IRR, the base currency
 *
 * An entry that exchanges currencies gets its trading lines added for you
 * (accounting.exchange.trading_account).
 */
final class EntryDraft
{
    /** @var list<DraftLine> */
    private array $lines = [];

    private ?Model $actor = null;

    /** @var array<string, mixed>|null */
    private ?array $meta = null;

    private ?string $reversesEntryId = null;

    private bool $adjustment = false;

    private function __construct(
        public readonly string $sourceType,
        public readonly string $sourceId,
        public readonly string $purpose,
        public readonly CarbonImmutable $date,
        public readonly string $description,
    ) {
        if ($sourceType === '' || $sourceId === '' || $purpose === '') {
            throw new InvalidArgumentException('An entry needs a source type, source id and purpose.');
        }
    }

    /**
     * @param  Model  $source  the document that causes the entry (invoice, payment...)
     * @param  string  $purpose  which posting of that document this is ('issue', 'payment', 'cogs'...);
     *                           together with the source it is the idempotency key
     */
    public static function for(Model $source, string $purpose, DateTimeInterface|string $date, string $description): self
    {
        if (! $source->exists) {
            throw new InvalidArgumentException('Post from a saved source document: its key is the idempotency key.');
        }

        return new self($source->getMorphClass(), (string) $source->getKey(), $purpose, self::date($date), $description);
    }

    /** For sources that are not Eloquent models (an external event id, a batch run...). */
    public static function forRef(string $sourceType, string $sourceId, string $purpose, DateTimeInterface|string $date, string $description): self
    {
        return new self($sourceType, $sourceId, $purpose, self::date($date), $description);
    }

    /**
     * @param  int  $amount  positive, in minor units of $currency (default: the base currency)
     * @param  int|null  $baseAmount  required for another currency: what $amount is worth
     *                                in the base currency, positive, in minor units
     */
    public function debit(string $accountCode, int $amount, ?Model $party = null, ?string $memo = null, ?string $currency = null, ?int $baseAmount = null): self
    {
        return $this->add($accountCode, $this->positive($amount), $party, $memo, $currency, $baseAmount === null ? null : $this->nonNegative($baseAmount));
    }

    public function credit(string $accountCode, int $amount, ?Model $party = null, ?string $memo = null, ?string $currency = null, ?int $baseAmount = null): self
    {
        return $this->add($accountCode, -$this->positive($amount), $party, $memo, $currency, $baseAmount === null ? null : -$this->nonNegative($baseAmount));
    }

    /**
     * A realized exchange gain in $currency: a value-only line on the trading
     * account. E.g. a USDT receivable booked at $100 and settled when the 100
     * USDT were worth $110: ->exchangeGain('USDT', 1_000). Units do not move.
     */
    public function exchangeGain(string $currency, int $baseAmount): self
    {
        $this->lines[] = new DraftLine(self::TRADING, 0, null, null, 'Exchange gain', $currency, -$this->positive($baseAmount));

        return $this;
    }

    /** A realized exchange loss in $currency (see exchangeGain()). */
    public function exchangeLoss(string $currency, int $baseAmount): self
    {
        $this->lines[] = new DraftLine(self::TRADING, 0, null, null, 'Exchange loss', $currency, $this->positive($baseAmount));

        return $this;
    }

    /** Placeholder for the configured trading account. */
    public const TRADING = '@trading';

    /**
     * Mark as an adjusting entry: allowed into a soft-closed period
     * (accruals, audit adjustments). This is a privilege, not a workaround
     * for PeriodClosed: authorize who may do it in your application.
     */
    public function asAdjustingEntry(): self
    {
        $this->adjustment = true;

        return $this;
    }

    public function isAdjustment(): bool
    {
        return $this->adjustment;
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
     * What makes two postings "the same": accounts, currencies, amounts,
     * base amounts, parties and the reversal link, order-insensitive.
     * Description, memo, meta and date are left out so a retry with
     * reworded text or after midnight is still a retry.
     */
    public function fingerprint(string $baseCurrency): string
    {
        $parts = array_map(
            fn (DraftLine $l) => implode("\x1f", [
                $l->accountCode, $l->currency ?? $baseCurrency, (string) $l->amount,
                // A base-currency line's base amount is its amount: omit it, so
                // debit(x, 500) and debit(x, 500, currency: B, baseAmount: 500) match.
                $l->baseAmount === null || ($l->currency ?? $baseCurrency) === $baseCurrency ? '' : (string) $l->baseAmount,
                $l->partyType ?? '', $l->partyId ?? '',
            ]),
            $this->lines,
        );
        sort($parts, SORT_STRING);

        return hash('sha256', ($this->reversesEntryId ?? '')."\x1e".implode("\x1e", $parts));
    }

    private function add(string $accountCode, int $amount, ?Model $party, ?string $memo, ?string $currency, ?int $baseAmount): self
    {
        $this->lines[] = new DraftLine(
            $accountCode,
            $amount,
            $party?->getMorphClass(),
            $party === null ? null : (string) $party->getKey(),
            $memo,
            $currency,
            $baseAmount,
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

    private function nonNegative(int $amount): int
    {
        if ($amount < 0) {
            throw new InvalidArgumentException("A base amount is given unsigned; debit()/credit() set its sign (got {$amount}).");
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
