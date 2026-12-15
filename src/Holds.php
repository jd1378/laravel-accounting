<?php

namespace Jd1378\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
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
 * `from` never_negative so a hold can never exceed what the user has. For a
 * foreign-currency hold, `baseAmount` is what the held units carry on `from`
 * (all of its base value when the whole balance is held, else the share
 * under your cost formula), not today's value: place() writes it on both
 * sides. Settle and release share one
 * idempotency key, so a hold ends exactly once: the database refuses the
 * second outcome, even when two requests race. If that outcome is later
 * reversed, the hold is open again and can end once more (reversing a
 * release takes the money back from `from`, so a never_negative `from` must
 * still hold it). A reversed hold cannot end at all, and a hold's placement
 * cannot be reversed while its outcome stands, or once a standing
 * revaluation re-measured it (release it instead). These rules are checked under
 * a lock on the placement, which settle, release and every reversal of a
 * placement or outcome take, so they cannot interleave. place() on a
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

    public function __construct(private readonly Poster $poster, private readonly Balances $balances, private readonly Ledger $ledger)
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

        $placed = $this->poster->post($this->ledger, $this->draft($source, self::PLACE, $description ?? 'Hold placed', $actor)
            ->decrease($fromAccount, $amount, $party, $currency, $baseAmount, 'Held')
            ->increase($heldAccount, $amount, $party, $currency, $baseAmount, 'Held'));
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
     * hold's carrying value (see heldCarrying()). For a foreign-currency hold,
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
                ->decrease($line['heldIn'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Settled')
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
            ->decrease($line['heldIn'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Released')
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
     * Whether a revaluation that stands re-measured this placement's hold. A
     * reversal of the placement would then take the units out at their
     * historical value and leave the re-measurement on the held account with
     * no units behind it: release the hold instead. @internal
     */
    public static function revalued(Entry $placement, Ledger $ledger): bool
    {
        $t = $placement->transfers()->first();
        if ($t === null || $t->currency === $ledger->base_currency || ! Account::query()->whereKey($t->credit_account_id)->value('revaluable')) {
            return false;
        }

        return self::lastRevaluationOf($placement, $ledger->today()->toDateString()) !== null;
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

    /** @param  callable(array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model}): EntryDraft  $draft */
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

    /** @return array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model} */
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
        $party = null;
        if ($t->credit_party_id !== null) {
            $class = Relation::getMorphedModel($t->credit_party_type) ?? $t->credit_party_type;
            // Only its type and key are used, so the row is not loaded: a
            // deleted or scoped-out party still ends its hold.
            $party = (new $class)->newFromBuilder([(new $class)->getKeyName() => $t->credit_party_id]);
        }
        $base = $t->currency === $this->ledger->base_currency ? null
            : $this->heldCarrying($hold, $heldIn, $t->currency, [$t->credit_party_type, $t->credit_party_id], $t->amount, $t->base_amount);

        return ['from' => $from, 'heldIn' => $heldIn, 'amount' => $t->amount, 'base' => $base, 'currency' => $t->currency, 'party' => $party];
    }

    /**
     * What the held units carry on the held account now, so an outcome
     * relieves them without leaving a base value with no units behind (and
     * without booking a revaluation already in the books as a realized
     * result):
     *   - a retry of the standing outcome: the value that outcome used;
     *   - the hold is the whole (account, currency, party) balance: all of it;
     *   - a revaluation run that stands today re-measured that balance with
     *     the hold in it: the hold's share of the balance as the latest such
     *     run left it (every unit then carried the closing rate);
     *   - otherwise: the base amount the placement recorded.
     *
     * @param  array{0: ?string, 1: ?string}  $party
     */
    private function heldCarrying(Entry $hold, Account $heldIn, string $currency, array $party, int $units, int $placedBase): int
    {
        if ($outcome = self::standingOutcome($hold)) {
            return Ints::sum($outcome->transfers()->where('debit_account_id', $heldIn->getKey())->pluck('base_amount')->map(fn ($b) => Ints::fromDb($b)));
        }
        $today = $this->ledger->today()->toDateString();
        [$nowUnits, $nowBase] = $this->balances->unitsAndBase($heldIn, $today, $party, $currency);
        if ($nowUnits === $units) {
            return $nowBase;
        }
        $revaluation = $heldIn->revaluable ? self::lastRevaluationOf($hold, $today) : null;
        if ($revaluation === null) {
            return $placedBase;
        }
        // The balance as that run left it: rows dated after it, or written
        // after it (a larger id) whatever their date, were not re-measured.
        $day = $revaluation->entry_date->toDateString();
        [$thenUnits, $thenBase] = $this->balances->unitsAndBase($heldIn, $day, $party, $currency);
        $later = $this->onBalance($heldIn, $currency, $party)
            ->where('s.entry_date', '<=', $day)
            ->where('s.entry_id', '>', $revaluation->getKey())
            ->selectRaw('sum(s.amount) as amount, sum(s.base_amount) as base_amount')
            ->first();
        $thenUnits = Ints::add($thenUnits, Ints::neg($heldIn->natural(Ints::fromDb($later->amount ?? 0))));
        $thenBase = Ints::add($thenBase, Ints::neg($heldIn->natural(Ints::fromDb($later->base_amount ?? 0))));
        if ($thenUnits < $units || $thenBase < 0) {
            return $placedBase;
        }

        return Allocation::split($thenBase, ['hold' => $units, 'rest' => $thenUnits - $units])['hold'];
    }

    /**
     * The latest revaluation run that re-measured the hold and still stands
     * on $today: one that saw the placement (dated on or after it and
     * written after it) and no outcome of it (an outcome it saw was not yet
     * reversed as of the run). A run measures every revaluable balance,
     * whether or not it posted a row on this one. A reversal mirrors its
     * rows, kind included, but leaves the balance at mixed historical values,
     * so it never counts. A revaluable held account is the caller's to check.
     * @internal
     */
    public static function lastRevaluationOf(Entry $hold, string $today): ?Entry
    {
        $outcomes = self::outcomes($hold->ledger_id, $hold->source_type, $hold->source_id)->load('reversal');

        return Entry::query()
            ->where('ledger_id', $hold->ledger_id)
            ->where('source_type', Poster::REVALUATION_SOURCE)
            ->where('id', '>', $hold->getKey())
            ->whereBetween('entry_date', [$hold->entry_date->toDateString(), $today])
            ->with('reversal')
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->get()
            ->first(function (Entry $run) use ($outcomes, $today) {
                if ($run->reversal !== null && $run->reversal->entry_date->toDateString() <= $today) {
                    return false;
                }
                $seen = fn (?Entry $e) => $e !== null && strcmp($e->getKey(), $run->getKey()) < 0
                    && $e->entry_date->toDateString() <= $run->entry_date->toDateString();

                return ! $outcomes->contains(fn (Entry $o) => $seen($o) && ! $seen($o->reversal));
            });
    }

    /** @param  array{0: ?string, 1: ?string}  $party */
    private function onBalance(Account $heldIn, string $currency, array $party): \Illuminate\Database\Query\Builder
    {
        [$partyType, $partyId] = $party;

        return AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->where('s.account_id', $heldIn->getKey())
            ->where('s.currency', $currency)
            ->when($partyId === null, fn ($q) => $q->whereNull('s.party_id'), fn ($q) => $q->where('s.party_type', $partyType)->where('s.party_id', $partyId));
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
