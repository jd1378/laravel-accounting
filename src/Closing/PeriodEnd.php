<?php

namespace Jd1378\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Posting\DraftLine;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * Period-end adjustments built from balances: foreign-currency revaluation
 * and the fiscal year-end close. Both post as adjustments (so they reach a
 * soft-closed period) and both are re-runnable: a run posts only what is
 * still left to adjust, as a supplementary entry, and nothing when nothing
 * is left.
 */
final class PeriodEnd
{
    public function __construct(
        private readonly Poster $poster,
        private readonly PeriodCalendar $calendar,
    ) {
    }

    /**
     * Bring every `revalue` account's functional value, per currency and
     * party, to what $valueOf says its foreign balance is worth on $date.
     * The difference goes to the currency trading account, whose functional
     * balance is the FX result. The rate stays in your code:
     *
     *   fn (Account $account, string $currency, int $units): int  // signed in, signed out
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $valueOf, ?Model $actor = null): ?Entry
    {
        $day = self::day($date);
        $trading = (string) (config('accounting.fx.trading_account')
            ?: throw new InvalidEntry('Revaluation needs accounting.fx.trading_account configured.'));

        $rows = AccountingDb::connection()->table('accounting_lines as l')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.ledger_id', $ledger->getKey())
            ->where('a.revalue', true)
            ->where('l.currency', '<>', $ledger->currency)
            ->where('l.entry_date', '<=', $day)
            ->groupBy('l.account_id', 'a.code', 'l.currency', 'l.party_type', 'l.party_id')
            ->selectRaw('l.account_id, a.code, l.currency, l.party_type, l.party_id, sum(l.amount_fx) as units, sum(l.amount) as book')
            ->get();

        $accounts = Account::query()->whereKey($rows->pluck('account_id')->unique()->all())->get()->keyBy('id');
        $lines = [];
        foreach ($rows as $r) {
            $units = Ints::fromDb($r->units);
            $target = $valueOf($accounts[$r->account_id], (string) $r->currency, $units);
            if (! is_int($target)) {
                throw new InvalidEntry('The revaluation callback must return an integer functional amount.');
            }
            $diff = $target - Ints::fromDb($r->book);
            if ($diff !== 0) {
                $lines[] = new DraftLine($r->code, 0, $r->party_type, $r->party_id, 'Revaluation', $r->currency, $diff);
                $lines[] = new DraftLine($trading, 0, null, null, 'Revaluation', $r->currency, -$diff);
            }
        }

        return $this->post($ledger, 'accounting_revaluation', "{$ledger->getKey()}:{$day}", 'revaluation', $day, "Currency revaluation {$day}", $lines, $actor);
    }

    /**
     * Close a fiscal year: move every revenue and expense balance (per
     * currency and party) into the retained earnings account, dated on the
     * last day of the year. Income statements leave these entries out.
     */
    public function closeYear(Ledger $ledger, string $fiscalYear, string $retainedEarningsCode, ?Model $actor = null): ?Entry
    {
        $retained = $ledger->account($retainedEarningsCode);
        if ($retained->type !== AccountType::Equity || $retained->currency !== null || $retained->requires_party) {
            throw new InvalidEntry('Retained earnings must be an equity account open to every currency, without parties.');
        }

        [, $end] = $this->calendar->fiscalYearBounds($fiscalYear);
        $endDay = $end->toDateString();
        $lastDay = $end->subDay()->toDateString();

        $rows = AccountingDb::connection()->table('accounting_lines as l')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where('l.entry_date', '<', $endDay)
            ->groupBy('a.code', 'l.currency', 'l.party_type', 'l.party_id')
            ->selectRaw('a.code, l.currency, l.party_type, l.party_id, sum(l.amount) as value')
            ->get();

        $lines = [];
        $toRetained = [];
        foreach ($rows as $r) {
            $value = Ints::fromDb($r->value);
            if ($value === 0) {
                continue;
            }
            $lines[] = $this->valueLine($ledger, $r->code, (string) $r->currency, -$value, $r->party_type, $r->party_id);
            $toRetained[$r->currency] = ($toRetained[$r->currency] ?? 0) + $value;
        }
        foreach ($toRetained as $currency => $value) {
            if ($value !== 0) {
                $lines[] = $this->valueLine($ledger, $retainedEarningsCode, (string) $currency, $value, null, null);
            }
        }

        return $this->post($ledger, 'accounting_fiscal_year', "{$ledger->getKey()}:{$fiscalYear}", Balances::YEAR_END_ROLE, $lastDay, "Close fiscal year {$fiscalYear}", $lines, $actor);
    }

    /** A line that moves only functional value (foreign units stay where they are). */
    private function valueLine(Ledger $ledger, string $code, string $currency, int $value, ?string $partyType, ?string $partyId): DraftLine
    {
        return $currency === $ledger->currency
            ? new DraftLine($code, $value, $partyType, $partyId, null, $currency, $value)
            : new DraftLine($code, 0, $partyType, $partyId, null, $currency, $value);
    }

    /**
     * First run: role "$role". Later runs, when something is left: "$role:2",
     * "$role:3"... An unchanged re-run (or a retry) posts nothing.
     *
     * @param  list<DraftLine>  $lines
     */
    private function post(Ledger $ledger, string $sourceType, string $sourceId, string $role, string $day, string $description, array $lines, ?Model $actor): ?Entry
    {
        $previous = Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->orderBy('created_at')->orderBy('id')
            ->get();

        if ($lines === []) {
            return $previous->last();
        }

        $n = $previous->count();
        $draft = EntryDraft::forRef($sourceType, $sourceId, $n === 0 ? $role : "{$role}:".($n + 1), $day, $description)
            ->asAdjustment()
            ->by($actor);
        foreach ($lines as $line) {
            $draft->signedLine($line);
        }

        return $this->poster->post($ledger, $draft);
    }

    private static function day(DateTimeInterface|string $d): string
    {
        return $d instanceof DateTimeInterface
            ? $d->format('Y-m-d')
            : CarbonImmutable::createFromFormat('!Y-m-d', $d, 'UTC')->toDateString();
    }
}
