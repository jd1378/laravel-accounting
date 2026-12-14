<?php

namespace Jd1378\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Posting\ResolvedLine;
use Jd1378\Accounting\Posting\SystemEntry;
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
     * Bring every revaluable account's base amount, per currency and party,
     * to what $toBaseAmount says its balance in that currency is worth on
     * $date. The difference goes to the currency trading account, whose base
     * balance is the exchange result. The rate stays in your code:
     *
     *   fn (Account $account, string $currency, int $amount): int  // signed in, signed out
     */
    public function revalue(Ledger $ledger, DateTimeInterface|string $date, callable $toBaseAmount, ?Model $actor = null): ?Entry
    {
        $day = self::day($date);

        return $this->locked($ledger, fn () => $this->revalueLocked($ledger, $day, $toBaseAmount, $actor));
    }

    private function revalueLocked(Ledger $ledger, string $day, callable $toBaseAmount, ?Model $actor): ?Entry
    {
        $later = Entry::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('source_type', Poster::REVALUATION_SOURCE)
            ->where('entry_date', '>', $day)
            ->value('entry_date');
        if ($later !== null) {
            // An earlier revaluation would shift the book values a later one
            // already brought to target.
            throw new InvalidEntry("A revaluation dated {$later} exists; revalue on or after it.");
        }

        $exchange = $this->exchangeAccountCode();
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->where('a.revaluable', true)
            ->where('a.code', '<>', $exchange)
            ->where('s.currency', '<>', $ledger->base_currency)
            ->where('s.entry_date', '<=', $day)
            ->groupBy('s.account_id', 'a.code', 's.currency', 's.party_type', 's.party_id')
            ->selectRaw('s.account_id as account_id, a.code as code, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.amount) as amount, sum(s.base_amount) as base_amount')
            ->get();

        $accounts = Account::query()->whereKey($rows->pluck('account_id')->unique()->all())->get()->keyBy('id');
        $lines = [];
        $toExchange = [];
        foreach ($rows as $r) {
            $target = $toBaseAmount($accounts[$r->account_id], (string) $r->currency, Ints::fromDb($r->amount));
            if (! is_int($target)) {
                throw new InvalidEntry('The revaluation callback must return an integer base amount.');
            }
            $diff = $target - Ints::fromDb($r->base_amount);
            if (! is_int($diff)) {
                throw new InvalidEntry('Revaluation difference overflows a 64-bit integer.');
            }
            if ($diff !== 0) {
                $lines[] = new ResolvedLine($r->code, (string) $r->currency, 0, $diff, $r->party_type, $r->party_id, 'Revaluation', TransferKind::Revaluation);
                $toExchange[$r->currency] = ($toExchange[$r->currency] ?? 0) - $diff;
            }
        }
        // One exchange line per currency: the account never meets itself.
        foreach ($toExchange as $currency => $base) {
            if ($base !== 0) {
                $lines[] = new ResolvedLine($exchange, (string) $currency, 0, $base, null, null, 'Revaluation', TransferKind::Revaluation);
            }
        }

        return $this->post($ledger, Poster::REVALUATION_SOURCE, "{$ledger->getKey()}:{$day}", 'revaluation', $day, "Currency revaluation {$day}", $lines, $actor);
    }

    /**
     * Post the year-end close: move every revenue and expense base balance
     * (per currency and party) into the retained earnings account, dated on
     * the last day of the year. It locks no period; income statements leave
     * these entries out.
     * Years close in order: a year whose predecessor has unclosed revenue or
     * expenses is refused (closing it would sweep the earlier year too).
     */
    public function postYearEndClose(Ledger $ledger, string $fiscalYear, string $retainedEarnings, ?Model $actor = null): ?Entry
    {
        return $this->locked($ledger, fn () => $this->closeYearLocked($ledger, $fiscalYear, $retainedEarnings, $actor));
    }

    private function closeYearLocked(Ledger $ledger, string $fiscalYear, string $retainedEarningsCode, ?Model $actor): ?Entry
    {
        $retained = $ledger->account($retainedEarningsCode);
        if ($retained->type !== AccountType::Equity || $retained->fixed_currency !== null || $retained->parties === PartyRule::Required) {
            throw new InvalidEntry('Retained earnings must be an equity account open to every currency, without parties.');
        }

        [$start, $end] = $this->calendar->fiscalYearBounds($fiscalYear);
        $endDay = $end->toDateString();

        // Years close in order: anything still on revenue or expense accounts
        // from before this year belongs to an earlier, unclosed year. (A year
        // with nothing to close, e.g. an idle one, needs no closing entry.)
        $unclosed = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where('s.entry_date', '<', $start->toDateString())
            ->groupBy('s.account_id', 's.currency', 's.party_type', 's.party_id')
            ->havingRaw('sum(s.base_amount) <> 0')
            ->selectRaw('1')
            ->exists();
        if ($unclosed) {
            $previous = (string) ((int) $fiscalYear - 1);
            throw new InvalidEntry("Close fiscal year {$previous} (and any earlier year) before {$fiscalYear}.");
        }
        $lastDay = $end->subDay()->toDateString();

        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where('s.entry_date', '<', $endDay)
            ->groupBy('a.code', 's.currency', 's.party_type', 's.party_id')
            ->selectRaw('a.code as code, s.currency as currency, s.party_type as party_type, s.party_id as party_id, sum(s.base_amount) as base_amount')
            ->get();

        $lines = [];
        $toRetained = [];
        foreach ($rows as $r) {
            $value = Ints::fromDb($r->base_amount);
            if ($value === 0) {
                continue;
            }
            $lines[] = $this->valueLine($ledger, $r->code, (string) $r->currency, -$value, $r->party_type, $r->party_id);
            $toRetained[$r->currency] = ($toRetained[$r->currency] ?? 0) + $value;
            if (! is_int($toRetained[$r->currency])) {
                throw new InvalidEntry('Year-end totals overflow a 64-bit integer.');
            }
        }
        foreach ($toRetained as $currency => $value) {
            if ($value !== 0) {
                $lines[] = $this->valueLine($ledger, $retainedEarningsCode, (string) $currency, $value, null, null);
            }
        }

        return $this->post($ledger, Poster::FISCAL_YEAR_SOURCE, "{$ledger->getKey()}:{$fiscalYear}", Balances::YEAR_END_PURPOSE, $lastDay, "Close fiscal year {$fiscalYear}", $lines, $actor);
    }

    /**
     * Read balances and post under the ledger's exclusive lock: no posting
     * can land between the computation and the entry built from it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(Ledger $ledger, callable $work): mixed
    {
        return AccountingDb::connection()->transaction(function () use ($ledger, $work) {
            Ledger::query()->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();

            return $work();
        });
    }

    /**
     * A closing line: moves base amount only; amounts in other currencies
     * stay where they are (a base-currency line moves both, as they are equal).
     */
    private function valueLine(Ledger $ledger, string $code, string $currency, int $value, ?string $partyType, ?string $partyId): ResolvedLine
    {
        return new ResolvedLine($code, $currency, $currency === $ledger->base_currency ? $value : 0, $value,
            $partyType, $partyId, null, TransferKind::Closing);
    }

    private function exchangeAccountCode(): string
    {
        return (string) (config('accounting.exchange.account')
            ?: throw new InvalidEntry('Revaluation needs accounting.exchange.account configured.'));
    }

    /**
     * First run: purpose "$purpose". Later runs, when something is left:
     * "$purpose:2", "$purpose:3"... An unchanged re-run (or a retry) posts nothing.
     *
     * @param  list<ResolvedLine>  $lines
     */
    private function post(Ledger $ledger, string $sourceType, string $sourceId, string $purpose, string $day, string $description, array $lines, ?Model $actor): ?Entry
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

        return $this->poster->postSystem($ledger, new SystemEntry(
            $sourceType,
            $sourceId,
            $n === 0 ? $purpose : "{$purpose}:".($n + 1),
            CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC'),
            $description,
            lines: $lines,
            adjusting: true,
            actor: $actor,
        ));
    }

    private static function day(DateTimeInterface|string $d): string
    {
        $ymd = $d instanceof DateTimeInterface ? $d->format('Y-m-d') : $d;
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) ? CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC') : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException("Expected a Y-m-d date (got {$ymd}).");
        }

        return $ymd;
    }
}
