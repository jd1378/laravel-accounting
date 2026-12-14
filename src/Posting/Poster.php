<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodManager;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * The single writer of the journal. Every rule is checked here for a clear
 * error, and again by the database (pgsql) for writers that bypass this class.
 */
final class Poster
{
    private const MAX_LINES = 65535;

    public function __construct(
        private readonly PeriodManager $periods,
        private readonly SequenceAllocator $sequences,
    ) {
    }

    /**
     * Post a draft. Idempotent on (ledger, source, role): posting the same
     * draft again returns the entry already written; posting different lines
     * under the same key throws IdempotencyConflict.
     *
     * Call it inside the transaction that saves the source document, so the
     * document and its entry commit or roll back together.
     */
    public function post(Ledger $ledger, EntryDraft $draft): Entry
    {
        $this->validate($ledger, $draft);
        $fingerprint = $draft->fingerprint();

        if ($existing = $this->find($ledger, $draft)) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return AccountingDb::connection()->transaction(
                fn () => $this->write($ledger, $draft, $fingerprint),
            );
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent post of the same key won the race. Its savepoint
            // (or transaction) is rolled back; answer with the winner.
            $existing = $this->find($ledger, $draft);
            if ($existing === null) {
                throw $e;
            }

            return $this->replay($existing, $fingerprint);
        }
    }

    /**
     * Correct an entry by posting its mirror image, dated $date (default:
     * today in the ledger's timezone), never back into the original's period.
     * Idempotent: reversing twice returns the same reversal.
     */
    public function reverse(Entry $original, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        if ($original->isReversal()) {
            throw new CannotReverse('A reversal cannot itself be reversed; post the correct entry instead.');
        }
        if (trim($reason) === '') {
            throw new CannotReverse('A reversal needs a reason.');
        }

        $original->loadMissing(['ledger', 'lines.account']);
        $ledger = $original->ledger;
        $label = $original->number ?? $original->getKey();

        $draft = EntryDraft::forRef(
            $original->getMorphClass(),
            (string) $original->getKey(),
            'reversal',
            $date ?? $ledger->today(),
            "Reversal of {$label}: ".trim($reason),
        )->reversing((string) $original->getKey())->by($actor);

        foreach ($original->lines as $line) {
            $draft->signedLine(new DraftLine(
                $line->account->code,
                -$line->amount,
                $line->party_type,
                $line->party_id,
                $line->memo,
            ));
        }

        return $this->post($ledger, $draft);
    }

    private function write(Ledger $ledger, EntryDraft $draft, string $fingerprint): Entry
    {
        $period = $this->periods->openForPosting($ledger, $draft->date);
        $accounts = $this->accounts($ledger, $draft);

        $number = null;
        if (config('accounting.numbering.enabled', true)) {
            $series = (string) config('accounting.numbering.series', 'JE');
            $number = SequenceAllocator::format(
                $series,
                $period->fiscal_year,
                $this->sequences->next($ledger, $series, $period->fiscal_year),
            );
        }

        // Written through the query builder so entry_date is stored exactly as
        // Y-m-d: Eloquent's date cast would store "Y-m-d 00:00:00", which a
        // text- or datetime-typed column then compares unequal to its lines.
        $actor = $draft->actor();
        $entryId = (string) Str::ulid();
        $db = AccountingDb::connection();
        $db->table('accounting_entries')->insert([
            'id' => $entryId,
            'ledger_id' => $ledger->getKey(),
            'period_id' => $period->getKey(),
            'number' => $number,
            'entry_date' => $draft->date->toDateString(),
            'description' => trim($draft->description),
            'source_type' => $draft->sourceType,
            'source_id' => $draft->sourceId,
            'posting_role' => $draft->role,
            'fingerprint' => $fingerprint,
            'line_count' => count($draft->lines()),
            'reverses_entry_id' => $draft->reversesEntryId(),
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor === null ? null : (string) $actor->getKey(),
            'meta' => $draft->metaData() === null ? null : json_encode($draft->metaData(), JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now(),
        ]);

        $rows = [];
        foreach ($draft->lines() as $i => $line) {
            $rows[] = [
                'entry_id' => $entryId,
                'ledger_id' => $ledger->getKey(),
                'entry_date' => $draft->date->toDateString(),
                'line_no' => $i + 1,
                'account_id' => $accounts[$line->accountCode]->getKey(),
                'amount' => $line->amount,
                'party_type' => $line->partyType,
                'party_id' => $line->partyId,
                'memo' => $line->memo,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table('accounting_lines')->insert($chunk);
        }

        return Entry::query()->findOrFail($entryId);
    }

    /** @return array<string, Account> */
    private function accounts(Ledger $ledger, EntryDraft $draft): array
    {
        $codes = array_values(array_unique(array_map(fn (DraftLine $l) => $l->accountCode, $draft->lines())));
        $accounts = Account::query()
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code')
            ->all();

        foreach ($draft->lines() as $line) {
            $account = $accounts[$line->accountCode] ?? null;
            if ($account === null) {
                throw new InvalidEntry("Unknown account {$line->accountCode}.");
            }
            if (! $account->is_postable) {
                throw new InvalidEntry("Account {$account->code} is a group account; post to one of its children.");
            }
            // A reversal must be able to undo whatever was posted, even to an
            // account archived since.
            if ($account->isArchived() && $draft->reversesEntryId() === null) {
                throw new InvalidEntry("Account {$account->code} is archived.");
            }
            if ($account->requires_party && $line->partyId === null) {
                throw new InvalidEntry("Account {$account->code} is a control account; the line needs a party.");
            }
        }

        return $accounts;
    }

    private function validate(Ledger $ledger, EntryDraft $draft): void
    {
        if (trim($draft->description) === '' || mb_strlen(trim($draft->description)) > 500) {
            throw new InvalidEntry('An entry needs a description of at most 500 characters.');
        }

        $lines = $draft->lines();
        if (count($lines) < 2) {
            throw new InvalidEntry('An entry needs at least two lines.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new InvalidEntry('An entry has at most '.self::MAX_LINES.' lines; split it.');
        }

        $max = config('accounting.posting.max_line_amount');
        $sum = 0;
        foreach ($lines as $line) {
            if ($line->amount === 0 || $line->amount === PHP_INT_MIN) {
                throw new InvalidEntry('A line amount must be a non-zero integer.');
            }
            if ($max !== null && abs($line->amount) > (int) $max) {
                throw new InvalidEntry("Line amount {$line->amount} exceeds the configured maximum ({$max}).");
            }
            if ($line->memo !== null && mb_strlen($line->memo) > 500) {
                throw new InvalidEntry('A line memo has at most 500 characters.');
            }
            $sum += $line->amount;
            if (! is_int($sum)) {
                throw new InvalidEntry('Line amounts overflow a 64-bit integer.');
            }
        }
        if ($sum !== 0) {
            throw new InvalidEntry("Debits and credits differ by {$sum}; an entry must balance.");
        }

        $maxFuture = config('accounting.posting.max_future_days');
        if ($maxFuture !== null) {
            $limit = CarbonImmutable::parse($ledger->today()->toDateString(), 'UTC')->addDays((int) $maxFuture);
            if ($draft->date->gt($limit)) {
                throw new InvalidEntry("Entry date {$draft->date->toDateString()} is more than {$maxFuture} days ahead.");
            }
        }
    }

    private function find(Ledger $ledger, EntryDraft $draft): ?Entry
    {
        return Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', $draft->sourceType)
            ->where('source_id', $draft->sourceId)
            ->where('posting_role', $draft->role)
            ->first();
    }

    private function replay(Entry $existing, string $fingerprint): Entry
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw new IdempotencyConflict(
                "{$existing->source_type}#{$existing->source_id} ({$existing->posting_role}) was already posted "
                ."as entry {$existing->getKey()} with different lines.",
            );
        }

        return $existing;
    }
}
