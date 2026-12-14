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

/**
 * Holds: set money aside before it leaves (a withdrawal request), then either
 * send it (settle) or give it back (release). Three ordinary entries; nothing
 * is pending outside the books.
 *
 *   $holds->place($withdrawal, from: '2150', heldIn: '2160', amount: 100_000000,
 *       party: $user, currency: 'USDT', baseAmount: 10_000);
 *   $holds->settle($withdrawal, paidFrom: '1150');   // the USDT left the hot wallet
 *   // or
 *   $holds->release($withdrawal);                    // cancelled: back to the user
 *
 * `from` and `heldIn` are two liability accounts (e.g. "User balances" and
 * "Withdrawals pending"): a hold is money the business owes someone. Mark
 * `from` never_negative so a hold can never exceed what the user has. Settle and release share one
 * idempotency key, so a hold ends exactly once: the database refuses the
 * second outcome, even when two requests race.
 */
final class Holds
{
    public const PLACE = 'hold';

    public const END = 'hold_end';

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
    ): Entry {
        $fromAccount = $from instanceof Account ? $from : $this->ledger->account($from);
        $heldAccount = $heldIn instanceof Account ? $heldIn : $this->ledger->account($heldIn);
        if ($fromAccount->type !== AccountType::Liability || $heldAccount->type !== AccountType::Liability
            || $fromAccount->contra || $heldAccount->contra) {
            throw new InvalidEntry('A hold moves money owed to someone between two liability accounts.');
        }

        return $this->poster->post($this->ledger, EntryDraft::for($source, self::PLACE, $this->ledger->today(), $description ?? 'Hold placed')
            ->decrease($fromAccount, $amount, $party, $currency, $baseAmount, 'Held')
            ->increase($heldAccount, $amount, $party, $currency, $baseAmount, 'Held'));
    }

    /** The held money left the business: it comes out of the held account and out of $paidFrom (e.g. the hot wallet). */
    public function settle(Model $source, string|Account $paidFrom, ?string $description = null): Entry
    {
        [$hold, $line] = $this->held($source);
        $paid = $paidFrom instanceof Account ? $paidFrom : $this->ledger->account($paidFrom);

        return $this->end($source, EntryDraft::for($source, self::END, $this->ledger->today(), $description ?? 'Hold settled')
            ->decrease($line['heldIn'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Settled')
            ->decrease($paid, $line['amount'], null, $line['currency'], $line['base'], 'Settled'), 'released');
    }

    /** The hold is cancelled: the money goes back where it came from. */
    public function release(Model $source, ?string $description = null): Entry
    {
        [, $line] = $this->held($source);

        return $this->end($source, EntryDraft::for($source, self::END, $this->ledger->today(), $description ?? 'Hold released')
            ->decrease($line['heldIn'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Released')
            ->increase($line['from'], $line['amount'], $line['party'], $line['currency'], $line['base'], 'Released'), 'settled');
    }

    /** 'held', 'ended' (settled or released) or null when no hold was placed. */
    public function status(Model $source): ?string
    {
        if ($this->entry($source, self::END) !== null) {
            return 'ended';
        }

        return $this->entry($source, self::PLACE) === null ? null : 'held';
    }

    private function end(Model $source, EntryDraft $draft, string $other): Entry
    {
        try {
            return $this->poster->post($this->ledger, $draft);
        } catch (IdempotencyConflict $e) {
            throw new InvalidEntry("This hold was already {$other}; a hold ends exactly once.", 0, $e);
        }
    }

    /** @return array{0: Entry, 1: array{from: Account, heldIn: Account, amount: int, base: ?int, currency: string, party: ?Model}} */
    private function held(Model $source): array
    {
        $hold = $this->entry($source, self::PLACE) ?? throw new InvalidEntry('No hold was placed for this document.');
        $t = $hold->transfers()->firstOrFail();
        // Liabilities: placing the hold debited `from` and credited `heldIn`.
        $from = Account::query()->findOrFail($t->debit_account_id);
        $heldIn = Account::query()->findOrFail($t->credit_account_id);
        $party = null;
        if ($t->credit_party_id !== null) {
            $class = Relation::getMorphedModel($t->credit_party_type) ?? $t->credit_party_type;
            $party = $class::query()->findOrFail($t->credit_party_id);
        }
        $base = $t->currency === $this->ledger->base_currency ? null : $t->base_amount;

        return [$hold, ['from' => $from, 'heldIn' => $heldIn, 'amount' => $t->amount, 'base' => $base, 'currency' => $t->currency, 'party' => $party]];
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
