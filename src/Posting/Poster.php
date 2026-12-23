<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Jd1378\Accounting\Currencies\CurrencyBook;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InsufficientBalance;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Holds;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Actor;
use Jd1378\Accounting\Support\Dates;
use Jd1378\Accounting\Support\Text;
use Jd1378\Accounting\Support\UtcDateTime;
use Symfony\Component\Uid\Ulid;

/**
 * The single writer of the journal. Lines are checked here for a clear error
 * (and by the database for writers that bypass this class), then paired into
 * balanced transfers and stored.
 */
final class Poster
{
    /** A sanity cap on transfers per entry. */
    public const MAX_TRANSFERS = 1_000_000;

    /** Source type of a reversal: a fixed string, so apps that enforce a morph map need no entry for Entry. */
    public const REVERSAL_SOURCE = 'accounting_entry';

    public const FISCAL_YEAR_SOURCE = 'accounting_fiscal_year';

    public const REVALUATION_SOURCE = 'accounting_revaluation';

    /** The counter series a fiscal year's first postings serialize on: the journal's prefix with no series. @internal */
    public const YEAR_LOCK = SequenceAllocator::JOURNAL;

    public function __construct(
        private readonly PeriodManager $periods,
        private readonly SequenceAllocator $sequences,
        private readonly CurrencyBook $currencies,
        private readonly Balances $balances,
    ) {
    }

    /**
     * Post a draft. Idempotent on (ledger, source, purpose): posting the same
     * lines again returns the entry already written ($entry->wasRecentlyCreated
     * is true for a fresh write, false for a replay); different lines under
     * the same key throw IdempotencyConflict. A key stays taken after its
     * entry is reversed: post the correction under another purpose. A
     * replay returns the stored entry even when it has been reversed since
     * (check $entry->reversal()->exists() where that matters).
     *
     * An entry is atomic on its own. When it belongs to a source document,
     * call it inside the transaction that saves that document, so the two
     * commit or roll back together.
     */
    public function post(Ledger $ledger, EntryDraft $draft): Entry
    {
        $this->validate($ledger, $draft);

        return $this->idempotently(
            $ledger,
            $draft->sourceType, $draft->sourceId, $draft->purpose,
            $draft->fingerprint(...),
            null,
            fn (Ledger $locked) => [self::pairOrRefuse($this->resolve($locked, $draft)), true],
            $draft->date, $draft->description, $draft->isAdjustingEntry(), $draft->actor(), $draft->metaData(),
        );
    }

    /**
     * The lines and transfers post() would store, without writing. It checks
     * the draft, its accounts, max_line_amount and MAX_TRANSFERS, not the
     * period, never_negative balances or an entry already posted under the
     * same key: post() still can refuse for those.
     */
    public function preview(Ledger $ledger, EntryDraft $draft): EntryPreview
    {
        $this->validate($ledger, $draft);
        $lines = $this->resolve($ledger, $draft);

        return new EntryPreview($lines, self::pairOrRefuse($lines));
    }

    /**
     * Reversal, revaluation and the year-end close: entries the package builds
     * itself, without the draft and account checks of post(). Private, so no
     * application code can post one; PeriodEnd reaches it like Holds reaches
     * EntryDraft::forHold().
     */
    private function postSystem(Ledger $ledger, SystemEntry $entry): Entry
    {
        self::assertDescription($entry->description);
        Actor::assertStorable($entry->actor);

        return $this->idempotently(
            $ledger,
            $entry->sourceType, $entry->sourceId, $entry->purpose,
            fn () => $entry->fingerprint(),
            $entry->reversesEntryId,
            function (Ledger $locked) use ($entry) {
                if ($entry->transfers !== null) {
                    return [$entry->transfers, false];
                }
                $this->assertBalanced($entry->lines);

                return [self::pairOrRefuse($entry->lines), false];
            },
            $entry->date, $entry->description, $entry->adjusting, $entry->actor, $entry->meta,
        );
    }

    /**
     * Correct an entry of $ledger by posting its exact mirror: every stored
     * transfer with its sides swapped (re-read by id within $ledger: the model
     * passed in only names the entry, and an entry of another ledger is
     * refused, as for every other write). Dated on the original's date while its period still
     * takes it (open, or soft-closed for an adjusting original), else today
     * in the ledger's timezone; an explicit $date (Y-m-d, within
     * max_future_days, never before the original's) overrides. Idempotent: reversing twice returns the
     * same reversal, and an explicit $date other than that reversal's date
     * is refused, also when two reversals race. A hold's entries are not
     * reversed (see Holds), and a revaluation not while a later one stands.
     * A reversal may take a never_negative balance below zero: the books
     * must be able to say what really happened, and the invariant check
     * reports it.
     */
    public function reverse(Ledger $ledger, Entry $original, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        if (! $original->exists || ! $ledger->exists) {
            throw new \InvalidArgumentException('Reverse a saved entry of a saved ledger.');
        }
        // In one transaction, so every read is from the primary: on a lagging
        // replica an entry just posted would not exist.
        return AccountingDb::connection()->transaction(fn () => $this->mirror($ledger, $original, $reason, $actor, $date));
    }

    private function mirror(Ledger $ledger, Entry $original, string $reason, ?Model $actor, DateTimeInterface|string|null $date): Entry
    {
        // Before its date is chosen: a close that commits in between would refuse that date.
        $ledger = $ledger->lockedRow();
        // Mirror the stored entry, never the caller's model: a relation loaded
        // with a constraint (or replaced in memory) would reverse only part of it.
        $original = Entry::query()->where('ledger_id', $ledger->getKey())->with('transfers')->find($original->getKey())
            ?? throw new CannotReverse("Entry {$original->getKey()} is not an entry of ledger {$ledger->getKey()}.");
        if ($original->is_reversal) {
            throw new CannotReverse('A reversal cannot itself be reversed; post the correct entry instead.');
        }
        if ($original->source_type === self::FISCAL_YEAR_SOURCE) {
            throw new CannotReverse('A year-end close is not reversed: post the adjustment and run postYearEndClose() again.');
        }
        if (Holds::owns($original->purpose)) {
            throw new CannotReverse("A hold's entries are not reversed: release a hold to cancel it, and record a payout that failed after settle() as an entry of its own.");
        }
        Text::assertStorable($reason, 'A reversal reason');
        if (trim($reason) === '') {
            throw new CannotReverse('A reversal needs a reason.');
        }

        $label = $original->number ?? $original->getKey();

        // Never before the original: reports between the two dates would show
        // the undoing of an event that had not happened yet.
        $originalDay = $original->entry_date->toDateString();
        if ($date === null) {
            // The mirror is adjusting when the original is, so a soft-closed
            // period still takes the reversal of an adjustment on its own date.
            $day = Dates::day($this->periods->accepts($ledger, $originalDay, $original->is_adjustment)
                ? $originalDay : max($originalDay, $ledger->today()->toDateString()));
        } else {
            $day = Dates::day($date);
            if ($day->toDateString() < $originalDay) {
                throw new CannotReverse("A reversal is dated on or after its original ({$originalDay}), not on {$day->toDateString()}.");
            }
            $this->assertNotTooFarAhead($ledger, $day);
        }
        $description = "Reversal of {$label}: ".trim($reason);
        if (mb_strlen($description) > 500) {
            throw new CannotReverse('A reversal description has at most 500 characters; shorten the reason.');
        }

        $codes = [];
        foreach ($original->transfers->flatMap(fn ($t) => [$t->debit_account_id, $t->credit_account_id])->unique()->chunk(AccountingDb::IDS_PER_QUERY) as $ids) {
            $codes += Account::query()->whereKey($ids->all())->pluck('code', 'id')->all();
        }

        $mirror = [];
        foreach ($original->transfers as $t) {
            $kind = $t->kind;
            $debit = new ResolvedLine($codes[$t->credit_account_id], $t->currency, $t->amount, $t->base_amount, $t->credit_party_type, $t->credit_party_id, $t->credit_memo, $kind);
            $credit = new ResolvedLine($codes[$t->debit_account_id], $t->currency, -$t->amount, -$t->base_amount, $t->debit_party_type, $t->debit_party_id, $t->debit_memo, $kind);
            $mirror[] = new PairedTransfer($debit, $credit, $t->currency, $t->amount, $t->base_amount, $kind);
        }

        $reversal = $this->postSystem($ledger, new SystemEntry(
            self::REVERSAL_SOURCE,
            (string) $original->getKey(),
            'reversal',
            $day,
            $description,
            transfers: $mirror,
            adjusting: $original->is_adjustment,
            actor: $actor,
            reversesEntryId: (string) $original->getKey(),
        ));
        // Checked on the result, not before posting: a reversal that won a
        // race (or was posted earlier) is returned by the idempotent replay,
        // whose fingerprint leaves the date out.
        if ($date !== null && $reversal->entry_date->toDateString() !== $day->toDateString()) {
            throw new CannotReverse("Entry {$label} was already reversed by {$reversal->getKey()} on {$reversal->entry_date->toDateString()}.");
        }

        return $reversal;
    }

    /**
     * The first revaluation of $ledgerId after $day (and, on $day itself,
     * after $after), that still stands on some date on or after $from. A
     * revaluation stands from its own date until its reversal's date: one
     * reversed on its own date never stood, one reversed later stood in
     * between, and its target there was measured against the book values a
     * change effective from $from would shift. @internal
     */
    public static function revaluationStandingAfter(string $ledgerId, string $day, ?Entry $after, string $from): ?Entry
    {
        return Entry::query()
            ->where('ledger_id', $ledgerId)
            ->where('source_type', self::REVALUATION_SOURCE)
            ->where(fn ($q) => $q->where('entry_date', '>', $day)
                ->when($after !== null, fn ($q) => $q->orWhere(fn ($q) => $q->where('entry_date', $day)->where('id', '>', $after->getKey()))))
            ->with('reversal')
            ->orderBy('entry_date')->orderBy('id')
            ->get()
            ->first(fn (Entry $e) => $e->reversal === null
                || $e->reversal->entry_date->toDateString() > max($e->entry_date->toDateString(), $from));
    }

    /**
     * Whether and in which series a fiscal year is numbered is fixed by its
     * first posting, so the year's late entries (the year-end close,
     * adjustments, reversals) follow it after the numbering settings change
     * for the next year. First postings of a year wait for each other on a
     * counter every setting shares (YEAR_LOCK), so two processes with
     * different settings cannot both start the year. Null: the year is not
     * numbered.
     * Every read is an indexed lookup, whatever the size of the year: the
     * YEAR_LOCK counter row says whether the year has started.
     */
    private function seriesOfYear(Ledger $ledger, string $fiscalYear): ?string
    {
        // The row commits with the year's first posting, so once it is seen
        // that posting's number is too. Read the other way round, a first
        // posting that commits in between would leave this entry unnumbered.
        $started = AccountingDb::connection()->table('accounting_sequences')
            ->where(['ledger_id' => $ledger->getKey(), 'series' => self::YEAR_LOCK, 'scope' => $fiscalYear])
            ->exists()
            // Above 1: a first posting that held the lock committed while this one waited for it.
            || $this->takeNumber($ledger, self::YEAR_LOCK, $fiscalYear) > 1;
        if ($started) {
            return $this->numberedSeries($ledger, $fiscalYear);
        }
        if (! config('accounting.numbering.enabled', false)) {
            return null;
        }
        $series = (string) config('accounting.numbering.series', 'JE');
        SequenceAllocator::assertSeries($series);
        // Room for ten digits in the 32-character number column.
        if (mb_strlen(SequenceAllocator::format($series, $fiscalYear, 0)) > 32 - 4) {
            throw new InvalidArgumentException("numbering.series '{$series}' is too long: {$series}-{$fiscalYear}-<number> must fit 32 characters with room for ten digits.");
        }
        $issued = AccountingDb::connection()->table('accounting_sequences')
            ->where(['ledger_id' => $ledger->getKey(), 'series' => $series, 'scope' => $fiscalYear])->value('next_value');
        if ($issued !== null) {
            throw new InvalidEntry("Counter {$series}/{$fiscalYear} already issued ".($issued - 1)." numbers to other documents; a fiscal year's entries are numbered in a series of their own (numbering.series).");
        }

        return $series;
    }

    /** The series $fiscalYear is numbered in, by its journal counter, or null. */
    private function numberedSeries(Ledger $ledger, string $fiscalYear): ?string
    {
        $counter = AccountingDb::connection()->table('accounting_sequences')
            ->where('ledger_id', $ledger->getKey())
            ->where('scope', $fiscalYear)
            ->pluck('series')
            ->first(fn ($series) => $series !== self::YEAR_LOCK && str_starts_with((string) $series, SequenceAllocator::JOURNAL));

        return $counter === null ? null : substr((string) $counter, strlen(SequenceAllocator::JOURNAL));
    }

    /** A number of the journal's own counters, which SequenceAllocator::next() refuses to application code. */
    private function takeNumber(Ledger $ledger, string $series, string $scope): int
    {
        return \Closure::bind(fn () => $this->take($ledger, $series, $scope), $this->sequences, SequenceAllocator::class)();
    }

    /**
     * Revaluation checks (same-day runs, reversals against a later run) read
     * "written after a revaluation" as a larger entry id. Ids are lower-case
     * ULIDs, as HasUlids makes. A ULID is made before commit on the writer's clock, so two
     * hosts (or one millisecond) can invert that; the ledger lock cannot. A
     * revaluation holds the ledger exclusively, so it sorts after every
     * entry of the ledger, and every other entry after every revaluation.
     */
    private static function newEntryId(string $ledgerId, string $sourceType): string
    {
        $floor = AccountingDb::connection()->table('accounting_entries')
            ->where('ledger_id', $ledgerId)
            ->when($sourceType !== self::REVALUATION_SOURCE, fn ($q) => $q->where('source_type', self::REVALUATION_SOURCE))
            ->max('id');
        $id = strtolower((string) Str::ulid());
        if ($floor !== null && strcmp($id, (string) $floor) <= 0) {
            $id = strtolower(Ulid::generate(Ulid::fromString((string) $floor)->getDateTime()->modify('+1 millisecond')));
        }

        return $id;
    }

    /**
     * @param  \Closure(string): string  $fingerprint  of the entry, given the ledger's base currency
     * @param  callable(Ledger): array{0: list<PairedTransfer>, 1: bool}  $build  transfers, and whether it is an ordinary
     *                                                                     posting (never_negative applies)
     * @param  array<string, mixed>|null  $meta
     */
    private function idempotently(
        Ledger $ledger, string $sourceType, string $sourceId, string $purpose, \Closure $fingerprint, ?string $reverses,
        callable $build, CarbonImmutable $date, string $description, bool $adjusting, ?Model $actor, ?array $meta,
    ): Entry {
        if ($existing = $this->find($ledger, $sourceType, $sourceId, $purpose)) {
            return $this->replay($existing, $fingerprint, $ledger);
        }

        try {
            return AccountingDb::connection()->transaction(fn () => $this->write(
                $ledger, $sourceType, $sourceId, $purpose, $fingerprint, $reverses, $build,
                $date, $description, $adjusting, $actor, $meta,
            ));
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent post of the same key won the race. Its savepoint
            // (or transaction) is rolled back; answer with the winner.
            $existing = $this->find($ledger, $sourceType, $sourceId, $purpose);
            if ($existing === null && $reverses !== null) {
                $by = Entry::query()->useWritePdo()->where('reverses_entry_id', $reverses)->value('id');
                if ($by !== null) {
                    throw new CannotReverse("Entry {$reverses} was already reversed by {$by}.", 0, $e);
                }
            }
            if ($existing === null) {
                // Under REPEATABLE READ the winner is invisible to this
                // snapshot: the caller must retry its transaction.
                throw $e;
            }

            return $this->replay($existing, $fingerprint, $ledger);
        }
    }

    /**
     * @param  \Closure(string): string  $fingerprint
     * @param  array<string, mixed>|null  $meta
     */
    private function write(
        Ledger $ledger, string $sourceType, string $sourceId, string $purpose, \Closure $fingerprint, ?string $reverses,
        callable $build, CarbonImmutable $date, string $description, bool $adjusting, ?Model $actor, ?array $meta,
    ): Entry {
        // In the lock order of ARCHITECTURE.md: the ledger (shared), the
        // accounts, the reversed entry, the counters, the period, the balance locks.
        $ledger = $this->periods->lockForPosting($ledger);
        // The period checks below are plain reads. PostgreSQL turns a stale
        // REPEATABLE READ snapshot into a serialization failure (the entry
        // guard locks the period); MySQL would let an entry into a period
        // closed after the snapshot, and a stale never_negative check pass.
        AccountingDb::assertReadCommitted('Posting', ['mysql', 'mariadb']);
        AccountingDb::assertForeignKeys();
        [$transfers, $ordinary] = $build($ledger);
        if ($transfers === []) {
            throw new InvalidEntry('An entry needs at least one transfer.');
        }
        if (count($transfers) > self::MAX_TRANSFERS) {
            throw new InvalidEntry('An entry has at most '.self::MAX_TRANSFERS.' transfers; split it.');
        }

        $codes = [];
        foreach ($transfers as $t) {
            $codes[$t->debit->accountCode] = true;
            $codes[$t->credit->accountCode] = true;
        }
        $accounts = self::lockedAccounts($ledger, array_keys($codes));

        if ($reverses !== null) {
            $reversed = Entry::query()->whereKey($reverses)->lockForUpdate()->first();
            if ($reversed === null || $reversed->ledger_id !== $ledger->getKey()) {
                throw new CannotReverse('The entry to reverse does not exist in this ledger.');
            }
            if ($reversed->source_type === self::REVALUATION_SOURCE) {
                // revalue() holds the ledger exclusively, so under this shared
                // lock a later run is either committed and seen, or waits.
                AccountingDb::assertReadCommitted('Reversing a revaluation');
                if (self::revaluationStandingAfter($ledger->getKey(), $reversed->entry_date->toDateString(), $reversed, $date->toDateString()) !== null) {
                    // Like revaluing before a standing run: it would shift the
                    // book values that later run already brought to target.
                    throw new CannotReverse('A later revaluation stands on top of this one; reverse the later revaluation first.');
                }
            }
        }

        $number = null;
        $calendar = $ledger->calendar();
        $fiscalYear = $calendar->fiscalYear($calendar->key($date));
        $series = $this->seriesOfYear($ledger, $fiscalYear);
        if ($series !== null) {
            $value = $this->takeNumber($ledger, SequenceAllocator::JOURNAL.$series, $fiscalYear);
            $number = SequenceAllocator::format($series, $fiscalYear, $value);
        }

        $period = $this->periods->periodForPosting($ledger, $date, $adjusting);

        $guarded = $ordinary ? $this->lockNeverNegative($accounts, $transfers) : [];

        $db = AccountingDb::connection();
        $entryId = self::newEntryId($ledger->getKey(), $sourceType);
        // Written through the query builder so entry_date is stored exactly as
        // Y-m-d (Eloquent's date cast would add a time).
        $db->table('accounting_entries')->insert([
            'id' => $entryId,
            'ledger_id' => $ledger->getKey(),
            'period_id' => $period->getKey(),
            'number' => $number,
            'entry_date' => $date->toDateString(),
            'description' => trim($description),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'purpose' => $purpose,
            // Of the locked row: a caller's model may predate a change of the base currency.
            'fingerprint' => $fingerprint($ledger->base_currency),
            'transfer_count' => count($transfers),
            'is_adjustment' => $adjusting,
            'reverses_entry_id' => $reverses,
            'is_reversal' => $reverses !== null,
            'reversed_is_reversal' => $reverses === null ? null : false,
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor === null ? null : (string) $actor->getKey(),
            'meta' => $meta === null ? null : json_encode($meta, JSON_THROW_ON_ERROR),
            'created_at' => UtcDateTime::now(),
        ]);

        $rows = [];
        foreach ($transfers as $i => $t) {
            $debit = $accounts[$t->debit->accountCode] ?? throw new InvalidEntry("Unknown account {$t->debit->accountCode}.");
            $credit = $accounts[$t->credit->accountCode] ?? throw new InvalidEntry("Unknown account {$t->credit->accountCode}.");
            $rows[] = [
                'entry_id' => $entryId,
                'ledger_id' => $ledger->getKey(),
                'entry_date' => $date->toDateString(),
                'seq' => $i + 1,
                'debit_account_id' => $debit->getKey(),
                'debit_party_type' => $t->debit->partyType,
                'debit_party_id' => $t->debit->partyId,
                'credit_account_id' => $credit->getKey(),
                'credit_party_type' => $t->credit->partyType,
                'credit_party_id' => $t->credit->partyId,
                'currency' => $t->currency,
                'base_currency' => $ledger->base_currency,
                'amount' => $t->amount,
                'base_amount' => $t->baseAmount,
                'kind' => $t->kind->value,
                'debit_memo' => $t->debit->memo,
                'credit_memo' => $t->credit->memo,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table('accounting_transfers')->insert($chunk);
        }

        // Checked after writing, under the balance locks taken above: the
        // derived balance now includes this entry and every committed one. It
        // must hold on the entry's date and on every later date, so neither a
        // backdated decrease nor a future-dated deposit can hide a shortfall.
        foreach ($guarded as [$account, $currency, $partyType, $partyId]) {
            $balance = $this->balances->lowestUnitsFrom($account, $currency, $partyType, $partyId, $date->toDateString());
            if ($balance < 0) {
                $who = $partyId === null ? '' : " for {$partyType}:{$partyId}";
                throw new InsufficientBalance("Account {$account->code}{$who} would go to {$balance} {$currency} on or after {$date->toDateString()}; it may not go below zero.",
                    $account->code, $currency, $partyType, $partyId, $balance, $date->toDateString());
            }
        }

        $entry = Entry::query()->findOrFail($entryId);
        $entry->wasRecentlyCreated = true;

        return $entry;
    }

    /**
     * Accounts of $ledger by code, share-locked: a concurrent change of an
     * account's rules waits for this posting.
     *
     * @param  list<string|int>  $codes
     * @return array<array-key, Account>
     */
    private static function lockedAccounts(Ledger $ledger, array $codes): array
    {
        $codes = array_unique(array_map('strval', $codes));
        sort($codes, SORT_STRING);
        $accounts = [];
        foreach (array_chunk($codes, AccountingDb::IDS_PER_QUERY) as $chunk) {
            foreach (Account::query()->where('ledger_id', $ledger->getKey())->whereIn('code', $chunk)->sharedLock()->get() as $account) {
                $accounts[$account->code] = $account;
            }
        }

        return $accounts;
    }

    /**
     * Lock the (account, currency, party) of every never_negative balance
     * this entry decreases, in a fixed order: no deadlock between two
     * transactions that post one entry each. A transaction that posts several
     * entries holds each entry's locks until it commits, so two such
     * transactions can deadlock (when numbering is off, which would otherwise
     * serialize them); the database aborts one, and it is retried.
     *
     * @param  array<string, Account>  $accounts
     * @param  list<PairedTransfer>  $transfers
     * @return list<array{0: Account, 1: string, 2: ?string, 3: ?string}>
     */
    private function lockNeverNegative(array $accounts, array $transfers): array
    {
        $keys = [];
        foreach ($transfers as $t) {
            if ($t->amount === 0) {
                continue;
            }
            foreach ([[$t->debit, true], [$t->credit, false]] as [$line, $isDebit]) {
                $account = $accounts[$line->accountCode] ?? null;
                if ($account === null || ! $account->never_negative || $account->increasesOnDebit() === $isDebit) {
                    continue; // not guarded, or this side increases it
                }
                $keys[$account->getKey()."\x1f{$t->currency}\x1f".$line->partyKey()] = [$account, $t->currency, $line->partyType, $line->partyId];
            }
        }
        ksort($keys, SORT_STRING);

        $db = AccountingDb::connection();
        $version = $db->raw($db->getQueryGrammar()->wrap('accounting_balance_locks.version').' + 1');
        foreach ($keys as [$account, $currency, $partyType, $partyId]) {
            $key = ['account_id' => $account->getKey(), 'currency' => $currency, 'party_key' => $partyId === null ? '' : "{$partyType}:{$partyId}"];
            // One upsert that always writes the row. ON CONFLICT DO NOTHING
            // takes no lock on a row that exists, and SELECT ... FOR UPDATE
            // finds none that does not exist yet. And under REPEATABLE READ a
            // concurrent withdrawal that committed after this snapshot (even
            // the one that created the row) makes it fail with a serialization
            // error (retry) instead of letting the check below read a stale
            // balance.
            $db->table('accounting_balance_locks')->upsert($key + ['version' => 1], array_keys($key), ['version' => $version]);
        }

        return array_values($keys);
    }

    /**
     * Decide each line's side, check the caller's lines, and add the
     * exchange-account lines. Rules, in order:
     *   1. A base-currency line's base amount is its amount; a line in
     *      another currency must carry its base amount.
     *   2. Units unbalanced in exactly one currency are an error, not an
     *      exchange.
     *   3. The caller's lines balance in base amounts within 1 per foreign
     *      line that moves units, pooled over the entry and also where units
     *      are exchanged (conversion rounding; an exchange result earns no
     *      tolerance, and with one declared in a currency whose units move
     *      the entry balances exactly). A mistyped base amount beyond that
     *      is refused; one within it is booked as rounding.
     *   4. Where a currency's units net to zero, its base amounts may differ
     *      by at most 1 per line that moves units.
     *   No base amount the caller writes may exceed
     *   accounting.posting.max_line_amount (a typo guard; generated exchange
     *   rows are sums of checked lines).
     *   5. Whatever each currency still nets to goes on the exchange account
     *      (an exchange, or rounding), so every currency balances in both.
     *
     * @return list<ResolvedLine>
     */
    private function resolve(Ledger $ledger, EntryDraft $draft): array
    {
        $baseCurrency = $ledger->base_currency;
        $exchangeCode = $ledger->exchange_account;
        $codes = array_map(fn (DraftLine $l) => $l->accountCode, $draft->lines());
        // FOR SHARE: a concurrent change of an account's rules (allowed only
        // while it has no transfers) waits for this posting, which then sees
        // the rules it was posted under, and the database refuses the change.
        $accounts = self::lockedAccounts($ledger, $codes);

        $lines = [];
        $seen = [];
        $known = []; // each currency is looked up once
        foreach ($draft->lines() as $l) {
            if ($l->ledgerId !== null && $l->ledgerId !== (string) $ledger->getKey()) {
                throw new InvalidEntry("Account {$l->accountCode} was given as a model of another ledger.");
            }
            $account = $accounts[$l->accountCode] ?? throw new InvalidEntry("Unknown account {$l->accountCode}.");
            if ($exchangeCode !== null && $l->accountCode === (string) $exchangeCode) {
                throw new InvalidEntry("Account {$l->accountCode} is the exchange account: use exchangeGain() / exchangeLoss(); its other rows are generated.");
            }
            $currency = $l->currency ?? $baseCurrency;
            if ($currency === $baseCurrency) {
                if ($l->baseAmount !== null && $l->baseAmount !== $l->amount) {
                    throw new InvalidEntry("A {$baseCurrency} line on {$l->accountCode} cannot carry a different base amount.");
                }
                $base = $l->amount;
            } else {
                $known[$currency] ??= $this->currencies->decimals($currency); // must be defined
                $base = $l->baseAmount
                    ?? throw new InvalidEntry("The {$currency} line on {$l->accountCode} needs its base amount (baseAmount: ...).");
            }
            $this->assertUsable($account, $currency, $l->partyId !== null, in_array($l->accountCode, $draft->restatedAccounts(), true));

            $debit = $l->increase === $account->increasesOnDebit();
            $sign = $debit ? 1 : -1;
            $line = new ResolvedLine($l->accountCode, $currency, $sign * $l->amount, $sign * $base, $l->partyType, $l->partyId, $l->memo);

            $key = "{$l->accountCode}\x1f{$currency}\x1f".$line->partyKey();
            if (isset($seen[$key]) && $seen[$key] !== $debit) {
                throw new InvalidEntry("Account {$l->accountCode} goes both up and down in one entry ({$currency}); net it into one line.");
            }
            $seen[$key] = $debit;
            $lines[] = $line;
        }

        foreach ($draft->exchangeResults() as [$currency, $signedBase]) {
            if ($currency === $baseCurrency) {
                throw new InvalidEntry("An exchange gain or loss is in a currency other than the base currency ({$baseCurrency}).");
            }
            $known[$currency] ??= $this->currencies->decimals($currency);
            $lines[] = new ResolvedLine($this->exchangeAccount($ledger)->code, $currency, 0, $signedBase, null, null,
                $signedBase < 0 ? 'Exchange gain' : 'Exchange loss', TransferKind::ExchangeResult);
        }

        if (count($lines) < 2) {
            throw new InvalidEntry('An entry needs at least two lines.');
        }

        // A typo guard on each line the caller wrote, before pairing can
        // split it into smaller transfers.
        $max = config('accounting.posting.max_line_amount', 100_000_000_000_000);
        foreach ($lines as $line) {
            if ($max !== null && in_array($line->accountCode, $draft->restatedAccounts(), true)) {
                // What a hold carries is in the books already; what is paid for it may be as much.
                $max = max((int) $max, abs($line->baseAmount));
            }
        }
        foreach ($lines as $line) {
            if ($max !== null && abs($line->baseAmount) > (int) $max) {
                throw new InvalidEntry('Base amount '.abs($line->baseAmount)." on {$line->accountCode} exceeds the configured maximum ({$max}).");
            }
        }

        // Rounding tolerance is 1 per foreign line that converts units; an
        // exchange result converts nothing, so it earns no tolerance of its own.
        $groups = [];
        $baseTotal = 0;
        $foreignLines = 0;
        foreach ($lines as $line) {
            $converts = $line->kind !== TransferKind::ExchangeResult;
            $g = &$groups[$line->currency];
            $g['amount'] = self::add($g['amount'] ?? 0, $line->amount);
            $g['base'] = self::add($g['base'] ?? 0, $line->baseAmount);
            $g['lines'] = ($g['lines'] ?? 0) + ($converts ? 1 : 0);
            $g['result'] = self::add($g['result'] ?? 0, $converts ? 0 : $line->baseAmount);
            unset($g);
            $baseTotal = self::add($baseTotal, $line->baseAmount);
            $foreignLines += $line->currency === $baseCurrency || ! $converts ? 0 : 1;
        }

        $unbalanced = array_keys(array_filter($groups, fn ($g) => $g['amount'] !== 0));
        if (count($unbalanced) === 1) {
            $c = $unbalanced[0];
            throw new InvalidEntry("Increases and decreases in {$c} differ by {$groups[$c]['amount']}; an entry must balance."
                .' Check which accounts go up and which go down: '.self::journal($lines));
        }
        // A declared result in a currency whose units move is folded into that
        // currency's exchange row, which takes whatever the lines leave: the
        // whole entry must then balance exactly, or the result would be rewritten.
        $foldedResult = array_filter($groups, fn ($g) => $g['amount'] !== 0 && $g['result'] !== 0) !== [];
        if ($foldedResult && $baseTotal !== 0) {
            throw new InvalidEntry("Base amounts differ by {$baseTotal}; with an exchange result declared in a currency that is also exchanged, "
                .'the lines and the result must balance exactly (an exchange result earns no tolerance). '
                .self::journal($lines));
        }
        if (abs($baseTotal) > $foreignLines) {
            throw new InvalidEntry("Base amounts differ by {$baseTotal}; an entry must balance in the base currency "
                .'(a realized exchange difference goes on ->exchangeGain() / ->exchangeLoss()). '
                .self::journal($lines));
        }

        foreach ($groups as $currency => $g) {
            if ($g['amount'] === 0 && $g['base'] === 0) {
                continue;
            }
            // What reaches the exchange account here is minus the unit lines'
            // base gap, whatever result was declared: a declared result the
            // gap does not carry exactly would be rewritten by the rounding
            // row (an exchange result earns no tolerance).
            $gap = self::add($g['base'], self::neg($g['result']));
            if ($g['amount'] === 0 && $g['result'] !== 0 && $g['base'] !== 0) {
                throw new InvalidEntry("The exchange result in {$currency} ({$g['result']}) is not carried by the base amounts "
                    ."of the {$currency} lines in this entry (they differ by {$gap}); a gain or loss in {$currency} records "
                    ."the base difference of {$currency} units that move in the same entry.");
            }
            if ($g['amount'] === 0 && abs($g['base']) > $g['lines']) {
                throw new InvalidEntry(
                    "The {$currency} lines net to zero but their base amounts differ by {$g['base']}; "
                    .'allocate the conversion so base amounts balance (rounding of 1 per line is absorbed), '
                    .'or record a realized difference with ->exchangeGain() / ->exchangeLoss().',
                );
            }
            $lines[] = new ResolvedLine($this->exchangeAccount($ledger)->code, (string) $currency, self::neg($g['amount']), self::neg($g['base']), null, null,
                $g['amount'] === 0 ? 'Currency rounding' : 'Currency exchange',
                $g['amount'] === 0 ? TransferKind::Rounding : TransferKind::Exchange);
        }

        return self::mergeExchangeLines($lines, $exchangeCode === null ? null : (string) $exchangeCode);
    }

    /**
     * One exchange-account line per currency, so the account never meets
     * itself in a transfer. An explicit exchange result in a currency whose
     * units also move is folded into that currency's exchange row (kind
     * exchange): only its base amount, never its cause, survives there.
     *
     * @param  list<ResolvedLine>  $lines
     * @return list<ResolvedLine>
     */
    private static function mergeExchangeLines(array $lines, ?string $exchangeCode): array
    {
        if ($exchangeCode === null) {
            return $lines;
        }
        $out = [];
        $merged = [];
        foreach ($lines as $l) {
            if ($l->accountCode !== $exchangeCode) {
                $out[] = $l;
                continue;
            }
            $m = $merged[$l->currency] ?? ['amount' => 0, 'base' => 0, 'result' => false];
            $merged[$l->currency] = [
                'amount' => self::add($m['amount'], $l->amount),
                'base' => self::add($m['base'], $l->baseAmount),
                'result' => $m['result'] || $l->kind === TransferKind::ExchangeResult,
            ];
        }
        foreach ($merged as $currency => $m) {
            if ($m['amount'] === 0 && $m['base'] === 0) {
                continue;
            }
            [$kind, $memo] = match (true) {
                $m['amount'] !== 0 => [TransferKind::Exchange, 'Currency exchange'],
                $m['result'] => [TransferKind::ExchangeResult, $m['base'] < 0 ? 'Exchange gain' : 'Exchange loss'],
                default => [TransferKind::Rounding, 'Currency rounding'],
            };
            $out[] = new ResolvedLine($exchangeCode, (string) $currency, $m['amount'], $m['base'], null, null, $memo, $kind);
        }

        return $out;
    }

    /**
     * @param  list<ResolvedLine>  $lines
     * @return list<PairedTransfer>
     */
    private static function pairOrRefuse(array $lines): array
    {
        try {
            $transfers = Pairer::pair($lines);
        } catch (\LogicException $e) {
            // A currency whose units and base amounts point opposite ways
            // (e.g. units in, value out) cannot be stored as transfers.
            throw new InvalidEntry('These lines cannot be stored as balanced transfers: '.$e->getMessage().' '
                .self::journal($lines), 0, $e);
        }
        if (count($transfers) > self::MAX_TRANSFERS) {
            throw new InvalidEntry('An entry has at most '.self::MAX_TRANSFERS.' transfers; split it.');
        }

        return $transfers;
    }

    /** @param  list<ResolvedLine>  $lines  the first 20 for an error message: a draft can have thousands */
    private static function journal(array $lines): string
    {
        $more = count($lines) - 20;

        return implode('; ', (new EntryPreview(array_slice($lines, 0, 20), []))->journal()).($more > 0 ? "; ... and {$more} more lines" : '');
    }

    /** @param  list<ResolvedLine>  $lines */
    private function assertBalanced(array $lines): void
    {
        $groups = [];
        foreach ($lines as $l) {
            $groups[$l->currency]['amount'] = self::add($groups[$l->currency]['amount'] ?? 0, $l->amount);
            $groups[$l->currency]['base'] = self::add($groups[$l->currency]['base'] ?? 0, $l->baseAmount);
        }
        foreach ($groups as $currency => $g) {
            if ($g['amount'] !== 0 || $g['base'] !== 0) {
                throw new InvalidEntry("System entry does not balance in {$currency}.");
            }
        }
    }

    private function assertUsable(Account $account, string $currency, bool $hasParty, bool $restated): void
    {
        if (! $account->is_postable) {
            throw new InvalidEntry("Account {$account->code} is a group account; post to one of its children.");
        }
        if ($account->isArchived() && ! $restated) {
            throw new InvalidEntry("Account {$account->code} is archived.");
        }
        if ($account->fixed_currency !== null && $account->fixed_currency !== $currency) {
            throw new InvalidEntry("Account {$account->code} only takes {$account->fixed_currency} (got {$currency}).");
        }
        if ($account->parties === PartyRule::Required && ! $hasParty) {
            throw new InvalidEntry("Account {$account->code} needs a party: say which customer, user or supplier this line is for.");
        }
        if ($account->parties === PartyRule::None && $hasParty) {
            throw new InvalidEntry("Account {$account->code} takes no party; did you mean to put it on another line?");
        }
    }

    /**
     * The ledger's exchange account, checked to be usable for every
     * currency. Share-locked like the accounts of the lines, so it cannot be
     * archived or changed between this check and the write. @internal
     */
    public function exchangeAccount(Ledger $ledger): Account
    {
        $code = (string) ($ledger->exchange_account
            ?? throw new InvalidEntry("This entry needs an exchange account: set the ledger's exchange_account (default: accounting.exchange.account)."));
        $account = Account::query()->where('ledger_id', $ledger->getKey())->where('code', $code)->sharedLock()->first();
        // Revenue or expense: its base balance is the exchange result, which
        // the year-end close sweeps into retained earnings.
        if ($account === null || $account->type->isPermanent() || ! $account->is_postable || $account->fixed_currency !== null
            || $account->parties === PartyRule::Required || $account->isArchived() || $account->never_negative || $account->revaluable) {
            throw new InvalidEntry("Exchange account {$code} must exist in this ledger, be a revenue or expense account, be postable, take every currency, need no party, allow negative balances, not be revaluable and not be archived.");
        }

        return $account;
    }

    private static function neg(int $a): int
    {
        if ($a === PHP_INT_MIN) {
            throw new InvalidEntry('Amounts overflow a 64-bit integer.');
        }

        return -$a;
    }

    private static function add(int $a, int $b): int
    {
        $sum = $a + $b;
        if (! is_int($sum)) {
            throw new InvalidEntry('Amounts overflow a 64-bit integer.');
        }

        return $sum;
    }

    private function validate(Ledger $ledger, EntryDraft $draft): void
    {
        self::assertDescription($draft->description);
        foreach ($draft->lines() as $line) {
            if ($line->memo !== null && mb_strlen($line->memo) > 500) {
                throw new InvalidEntry('A line memo has at most 500 characters.');
            }
        }
        $this->assertNotTooFarAhead($ledger, $draft->date);
    }

    private static function assertDescription(string $description): void
    {
        if (trim($description) === '' || mb_strlen(trim($description)) > 500) {
            throw new InvalidEntry('An entry needs a description of at most 500 characters.');
        }
    }

    /** max_future_days, for every date a caller chooses. @internal */
    public function assertNotTooFarAhead(Ledger $ledger, CarbonImmutable $date): void
    {
        $maxFuture = config('accounting.posting.max_future_days', 31);
        if ($maxFuture !== null) {
            $limit = CarbonImmutable::parse($ledger->today()->toDateString(), 'UTC')->addDays((int) $maxFuture);
            if ($date->gt($limit)) {
                throw new InvalidEntry("Entry date {$date->toDateString()} is more than {$maxFuture} days ahead.");
            }
        }
    }

    /** From the primary: on a lagging replica a retry would miss its own entry. */
    private function find(Ledger $ledger, string $sourceType, string $sourceId, string $purpose): ?Entry
    {
        return Entry::query()->useWritePdo()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('purpose', $purpose)
            ->first();
    }

    /** @param  \Closure(string): string  $fingerprint */
    private function replay(Entry $existing, \Closure $fingerprint, Ledger $ledger): Entry
    {
        // On a mismatch, once more with the stored base currency: the caller's
        // model may predate a change of it (it is fixed from the first entry on).
        if (! hash_equals($existing->fingerprint, $fingerprint($ledger->base_currency))
            && ! hash_equals($existing->fingerprint, $fingerprint((string) Ledger::query()->useWritePdo()->whereKey($existing->ledger_id)->value('base_currency')))) {
            throw new IdempotencyConflict(
                "{$existing->source_type}#{$existing->source_id} ({$existing->purpose}) was already posted "
                ."as entry {$existing->getKey()} with different lines.",
            );
        }

        return $existing;
    }
}
