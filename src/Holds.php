<?php

namespace Jd1378\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;
use Jd1378\Accounting\Support\Text;

/**
 * Holds: set money aside before it leaves (a withdrawal request), then either
 * send it (settle) or give it back (release). Three ordinary entries; nothing
 * is pending outside the books.
 *
 *   $holds->place($withdrawal, from: '2150', heldIn: '2160', amount: 100_000000,
 *       party: $user, currency: 'USDT', baseAmount: 10_000);
 *   $holds->settle($withdrawal, paidFrom: '1150', paidBaseAmount: 9_500);   // the USDT left the hot wallet, at its carrying value
 *   // or
 *   $holds->release($withdrawal);                    // cancelled: back to the user
 *
 * `from` and `heldIn` are two liability accounts (e.g. "User balances" and
 * "Withdrawals pending"): a hold is money the business owes someone. `from`
 * must be never_negative, so a hold can never exceed what the user has. On
 * `heldIn` the party is the held document itself, so every hold is a balance
 * of its own: a revaluation re-measures each hold apart, and settle or
 * release takes that balance whole, whatever revaluations it went through.
 * Do not mark `heldIn` never_negative: outcomes are exact anyway, and every
 * hold would leave a lock row behind. Every hold entry is dated today in the
 * ledger's timezone.
 * For a foreign-currency hold, `baseAmount` is what the held units carry on
 * `from` (all of its base value when the whole balance is held, else the
 * share under your cost formula), not today's value: place() writes it on
 * both sides. Settle and release share one idempotency key, so a hold ends
 * exactly once: the database refuses the second outcome, even when two
 * requests race, and a retry of the same outcome returns it. Nothing else
 * is posted under a held document on the held account: an outcome is
 * refused unless the hold's balance there is exactly its units, with
 * nothing in another currency.
 *
 * A hold's entries are never reversed: a reversal would reopen or undo a
 * hold whose value revaluations and dates have moved on since. Cancel with
 * release(). A payout that failed after settle() is an event of its own:
 * post it as an ordinary entry (the units back into the paying account and
 * back onto the user's balance), and place a new hold on a new document to
 * try again. The purposes 'hold' and 'hold_end' belong to Holds: EntryDraft
 * refuses them.
 */
final class Holds
{
    public const PLACE = 'hold';

    public const END = 'hold_end';

    public const HELD = 'held';

    public const ENDED = 'ended';

    public function __construct(private readonly Poster $poster, private readonly Ledger $ledger)
    {
    }

    public function place(
        Model $source,
        string|Account $from,
        string|Account $heldIn,
        int|float $amount,
        ?Model $party = null,
        ?string $currency = null,
        int|float|null $baseAmount = null,
        ?string $description = null,
        ?Model $actor = null,
    ): Entry {
        $fromAccount = $from instanceof Account ? $from : $this->ledger->account($from);
        $heldAccount = $heldIn instanceof Account ? $heldIn : $this->ledger->account($heldIn);
        if ($fromAccount->ledger_id !== $this->ledger->getKey() || $heldAccount->ledger_id !== $this->ledger->getKey()) {
            throw new InvalidEntry('A hold moves money between accounts of its own ledger.');
        }
        if ($fromAccount->type !== AccountType::Liability || $heldAccount->type !== AccountType::Liability
            || $fromAccount->contra || $heldAccount->contra) {
            throw new InvalidEntry('A hold moves money owed to someone between two liability accounts.');
        }
        if (! $fromAccount->never_negative) {
            throw new InvalidEntry("Account {$fromAccount->code} is not never_negative, so a hold could exceed what the user has; mark it never_negative.");
        }
        if ($heldAccount->parties === PartyRule::None) {
            throw new InvalidEntry("Account {$heldAccount->code} takes no party, but a hold is kept on its held account under the held document as party.");
        }
        if (mb_strlen((string) $source->getKey()) > 64 || str_contains($source->getMorphClass(), ':')) {
            throw new InvalidEntry("A held document is the party on the held account, so its key has at most 64 characters and its morph type no ':'.");
        }
        if ($party !== null && self::modelOf($party->getMorphClass()) === null) {
            throw new InvalidEntry("Party type {$party->getMorphClass()} names no model, so the hold could never be ended: add it to the morph map.");
        }

        $placed = $this->poster->post($this->ledger, $this->draft($source, self::PLACE, $description ?? 'Hold placed', $actor)
            ->decrease($fromAccount, $amount, $party, $currency, $baseAmount, 'Held')
            ->increase($heldAccount, $amount, $source, $currency, $baseAmount, 'Held'));
        // A replay must not report money as held when it no longer is: the
        // key stays taken, so a document holds money at most once.
        if (! $placed->wasRecentlyCreated && ($status = $this->status($source)) !== self::HELD) {
            throw new InvalidEntry("The hold of this document was already placed and is {$status}; a document holds money once.");
        }

        return $placed;
    }

    /**
     * The held money left the business: it comes out of the held account and
     * out of $paidFrom (e.g. the hot wallet). The held account leaves at the
     * hold's carrying value: its whole balance there. A foreign-currency hold
     * needs $paidBaseAmount: what the units paid carry on $paidFrom under your
     * cost formula (its own carrying value, which a hold entry, never
     * reversed, could not correct later). The difference to the hold's
     * carrying value is posted as an exchange gain or loss in the same entry.
     * Keep it with the document: a retry must pass the same value.
     */
    public function settle(Model $source, string|Account $paidFrom, ?string $description = null, ?Model $actor = null, int|float|null $paidBaseAmount = null): Entry
    {
        $paidBaseAmount = $paidBaseAmount === null ? null : Ints::exact($paidBaseAmount, 'paidBaseAmount');
        $paid = $paidFrom instanceof Account ? $paidFrom : $this->ledger->account($paidFrom);

        return $this->end($source, function (array $line) use ($source, $paid, $description, $actor, $paidBaseAmount) {
            if ($paidBaseAmount !== null && $line['base'] === null && $paidBaseAmount !== $line['amount']) {
                throw new InvalidEntry('A hold in the base currency is paid at its amount; it takes no other paidBaseAmount.');
            }
            if ($paidBaseAmount === null && $line['base'] !== null) {
                throw new InvalidEntry("A {$line['currency']} hold is settled with paidBaseAmount: what the units paid carry on account {$paid->code}.");
            }
            $paidBase = $line['base'] === null ? null : $paidBaseAmount;
            $draft = $this->draft($source, self::END, $description ?? 'Hold settled', $actor, [$line['heldIn']->code])
                ->decrease($line['heldIn'], $line['amount'], $line['held'], $line['currency'], $line['base'], 'Settled')
                ->decrease($paid, $line['amount'], null, $line['currency'], $paidBase, 'Settled');
            // The liability is relieved at more than the asset carried: a gain.
            $result = $paidBase === null ? 0 : $line['base'] - $paidBase;

            return match (true) {
                $result > 0 => $draft->exchangeGain($line['currency'], $result),
                $result < 0 => $draft->exchangeLoss($line['currency'], -$result),
                default => $draft,
            };
        });
    }

    /** The hold is cancelled: the money goes back where it came from, at the hold's carrying value. */
    public function release(Model $source, ?string $description = null, ?Model $actor = null): Entry
    {
        return $this->end($source, fn (array $line) => $this->draft($source, self::END, $description ?? 'Hold released', $actor, [$line['heldIn']->code, $line['from']->code])
            ->decrease($line['heldIn'], $line['amount'], $line['held'], $line['currency'], $line['base'], 'Released')
            ->increase($line['from'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Released'));
    }

    /** HELD, ENDED (settled or released), or null when none was placed. */
    public function status(Model $source): ?string
    {
        if ($this->entry($source, self::PLACE) === null) {
            return null;
        }

        return $this->entry($source, self::END) === null ? self::HELD : self::ENDED;
    }

    /**
     * A draft under a reserved purpose, dated today in the ledger's timezone.
     * EntryDraft::forHold() is private, so no application draft can pass for
     * a placement or an outcome; this closure runs in EntryDraft's scope.
     *
     * @param  list<string>  $restates  see EntryDraft::restatedAccounts()
     */
    private function draft(Model $source, string $purpose, string $description, ?Model $actor, array $restates = []): EntryDraft
    {
        $forHold = \Closure::bind(fn (...$args) => EntryDraft::forHold(...$args), null, EntryDraft::class);

        return $forHold($source, $purpose, $this->ledger->today(), $description, $restates)->by($actor);
    }

    /** Whether $purpose is one Holds owns: application drafts may not use it. */
    public static function owns(string $purpose): bool
    {
        return $purpose === self::PLACE || $purpose === self::END;
    }

    /** @param  callable(array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model, held: Model}): EntryDraft  $draft */
    private function end(Model $source, callable $draft): Entry
    {
        // Lock order as in posting: the ledger (shared), then the placement.
        return AccountingDb::connection()->transaction(function () use ($source, $draft) {
            $this->ledger->lockedRow();
            try {
                return $this->poster->post($this->ledger, $draft($this->held($source)));
            } catch (IdempotencyConflict $e) {
                $ended = $this->entry($source, self::END)?->description ?? '';
                throw new InvalidEntry("This hold already ended ({$ended}) with another outcome or other amounts; a hold ends exactly once, "
                    .'and a retry passes the values of the first call (keep paidBaseAmount with the document).', 0, $e);
            }
        });
    }

    /** @return array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model, held: Model} */
    private function held(Model $source): array
    {
        Text::assertStorable((string) $source->getKey(), "A held document's key");
        $hold = Entry::query()
            ->where('ledger_id', $this->ledger->getKey())
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', (string) $source->getKey())
            ->where('purpose', self::PLACE)
            ->lockForUpdate()
            ->first() ?? throw new InvalidEntry('No hold was placed for this document.');
        // The balance below must include rows that committed while this
        // waited for the lock: a stale snapshot would not.
        AccountingDb::assertReadCommitted('Ending a hold');
        $transfers = $hold->transfers()->get();
        if ($transfers->count() !== 1) {
            throw new InvalidEntry("Entry {$hold->getKey()} was not placed by Holds::place(): a placement is one transfer.");
        }
        $t = $transfers->first();
        // Liabilities: placing the hold debited `from` and credited `heldIn`.
        $from = Account::query()->findOrFail($t->debit_account_id);
        $heldIn = Account::query()->findOrFail($t->credit_account_id);
        if ($t->credit_party_type !== $source->getMorphClass() || $t->credit_party_id !== (string) $source->getKey()) {
            throw new InvalidEntry("Entry {$hold->getKey()} was not placed by Holds::place(): the held side names the document as party.");
        }
        $party = null;
        if ($t->debit_party_id !== null) {
            $class = self::modelOf($t->debit_party_type)
                ?? throw new InvalidEntry("The hold's party type {$t->debit_party_type} names no model: restore its morph map alias to end the hold.");
            // Only its type and key are used, so the row is not loaded: a
            // deleted or scoped-out party still ends its hold.
            $party = (new $class)->newFromBuilder([(new $class)->getKeyName() => $t->debit_party_id]);
        }
        $base = $this->heldCarrying($hold, $heldIn, $t->currency, [$t->credit_party_type, $t->credit_party_id], $t->amount);
        if ($t->currency === $this->ledger->base_currency) {
            $base = null;
        }

        return ['from' => $from, 'heldIn' => $heldIn, 'amount' => $t->amount, 'base' => $base, 'currency' => $t->currency, 'party' => $party, 'held' => $source];
    }

    /**
     * What the held units carry on the held account: the hold's whole balance
     * there (a retry of the outcome: the value that outcome used).
     *
     * @param  array{0: string, 1: string}  $party
     */
    private function heldCarrying(Entry $hold, Account $heldIn, string $currency, array $party, int $units): int
    {
        $outcome = Entry::query()->where('ledger_id', $hold->ledger_id)->where('source_type', $hold->source_type)
            ->where('source_id', $hold->source_id)->where('purpose', self::END)->first();
        if ($outcome !== null) {
            return Ints::sum($outcome->transfers()->where('debit_account_id', $heldIn->getKey())->pluck('base_amount')->map(fn ($b) => Ints::fromDb($b)));
        }
        $balances = self::heldBalances($heldIn, $party);
        [$heldUnits, $base] = $balances[$currency] ?? [0, 0];
        if ($heldUnits !== $units) {
            throw new InvalidEntry("The hold's balance on account {$heldIn->code} is {$heldUnits} units, not the {$units} it holds: something other than Holds posted under the held document.");
        }
        unset($balances[$currency]);
        foreach ($balances as $other => [$otherUnits, $otherBase]) {
            if ($otherUnits !== 0 || $otherBase !== 0) {
                throw new InvalidEntry("The hold's document also has {$otherUnits} {$other} (base {$otherBase}) on account {$heldIn->code}: something other than Holds posted under the held document.");
            }
        }

        return $base;
    }

    /**
     * Units and base value under a held document on the held account, per
     * currency, over all dates, in natural sign.
     *
     * @param  array{0: ?string, 1: ?string}  $party
     * @return array<string, array{0: int, 1: int}>
     */
    private static function heldBalances(Account $heldIn, array $party): array
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->where('s.account_id', $heldIn->getKey())
            ->where('s.party_type', $party[0])
            ->where('s.party_id', $party[1])
            ->groupBy('s.currency')
            ->selectRaw('s.currency as currency, sum(s.amount) as amount, sum(s.base_amount) as base_amount')
            ->get();
        $balances = [];
        foreach ($rows as $r) {
            $balances[(string) $r->currency] = [$heldIn->natural(Ints::fromDb($r->amount ?? 0)), $heldIn->natural(Ints::fromDb($r->base_amount ?? 0))];
        }

        return $balances;
    }

    /** @return class-string<Model>|null the model a stored morph type stands for */
    private static function modelOf(string $morphType): ?string
    {
        $class = Relation::getMorphedModel($morphType) ?? $morphType;

        return is_subclass_of($class, Model::class) ? $class : null;
    }

    /** From the primary: on a lagging replica a hold just placed would not exist. */
    private function entry(Model $source, string $purpose): ?Entry
    {
        Text::assertStorable((string) $source->getKey(), "A held document's key");

        return Entry::query()->useWritePdo()
            ->where('ledger_id', $this->ledger->getKey())
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', (string) $source->getKey())
            ->where('purpose', $purpose)
            ->first();
    }
}
