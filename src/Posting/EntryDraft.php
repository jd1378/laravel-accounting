<?php

namespace Jd1378\Accounting\Posting;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Jd1378\Accounting\Holds;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Support\Actor;
use Jd1378\Accounting\Support\Dates;
use Jd1378\Accounting\Support\Ints;
use Jd1378\Accounting\Support\ModelKey;
use Jd1378\Accounting\Support\Text;

/**
 * An entry before it is posted: one business event, written as lines. Each
 * line says an account's balance goes up (increase) or down (decrease); the
 * ledger knows each account's type and turns that into debits and credits.
 *
 *   EntryDraft::for($invoice, 'issue', $invoice->issued_on, "Invoice {$invoice->number}")
 *       ->increase('1200', 11_000, party: $invoice->customer)   // receivable up
 *       ->increase('4000', 10_000)                              // sales up
 *       ->increase('2300', 1_000);                              // tax payable up
 *
 * Amounts are positive integers in minor units. A line in another currency
 * gives the currency and what the amount is worth in the ledger's base
 * currency; you convert, the ledger does no decimal math:
 *
 *   ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)   // 100 USDT worth $100.00
 *
 * An entry that exchanges currencies gets its exchange rows added for you.
 */
final class EntryDraft
{
    /** @var list<DraftLine> */
    private array $lines = [];

    /** @var list<array{0: string, 1: int}> [currency, signed base amount on the exchange account (debit > 0, a loss)] */
    private array $exchangeResults = [];

    private ?Model $actor = null;

    /** @var array<string, mixed>|null */
    private ?array $meta = null;

    private bool $adjusting = false;

    /** @var list<string> */
    private array $restates = [];

    private function __construct(
        public readonly string $sourceType,
        public readonly string $sourceId,
        public readonly string $purpose,
        public readonly CarbonImmutable $date,
        public readonly string $description,
        bool $forHolds = false,
    ) {
        if ($sourceType === '' || $sourceId === '' || $purpose === '') {
            throw new InvalidArgumentException('An entry needs a source type, source id and purpose.');
        }
        if (! $forHolds && Holds::owns($purpose)) {
            throw new InvalidArgumentException("Purpose {$purpose} is reserved for Holds; use Accounting::holds() or another purpose.");
        }
        if (in_array($sourceType, [Poster::REVERSAL_SOURCE, Poster::FISCAL_YEAR_SOURCE, Poster::REVALUATION_SOURCE], true)) {
            throw new InvalidArgumentException("Source type {$sourceType} is reserved for entries the package builds itself.");
        }
        self::fits($sourceType, 100, 'source type');
        self::fits($sourceId, 128, 'source id');
        self::fits($purpose, 64, 'purpose');
        self::utf8($description, 'description');
    }

    /**
     * @param  Model  $source  the saved document that causes this entry (the Payment, not the Invoice it pays)
     * @param  string|BackedEnum  $purpose  which posting of that document this is ('issue', 'cogs',
     *                                      'receive'...); (ledger, source, purpose) is the idempotency key
     * @param  DateTimeInterface|string  $date  the accounting date. Not part of the key or the
     *                                          fingerprint: a recurring event with the same lines
     *                                          needs the occurrence in its source or purpose
     *                                          ('fee-2026-02'), or it replays the first one
     */
    public static function for(Model $source, string|BackedEnum $purpose, DateTimeInterface|string $date, string $description): self
    {
        if (! $source->exists) {
            throw new InvalidArgumentException('Post from a saved source document: its key is the idempotency key.');
        }

        return new self($source->getMorphClass(), (string) $source->getKey(), self::purpose($purpose), self::date($date), $description);
    }

    /**
     * Holds' own drafts, under its reserved purposes: private, so only Holds reaches it (see Holds::draft()).
     *
     * @param  list<string>  $restates  see restatedAccounts()
     */
    private static function forHold(Model $source, string $purpose, DateTimeInterface|string $date, string $description, array $restates = []): self
    {
        if (! $source->exists) {
            throw new InvalidArgumentException('Post from a saved source document: its key is the idempotency key.');
        }

        $draft = new self($source->getMorphClass(), (string) $source->getKey(), $purpose, self::date($date), $description, true);
        $draft->restates = $restates;

        return $draft;
    }

    /** For sources that are not Eloquent models (a webhook event id, a chain tx hash, a batch run). */
    public static function forRef(string $sourceType, string $sourceId, string|BackedEnum $purpose, DateTimeInterface|string $date, string $description): self
    {
        return new self($sourceType, $sourceId, self::purpose($purpose), self::date($date), $description);
    }

    /**
     * The account's balance goes up by $amount.
     *
     * @param  string|Account  $account  code or model
     * @param  int  $amount  positive, minor units of $currency; anything but an int is refused, never cast
     * @param  Model|null  $party  the customer, user or supplier this line belongs to; required on
     *                             accounts with parties "required", refused on "none"
     * @param  string|null  $currency  null = the ledger's base currency
     * @param  int|null  $baseAmount  required for another currency: what $amount is worth in the base
     *                                currency, >= 0, minor units
     * @param  string|null  $memo  per-line text (no personal data)
     */
    public function increase(string|Account $account, mixed $amount, ?Model $party = null, ?string $currency = null, mixed $baseAmount = null, ?string $memo = null): self
    {
        return $this->add(true, $account, $amount, $party, $currency, $baseAmount, $memo);
    }

    /** The account's balance goes down by $amount. Same parameters as increase(). */
    public function decrease(string|Account $account, mixed $amount, ?Model $party = null, ?string $currency = null, mixed $baseAmount = null, ?string $memo = null): self
    {
        return $this->add(false, $account, $amount, $party, $currency, $baseAmount, $memo);
    }

    /**
     * A realized exchange gain in $currency: base amount only, nothing of
     * $currency moves. E.g. a 100 USDT receivable booked at $100 and paid
     * when worth $110: ->exchangeGain('USDT', 1_000).
     */
    public function exchangeGain(string $currency, mixed $baseAmount): self
    {
        $baseAmount = Ints::exact($baseAmount, 'baseAmount');
        self::currency($currency);
        if ($baseAmount <= 0) {
            throw new InvalidArgumentException("exchangeGain() takes a positive base amount (got {$baseAmount}); record a loss with exchangeLoss().");
        }
        $this->exchangeResults[] = [$currency, -$baseAmount];

        return $this;
    }

    /** A realized exchange loss in $currency (see exchangeGain()). */
    public function exchangeLoss(string $currency, mixed $baseAmount): self
    {
        $baseAmount = Ints::exact($baseAmount, 'baseAmount');
        self::currency($currency);
        if ($baseAmount <= 0) {
            throw new InvalidArgumentException("exchangeLoss() takes a positive base amount (got {$baseAmount}); record a gain with exchangeGain().");
        }
        $this->exchangeResults[] = [$currency, $baseAmount];

        return $this;
    }

    /**
     * An adjusting entry: allowed into a soft-closed period (accruals, audit
     * adjustments). A privilege, not a workaround for PeriodClosed: authorize
     * who may do it in your application.
     */
    public function asAdjustingEntry(): self
    {
        $this->adjusting = true;

        return $this;
    }

    public function by(?Model $actor): self
    {
        Actor::assertStorable($actor);
        $this->actor = $actor;

        return $this;
    }

    /** @param  array<string, mixed>  $meta  not part of the fingerprint; no personal data; must encode as JSON */
    public function meta(array $meta): self
    {
        try {
            json_encode($meta, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException("An entry's meta cannot be stored as JSON: {$e->getMessage()}.", 0, $e);
        }
        $this->meta = $meta;

        return $this;
    }

    /** @return list<DraftLine> @internal */
    public function lines(): array
    {
        return $this->lines;
    }

    /** @return list<array{0: string, 1: int}> @internal */
    public function exchangeResults(): array
    {
        return $this->exchangeResults;
    }

    /**
     * Codes of the accounts where this draft only moves a hold's own money
     * out, or back: it must pass there whatever happened to the account or
     * to the amount's value since (archived, revalued past
     * max_line_amount), or the money stays locked. @internal
     *
     * @return list<string>
     */
    public function restatedAccounts(): array
    {
        return $this->restates;
    }

    /**
     * A line for a party as it is stored, not as a model: what a hold gives
     * back goes to the very balance it came from, whatever became of the
     * party's row or morph alias. Private, so only Holds reaches it.
     */
    private function increaseStored(Account $account, int $amount, ?string $partyType, ?string $partyId, string $currency, ?int $baseAmount, string $memo): self
    {
        $this->lines[] = new DraftLine($account->code, true, $amount, $partyType, $partyId, $currency, $baseAmount, $memo, (string) $account->ledger_id);

        return $this;
    }

    public function isAdjustingEntry(): bool
    {
        return $this->adjusting;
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

    /**
     * What makes two postings "the same": direction, account, currency,
     * amount, base amount (foreign lines only), party, the exchange results
     * and whether it is an adjusting entry; order-insensitive. Date,
     * description, memo, meta and the actor are left out, so a retry after
     * midnight, with reworded text or by another worker or user is still a
     * retry (the entry keeps what its first posting recorded).
     *
     * @internal
     */
    public function fingerprint(string $baseCurrency): string
    {
        // JSON-encoded parts: no field value can imitate a separator.
        $parts = array_map(fn (DraftLine $l) => json_encode([
            $l->increase ? '+' : '-', $l->accountCode, $l->currency ?? $baseCurrency, $l->amount,
            ($l->currency ?? $baseCurrency) === $baseCurrency ? null : $l->baseAmount,
            $l->partyType, $l->partyId,
        ], JSON_THROW_ON_ERROR), $this->lines);
        foreach ($this->exchangeResults as [$currency, $base]) {
            $parts[] = json_encode(['x', $currency, $base], JSON_THROW_ON_ERROR);
        }
        sort($parts, SORT_STRING);

        return hash('sha256', json_encode(['v3', $this->adjusting, $parts], JSON_THROW_ON_ERROR));
    }

    private function add(bool $increase, string|Account $account, mixed $amount, ?Model $party, ?string $currency, mixed $baseAmount, ?string $memo): self
    {
        $amount = Ints::exact($amount, 'amount');
        $baseAmount = $baseAmount === null ? null : Ints::exact($baseAmount, 'baseAmount');
        $this->positive($amount, 'amount');
        if ($baseAmount !== null && $baseAmount < 0) {
            throw new InvalidArgumentException("baseAmount is given unsigned; increase()/decrease() give it its direction (got {$baseAmount}).");
        }
        if ($party !== null && ! $party->exists) {
            throw new InvalidArgumentException('A party must be a saved model.');
        }
        if ($party !== null && str_contains($party->getMorphClass(), ':')) {
            // Party balances are keyed "type:id"; a colon in the type would make two parties share a key.
            throw new InvalidArgumentException("A party's morph type cannot contain ':' (got {$party->getMorphClass()}).");
        }
        [$partyType, $partyId] = $party === null ? [null, null] : ModelKey::of($party, 'A party');
        self::utf8($account instanceof Account ? $account->code : $account, 'account code');
        if ($currency !== null) {
            self::currency($currency);
        }
        if ($memo !== null) {
            self::utf8($memo, 'memo');
        }

        $this->lines[] = new DraftLine(
            $account instanceof Account ? $account->code : $account,
            $increase,
            $amount,
            $partyType,
            $partyId,
            $currency,
            $baseAmount,
            $memo,
            $account instanceof Account ? (string) $account->ledger_id : null,
        );

        return $this;
    }

    private function positive(int $amount, string $name): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException("{$name} must be a positive integer in minor units (got {$amount}); increase() and decrease() set the direction.");
        }
    }

    private static function purpose(string|BackedEnum $purpose): string
    {
        return $purpose instanceof BackedEnum ? (string) $purpose->value : $purpose;
    }

    private static function date(DateTimeInterface|string $date): CarbonImmutable
    {
        // The accounting date is a calendar date, not an instant: keep the
        // Y-m-d as written and drop the time.
        return Dates::day($date);
    }

    /** Text that is not UTF-8, or has a NUL byte, can be neither fingerprinted nor stored as written. */
    private static function utf8(string $value, string $what): void
    {
        Text::assertStorable($value, "An entry's {$what}");
    }

    /**
     * A currency code as CurrencyBook::define() accepts it. Checked here, not
     * by the lookup: a case-insensitive collation would match 'usd' to 'USD'
     * while the poster, comparing exactly, books it as another currency.
     */
    private static function currency(string $code): void
    {
        self::utf8($code, 'currency');
        if (! preg_match('/\A[A-Z0-9]{2,10}\z/', $code)) {
            throw new InvalidArgumentException("A currency code is 2-10 upper-case letters or digits (got {$code}).");
        }
    }

    /** Refused here, not as a database error: the column holds at most $max characters. */
    private static function fits(string $value, int $max, string $what): void
    {
        Text::assertStorable($value, "An entry's {$what}", $max);
    }
}
