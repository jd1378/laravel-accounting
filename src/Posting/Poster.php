<?php

namespace Jd1378\Accounting\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Jd1378\Accounting\Currencies\CurrencyBook;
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
    /** pgsql smallint (line_no, line_count). */
    private const MAX_LINES = 32767;

    /** Source type of a reversal: a fixed string, so apps that enforce a morph map need no entry for Entry. */
    public const REVERSAL_SOURCE = 'accounting_entry';

    public const FISCAL_YEAR_SOURCE = 'accounting_fiscal_year';

    public const REVALUATION_SOURCE = 'accounting_revaluation';

    public function __construct(
        private readonly PeriodManager $periods,
        private readonly SequenceAllocator $sequences,
        private readonly CurrencyBook $currencies,
    ) {
    }

    /**
     * Post a draft. Idempotent on (ledger, source, purpose): posting the same
     * draft again returns the entry already written; posting different lines
     * under the same key throws IdempotencyConflict.
     *
     * Call it inside the transaction that saves the source document, so the
     * document and its entry commit or roll back together.
     */
    public function post(Ledger $ledger, EntryDraft $draft): Entry
    {
        $this->validate($ledger, $draft);
        $fingerprint = $draft->fingerprint($ledger->base_currency);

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
            if ($existing === null && $draft->reversesEntryId() !== null) {
                $by = Entry::query()->where('reverses_entry_id', $draft->reversesEntryId())->value('id');
                if ($by !== null) {
                    throw new CannotReverse("Entry {$draft->reversesEntryId()} was already reversed by {$by}.", 0, $e);
                }
            }
            if ($existing === null) {
                // Under REPEATABLE READ the winner is invisible to this
                // snapshot: the caller must retry its transaction.
                throw $e;
            }

            return $this->replay($existing, $fingerprint);
        }
    }

    /**
     * Correct an entry by posting its mirror image. Dated on the original's
     * date while that period is open (the period then shows the truth), else
     * today in the ledger's timezone; an explicit $date overrides. Idempotent:
     * reversing twice returns the same reversal.
     */
    public function reverse(Entry $original, string $reason, ?Model $actor = null, DateTimeInterface|string|null $date = null): Entry
    {
        if ($original->isReversal()) {
            throw new CannotReverse('A reversal cannot itself be reversed; post the correct entry instead.');
        }
        if ($original->source_type === self::FISCAL_YEAR_SOURCE) {
            throw new CannotReverse('A year-end close is not reversed: post the adjustment and run postYearEndClose() again.');
        }
        if (trim($reason) === '') {
            throw new CannotReverse('A reversal needs a reason.');
        }

        $original->loadMissing(['ledger', 'lines.account']);
        $ledger = $original->ledger;
        $label = $original->number ?? $original->getKey();

        if ($date === null) {
            $originalDay = $original->entry_date->toDateString();
            $date = $this->periods->isOpenOn($ledger, $originalDay) ? $originalDay : $ledger->today();
        }

        $draft = EntryDraft::forRef(
            self::REVERSAL_SOURCE,
            (string) $original->getKey(),
            'reversal',
            $date,
            "Reversal of {$label}: ".trim($reason),
        )->reversing((string) $original->getKey())->by($actor);
        if ($original->is_adjustment) {
            // An adjustment in a soft-closed period is undone the same way.
            $draft->asAdjustingEntry();
        }

        foreach (self::mirror($original) as $line) {
            $draft->signedLine($line);
        }

        return $this->post($ledger, $draft);
    }

    /** @return list<DraftLine> */
    private static function mirror(Entry $original): array
    {
        $original->loadMissing('lines.account');

        // Both amounts are fixed, so a mirror never depends on today's rate.
        return $original->lines->map(fn ($line) => new DraftLine(
            $line->account->code,
            -$line->amount,
            $line->party_type,
            $line->party_id,
            $line->memo,
            $line->currency,
            -$line->base_amount,
        ))->all();
    }

    /**
     * Any draft that claims to reverse an entry must be its exact mirror, in
     * the same ledger, and the target must not itself be a reversal. Checked
     * here, not only in reverse(), because EntryDraft::reversing() is public.
     */
    private function assertTrueReversal(Ledger $ledger, EntryDraft $draft): void
    {
        $target = Entry::query()->whereKey($draft->reversesEntryId())->first();
        if ($target === null || $target->ledger_id !== $ledger->getKey()) {
            throw new CannotReverse('The entry to reverse does not exist in this ledger.');
        }
        if ($target->isReversal()) {
            throw new CannotReverse('A reversal cannot itself be reversed; post the correct entry instead.');
        }

        $expected = EntryDraft::forRef('x', 'x', 'x', '2000-01-01', 'x')->reversing((string) $target->getKey());
        foreach (self::mirror($target) as $line) {
            $expected->signedLine($line);
        }
        if (! hash_equals($expected->fingerprint($ledger->base_currency), $draft->fingerprint($ledger->base_currency))) {
            throw new CannotReverse('A reversal must mirror every line of the entry it reverses.');
        }
    }

    private function write(Ledger $ledger, EntryDraft $draft, string $fingerprint): Entry
    {
        // Lock order: ledger (shared), then the number counter, then the period.
        $ledger = $this->periods->lockForPosting($ledger);
        if ($draft->reversesEntryId() !== null) {
            $this->assertTrueReversal($ledger, $draft);
        }
        $lines = $this->resolve($ledger, $draft);
        $accounts = $this->accounts($ledger, $draft, $lines);

        $number = null;
        if (config('accounting.numbering.enabled', true)) {
            $calendar = $this->periods->calendar();
            $fiscalYear = $calendar->fiscalYear($calendar->key($draft->date));
            $series = (string) config('accounting.numbering.series', 'JE');
            $number = SequenceAllocator::format($series, $fiscalYear, $this->sequences->next($ledger, $series, $fiscalYear));
        }

        $period = $this->periods->periodForPosting($ledger, $draft->date, $draft->isAdjustment());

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
            'purpose' => $draft->purpose,
            'fingerprint' => $fingerprint,
            'line_count' => count($lines),
            'is_adjustment' => $draft->isAdjustment(),
            'reverses_entry_id' => $draft->reversesEntryId(),
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor === null ? null : (string) $actor->getKey(),
            'meta' => $draft->metaData() === null ? null : json_encode($draft->metaData(), JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now(),
        ]);

        $rows = [];
        foreach ($lines as $i => $line) {
            $rows[] = [
                'entry_id' => $entryId,
                'ledger_id' => $ledger->getKey(),
                'entry_date' => $draft->date->toDateString(),
                'line_no' => $i + 1,
                'account_id' => $accounts[$line['code']]->getKey(),
                'currency' => $line['currency'],
                'amount' => $line['amount'],
                'base_amount' => $line['base'],
                'party_type' => $line['partyType'],
                'party_id' => $line['partyId'],
                'memo' => $line['memo'],
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table('accounting_lines')->insert($chunk);
        }

        return Entry::query()->findOrFail($entryId);
    }

    /**
     * @param  list<array<string, mixed>>  $lines  resolved lines
     * @return array<string, Account>
     */
    private function accounts(Ledger $ledger, EntryDraft $draft, array $lines): array
    {
        $codes = array_values(array_unique(array_map(fn (array $l) => $l['code'], $lines)));
        $accounts = Account::query()
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code')
            ->all();

        foreach ($lines as $line) {
            $account = $accounts[$line['code']] ?? null;
            if ($account === null) {
                throw new InvalidEntry("Unknown account {$line['code']}.");
            }
            if ($account->fixed_currency !== null && $account->fixed_currency !== $line['currency']) {
                throw new InvalidEntry("Account {$account->code} only takes {$account->fixed_currency} lines (got {$line['currency']}).");
            }
            if (! $account->is_postable) {
                throw new InvalidEntry("Account {$account->code} is a group account; post to one of its children.");
            }
            // A reversal must be able to undo whatever was posted, even to an
            // account archived since.
            if ($account->isArchived() && $draft->reversesEntryId() === null) {
                throw new InvalidEntry("Account {$account->code} is archived.");
            }
            if ($account->requires_party && ($line['partyId'] === null || $line['partyType'] === null)) {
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

        foreach ($lines as $line) {
            if ($line->amount === PHP_INT_MIN || $line->baseAmount === PHP_INT_MIN || ($line->amount === 0 && ! $line->baseAmount)) {
                throw new InvalidEntry('A line amount must be a non-zero integer.');
            }
            if ($line->memo !== null && mb_strlen($line->memo) > 500) {
                throw new InvalidEntry('A line memo has at most 500 characters.');
            }
        }

        $maxFuture = config('accounting.posting.max_future_days');
        if ($maxFuture !== null) {
            $limit = CarbonImmutable::parse($ledger->today()->toDateString(), 'UTC')->addDays((int) $maxFuture);
            if ($draft->date->gt($limit)) {
                throw new InvalidEntry("Entry date {$draft->date->toDateString()} is more than {$maxFuture} days ahead.");
            }
        }
    }

    /**
     * Turn draft lines into stored lines (integers only; the caller converts).
     *   1. A base-currency line's base amount is its amount. A line in another
     *      currency must carry its base amount.
     *   2. A base-currency-only entry must balance exactly.
     *   3. In an entry with other currencies, each currency is netted by a
     *      line on the trading account (accounting.exchange.trading_account):
     *      - where the currency's amounts do not net to zero, that is an
     *        exchange, and the trading line takes both its units and value;
     *      - where the amounts net to zero but the base amounts do not, that
     *        is the caller's conversion rounding: at most 1 per line, else
     *        the entry is refused (a typo must not become an exchange result).
     *
     * @return list<array{code: string, currency: string, amount: int, base: int, partyType: ?string, partyId: ?string, memo: ?string}>
     */
    private function resolve(Ledger $ledger, EntryDraft $draft): array
    {
        $baseCurrency = $ledger->base_currency;

        $trading = null;
        $tradingCode = function () use ($ledger, &$trading): string {
            return $trading ??= $this->tradingAccount($ledger);
        };

        $out = [];
        foreach ($draft->lines() as $l) {
            $currency = $l->currency ?? $baseCurrency;
            if ($currency === $baseCurrency) {
                if ($l->baseAmount !== null && $l->baseAmount !== $l->amount) {
                    throw new InvalidEntry('A base-currency line cannot carry a different base amount.');
                }
                $base = $l->amount;
            } else {
                $this->currencies->scale($currency); // must be defined
                $base = $l->baseAmount
                    ?? throw new InvalidEntry("The {$currency} line on {$l->accountCode} needs its base amount (baseAmount: ...).");
            }
            $out[] = [
                'code' => $l->accountCode === EntryDraft::TRADING ? $tradingCode() : $l->accountCode,
                'currency' => $currency, 'amount' => $l->amount, 'base' => $base,
                'partyType' => $l->partyType, 'partyId' => $l->partyId, 'memo' => $l->memo,
            ];
        }

        $groups = [];
        $baseTotal = 0;
        $foreignLines = 0;
        foreach ($out as $line) {
            $g = &$groups[$line['currency']];
            $g['amount'] = self::add($g['amount'] ?? 0, $line['amount']);
            $g['base'] = self::add($g['base'] ?? 0, $line['base']);
            $g['lines'] = ($g['lines'] ?? 0) + 1;
            unset($g);
            $baseTotal = self::add($baseTotal, $line['base']);
            $foreignLines += $line['currency'] === $baseCurrency ? 0 : 1;
        }

        $unbalancedUnits = array_keys(array_filter($groups, fn ($g) => $g['amount'] !== 0));
        if (count($unbalancedUnits) === 1) {
            // Units moving in one currency only is not an exchange: an error.
            $c = $unbalancedUnits[0];
            throw new InvalidEntry("Debits and credits in {$c} differ by {$groups[$c]['amount']}; an entry must balance.");
        }
        // The caller's own lines must balance in value; only conversion
        // rounding (1 per foreign line) is tolerated. Otherwise a mistyped
        // value would be absorbed by the trading account as FX profit.
        if (abs($baseTotal) > $foreignLines) {
            throw new InvalidEntry(
                "Base amounts differ by {$baseTotal}; an entry must balance in the base currency "
                .'(a realized exchange difference goes on ->exchangeGain() / ->exchangeLoss()).',
            );
        }

        foreach ($groups as $currency => $g) {
            if ($g['amount'] === 0 && $g['base'] === 0) {
                continue;
            }
            if ($g['amount'] === 0 && abs($g['base']) > $g['lines']) {
                throw new InvalidEntry(
                    "The {$currency} lines net to zero but their base amounts differ by {$g['base']}; "
                    .'allocate the conversion so base amounts balance (rounding of 1 per line is absorbed), '
                    .'or record a realized difference with ->exchangeGain() / ->exchangeLoss().',
                );
            }
            $out[] = [
                'code' => $tradingCode(), 'currency' => $currency, 'amount' => -$g['amount'], 'base' => -$g['base'],
                'partyType' => null, 'partyId' => null,
                'memo' => $g['amount'] === 0 ? 'Currency rounding' : 'Currency trading',
            ];
        }

        if (count($out) > self::MAX_LINES) {
            throw new InvalidEntry('An entry has at most '.self::MAX_LINES.' lines; split it.');
        }
        $max = config('accounting.posting.max_line_amount');
        foreach ($out as $line) {
            if ($line['base'] === 0 && $line['amount'] === 0) {
                throw new InvalidEntry('A line needs a non-zero amount.');
            }
            if ($max !== null && abs($line['base']) > (int) $max) {
                throw new InvalidEntry("Line amount {$line['base']} exceeds the configured maximum ({$max}).");
            }
        }

        return $out;
    }

    /** The configured trading account, checked to be usable for every currency. */
    private function tradingAccount(Ledger $ledger): string
    {
        $code = (string) (config('accounting.exchange.trading_account')
            ?: throw new InvalidEntry('This entry needs accounting.exchange.trading_account configured.'));
        $account = Account::query()->where('ledger_id', $ledger->getKey())->where('code', $code)->first();
        if ($account === null || ! $account->is_postable || $account->fixed_currency !== null
            || $account->requires_party || $account->isArchived()) {
            throw new InvalidEntry("Trading account {$code} must exist in this ledger, be postable, take every currency, need no party and not be archived.");
        }

        return $code;
    }

    private static function add(int $a, int $b): int
    {
        $sum = $a + $b;
        if (! is_int($sum)) {
            throw new InvalidEntry('Line amounts overflow a 64-bit integer.');
        }

        return $sum;
    }

    private function find(Ledger $ledger, EntryDraft $draft): ?Entry
    {
        return Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', $draft->sourceType)
            ->where('source_id', $draft->sourceId)
            ->where('purpose', $draft->purpose)
            ->first();
    }

    private function replay(Entry $existing, string $fingerprint): Entry
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw new IdempotencyConflict(
                "{$existing->source_type}#{$existing->source_id} ({$existing->purpose}) was already posted "
                ."as entry {$existing->getKey()} with different lines.",
            );
        }

        return $existing;
    }
}
