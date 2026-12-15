<?php

namespace Jd1378\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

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
 * "Withdrawals pending"): a hold is money the business owes someone. Mark
 * `from` never_negative so a hold can never exceed what the user has. On
 * `heldIn` the party is the held document itself, so every hold is a balance
 * of its own: a revaluation re-measures each hold apart, and settle or
 * release takes that balance whole, whatever revaluations it went through.
 * For a foreign-currency hold, `baseAmount` is what the held units carry on
 * `from` (all of its base value when the whole balance is held, else the
 * share under your cost formula), not today's value: place() writes it on
 * both sides. Settle and release share one
 * idempotency key, so a hold ends exactly once: the database refuses the
 * second outcome, even when two requests race. If that outcome is later
 * reversed, the hold is open again and can end once more (reversing a
 * release takes the money back from `from`, so a never_negative `from` must
 * still hold it). A reversed hold cannot end at all, and a hold's placement
 * cannot be reversed while its outcome stands, or while its balance is not
 * what the placement put there (release it instead). Nothing else is
 * posted under a held document on the held account: an outcome is refused
 * unless the hold's balance there is exactly its units. An outcome is
 * dated today, and a placement reversal no earlier than the last row under
 * the document, so the hold never goes below zero on a date in between.
 * A release is not reversed once a standing revaluation re-measured the
 * released money on `from`, nor a revaluation once a hold it re-measured
 * ended at that value (either would leave a value with no units). These
 * rules are checked under a lock on the placement, which settle, release
 * and the reversal of a placement, an outcome or a revaluation that
 * re-measured the hold take, so they cannot interleave. place() on a
 * document whose hold was reversed or has ended is refused, not replayed.
 * The purposes 'hold' and 'hold_end[:n]' belong to Holds: EntryDraft
 * refuses them.
 */
final class Holds
{
    public const PLACE = 'hold';

    public const END = 'hold_end';

    public const HELD = 'held';

    public const ENDED = 'ended';

    public const REVERSED = 'reversed';

    public function __construct(private readonly Poster $poster, private readonly Ledger $ledger)
    {
    }

    public function place(
        Model $source,
        string|Account $from,
        string|Account $heldIn,
        int $amount,
        ?Model $party = null,
        ?string $currency = null,
        ?int $baseAmount = null,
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
        if ($heldAccount->parties === PartyRule::None) {
            throw new InvalidEntry("Account {$heldAccount->code} takes no party, but a hold is kept on its held account under the held document as party.");
        }
        if (mb_strlen((string) $source->getKey()) > 64 || str_contains($source->getMorphClass(), ':')) {
            throw new InvalidEntry("A held document is the party on the held account, so its key has at most 64 characters and its morph type no ':'.");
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
     * hold's carrying value: its whole balance there. For a foreign-currency hold,
     * give $paidBaseAmount: what the units paid carry on $paidFrom under your
     * cost formula. The difference to the hold's carrying value is posted as
     * an exchange gain or loss in the same entry. Left null, the asset leaves
     * at the hold's carrying value, which is right only when the two carry
     * the units at the same value.
     */
    public function settle(Model $source, string|Account $paidFrom, ?string $description = null, ?Model $actor = null, ?int $paidBaseAmount = null): Entry
    {
        $paid = $paidFrom instanceof Account ? $paidFrom : $this->ledger->account($paidFrom);

        return $this->end($source, function (array $line) use ($source, $paid, $description, $actor, $paidBaseAmount) {
            if ($paidBaseAmount !== null && $line['base'] === null && $paidBaseAmount !== $line['amount']) {
                throw new InvalidEntry('A hold in the base currency is paid at its amount; it takes no other paidBaseAmount.');
            }
            $paidBase = $line['base'] === null ? null : ($paidBaseAmount ?? $line['base']);
            $draft = $this->draft($source, $this->endPurpose($source), $description ?? 'Hold settled', $actor)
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
        return $this->end($source, fn (array $line) => $this->draft($source, $this->endPurpose($source), $description ?? 'Hold released', $actor)
            ->decrease($line['heldIn'], $line['amount'], $line['held'], $line['currency'], $line['base'], 'Released')
            ->increase($line['from'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Released'));
    }

    /** HELD, ENDED (settled or released), REVERSED (the hold itself was reversed), or null when none was placed. */
    public function status(Model $source): ?string
    {
        $hold = $this->entry($source, self::PLACE);
        if ($hold === null) {
            return null;
        }
        if ($hold->reversal()->exists()) {
            return self::REVERSED;
        }

        return $this->ends($source)->contains(fn (Entry $e) => ! $e->reversal()->exists()) ? self::ENDED : self::HELD;
    }

    /**
     * A draft under a reserved purpose, dated today in the ledger's timezone.
     * EntryDraft::forHold() is private, so no application draft can pass for
     * a placement or an outcome; this closure runs in EntryDraft's scope.
     */
    private function draft(Model $source, string $purpose, string $description, ?Model $actor): EntryDraft
    {
        $forHold = \Closure::bind(fn (...$args) => EntryDraft::forHold(...$args), null, EntryDraft::class);

        return $forHold($source, $purpose, $this->ledger->today(), $description)->by($actor);
    }

    /** Whether $purpose is one Holds owns: application drafts may not use it. */
    public static function owns(string $purpose): bool
    {
        return $purpose === self::PLACE || self::isOutcome($purpose);
    }

    /** A settle or release: 'hold_end' or 'hold_end:n'. @internal */
    public static function isOutcome(string $purpose): bool
    {
        return $purpose === self::END || str_starts_with($purpose, self::END.':');
    }

    /** Lock the placement an outcome belongs to, as settle() and release() do. @internal */
    public static function lockPlacement(Entry $outcome): void
    {
        Entry::query()
            ->where('ledger_id', $outcome->ledger_id)
            ->where('source_type', $outcome->source_type)
            ->where('source_id', $outcome->source_id)
            ->where('purpose', self::PLACE)
            ->lockForUpdate()
            ->first();
    }

    /** The settle or release of this placement that is not reversed, if any. @internal */
    public static function standingOutcome(Entry $placement): ?Entry
    {
        return self::outcomes($placement->ledger_id, $placement->source_type, $placement->source_id)
            ->first(fn (Entry $e) => ! $e->reversal()->exists());
    }

    /**
     * Refuse a reversal of $placement dated $day unless it leaves the hold's
     * balance on the held account at zero on every date from $day: no outcome
     * stands, the balance is still exactly what the placement put there (a
     * mirror of it would otherwise leave a base value with no units behind)
     * and no row under the document is dated after $day. @internal
     */
    public static function assertPlacementReversible(Entry $placement, string $day): void
    {
        if (self::standingOutcome($placement) !== null) {
            throw new CannotReverse('This hold was settled or released; reverse that outcome before the hold.');
        }
        $t = $placement->transfers()->first();
        if ($t === null) {
            return;
        }
        $heldIn = Account::query()->findOrFail($t->credit_account_id);
        $party = [$t->credit_party_type, $t->credit_party_id];
        [$units, $base] = self::heldBalance($heldIn, $t->currency, $party);
        if ($units !== $t->amount || $base !== $t->base_amount) {
            throw new CannotReverse("This hold's balance on account {$heldIn->code} is no longer what its placement put there (a revaluation re-measured it, or something else was posted under the held document); release the hold instead of reversing it.");
        }
        if (($last = self::lastDay($heldIn, $t->currency, $party)) > $day) {
            throw new CannotReverse("Rows under this hold's document are dated up to {$last}; date the reversal of its placement on or after that day.");
        }
    }

    /** The latest date of a row under the placement's document on its held account. @internal */
    public static function lastDayOf(Entry $placement): ?string
    {
        $t = $placement->transfers()->first();

        return $t === null ? null : self::lastDay(Account::query()->findOrFail($t->credit_account_id), $t->currency, [$t->credit_party_type, $t->credit_party_id]);
    }

    /**
     * Refuse reversing a release dated $day when a revaluation written after
     * it re-measured the released units on `from` and still stands on $day
     * or later: the mirror takes the units out of the user's balance at the
     * release's value and would leave the re-measurement there with no
     * units. Place a new hold instead. @internal
     */
    public static function assertOutcomeReversible(Entry $outcome, string $day): void
    {
        $placement = Entry::query()
            ->where('ledger_id', $outcome->ledger_id)
            ->where('source_type', $outcome->source_type)
            ->where('source_id', $outcome->source_id)
            ->where('purpose', self::PLACE)
            ->first();
        $t = $placement?->transfers()->first();
        if ($t === null) {
            return;
        }
        $released = $outcome->transfers()
            ->where('credit_account_id', $t->debit_account_id)
            ->where('credit_party_type', $t->debit_party_type)
            ->where('credit_party_id', $t->debit_party_id)
            ->where('currency', $t->currency)
            ->exists();
        if (! $released) {
            return; // a settle: nothing went back to `from`
        }
        $revaluation = Poster::revaluationStandingAfter($outcome->ledger_id, $outcome->entry_date->toDateString(), $outcome, $day,
            fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('accounting_transfer_sides as s')
                ->whereColumn('s.entry_id', 'accounting_entries.id')
                ->where('s.account_id', $t->debit_account_id)
                ->where('s.currency', $t->currency)
                ->where('s.party_type', $t->debit_party_type)
                ->where('s.party_id', $t->debit_party_id)));
        if ($revaluation !== null) {
            throw new CannotReverse("The revaluation of {$revaluation->entry_date->toDateString()} re-measured the released money on the user's balance; reversing the release would leave that difference there with no units. Place a new hold instead.");
        }
    }

    /**
     * Refuse reversing $revaluation when that would leave a hold it
     * re-measured with no units but a base value: the hold ended after the
     * run and its outcome took the re-measurement out with it. Locks those
     * placements first, as settle() and release() do. @internal
     */
    public static function assertRevaluationReversible(Entry $revaluation): void
    {
        $touched = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_entries as e', fn ($j) => $j->on('e.ledger_id', '=', 's.ledger_id')
                ->on('e.source_type', '=', 's.party_type')->on('e.source_id', '=', 's.party_id'))
            ->join('accounting_transfers as t', fn ($j) => $j->on('t.entry_id', '=', 'e.id')
                ->on('t.credit_account_id', '=', 's.account_id')->on('t.currency', '=', 's.currency'))
            ->where('s.entry_id', $revaluation->getKey())
            ->where('e.purpose', self::PLACE)
            ->groupBy('e.id', 's.account_id', 's.currency', 's.party_type', 's.party_id')
            ->orderBy('e.id')
            ->selectRaw('e.id as placement_id, s.account_id as account_id, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.base_amount) as base_amount')
            ->get();
        if ($touched->isEmpty()) {
            return;
        }
        Entry::query()->whereKey($touched->pluck('placement_id')->all())->orderBy('id')->lockForUpdate()->get();
        // The balances below must include outcomes that committed while this
        // waited for the locks.
        AccountingDb::assertReadCommitted('Reversing a revaluation');
        foreach ($touched as $r) {
            $heldIn = Account::query()->findOrFail($r->account_id);
            [$units, $base] = self::heldBalance($heldIn, (string) $r->currency, [$r->party_type, $r->party_id]);
            if ($units === 0 && $base !== $heldIn->natural(Ints::fromDb($r->base_amount))) {
                throw new CannotReverse("A hold this revaluation re-measured on account {$heldIn->code} has ended since, at the re-measured value; reversing the run would leave that difference there with no units. Run a new revaluation instead.");
            }
        }
    }

    /**
     * 'hold_end' for the first outcome; after an outcome was reversed,
     * 'hold_end:2', ':3'... Two racing outcomes compute the same purpose, so
     * the idempotency key still lets only one of them through.
     */
    private function endPurpose(Model $source): string
    {
        $ends = $this->ends($source);
        $open = $ends->first(fn (Entry $e) => ! $e->reversal()->exists());
        if ($open !== null) {
            return $open->purpose; // a retry of the outcome that stands
        }

        return $ends->isEmpty() ? self::END : self::END.':'.($ends->count() + 1);
    }

    /** @return \Illuminate\Support\Collection<int, Entry> */
    private function ends(Model $source)
    {
        return self::outcomes($this->ledger->getKey(), $source->getMorphClass(), (string) $source->getKey());
    }

    /** @return \Illuminate\Support\Collection<int, Entry> */
    private static function outcomes(string $ledgerId, string $sourceType, string $sourceId)
    {
        return Entry::query()
            ->where('ledger_id', $ledgerId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->filter(fn (Entry $e) => self::isOutcome($e->purpose))
            ->values();
    }

    /** @param  callable(array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model, held: Model}): EntryDraft  $draft */
    private function end(Model $source, callable $draft): Entry
    {
        // Lock order as in posting: the ledger (shared), then the placement,
        // which a reversal of the placement locks too.
        return AccountingDb::connection()->transaction(function () use ($source, $draft) {
            Ledger::query()->whereKey($this->ledger->getKey())->sharedLock()->firstOrFail();
            try {
                return $this->poster->post($this->ledger, $draft($this->held($source)));
            } catch (IdempotencyConflict $e) {
                throw new InvalidEntry('This hold already ended with another outcome; a hold ends exactly once.', 0, $e);
            }
        });
    }

    /** @return array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model, held: Model} */
    private function held(Model $source): array
    {
        $hold = Entry::query()
            ->where('ledger_id', $this->ledger->getKey())
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', (string) $source->getKey())
            ->where('purpose', self::PLACE)
            ->lockForUpdate()
            ->first() ?? throw new InvalidEntry('No hold was placed for this document.');
        // The reversal check must see a reversal that committed while this
        // waited for the lock: a stale snapshot would not.
        AccountingDb::assertReadCommitted('Ending a hold');
        if ($hold->reversal()->exists()) {
            throw new InvalidEntry('This hold was reversed; there is nothing held to settle or release.');
        }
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
            $class = Relation::getMorphedModel($t->debit_party_type) ?? $t->debit_party_type;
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
     * there (a retry of the standing outcome: the value that outcome used).
     * The outcome is dated today, so a row under the document dated later
     * (a reversal of an earlier outcome dated ahead) must come first: until
     * then the units are not back.
     *
     * @param  array{0: string, 1: string}  $party
     */
    private function heldCarrying(Entry $hold, Account $heldIn, string $currency, array $party, int $units): int
    {
        if ($outcome = self::standingOutcome($hold)) {
            return Ints::sum($outcome->transfers()->where('debit_account_id', $heldIn->getKey())->pluck('base_amount')->map(fn ($b) => Ints::fromDb($b)));
        }
        [$heldUnits, $base] = self::heldBalance($heldIn, $currency, $party);
        if ($heldUnits !== $units) {
            throw new InvalidEntry("The hold's balance on account {$heldIn->code} is {$heldUnits} units, not the {$units} it holds: something other than Holds posted under the held document.");
        }
        if (($last = self::lastDay($heldIn, $currency, $party)) > ($today = $this->ledger->today()->toDateString())) {
            throw new InvalidEntry("Rows under the held document are dated up to {$last}, after today ({$today}); the hold ends on or after that day.");
        }

        return $base;
    }

    /**
     * Units and base value of a hold's balance on the held account, over all
     * dates: everything under the held document, in natural sign.
     *
     * @param  array{0: ?string, 1: ?string}  $party
     * @return array{0: int, 1: int}
     */
    private static function heldBalance(Account $heldIn, string $currency, array $party): array
    {
        $sum = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->where('s.account_id', $heldIn->getKey())
            ->where('s.currency', $currency)
            ->where('s.party_type', $party[0])
            ->where('s.party_id', $party[1])
            ->selectRaw('sum(s.amount) as amount, sum(s.base_amount) as base_amount')
            ->first();

        return [$heldIn->natural(Ints::fromDb($sum->amount ?? 0)), $heldIn->natural(Ints::fromDb($sum->base_amount ?? 0))];
    }

    /** @param  array{0: ?string, 1: ?string}  $party */
    private static function lastDay(Account $heldIn, string $currency, array $party): ?string
    {
        $day = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->where('s.account_id', $heldIn->getKey())
            ->where('s.currency', $currency)
            ->where('s.party_type', $party[0])
            ->where('s.party_id', $party[1])
            ->max('s.entry_date');

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    private function entry(Model $source, string $purpose): ?Entry
    {
        return Entry::query()
            ->where('ledger_id', $this->ledger->getKey())
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', (string) $source->getKey())
            ->where('purpose', $purpose)
            ->first();
    }
}
