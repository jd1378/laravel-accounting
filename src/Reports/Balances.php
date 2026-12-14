<?php

namespace Jd1378\Accounting\Reports;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * Balances are derived from lines, never stored mutably. For speed they roll
 * forward from the certified totals of closed periods (immutable, so never
 * stale) and only scan lines dated after the last close.
 */
final class Balances
{
    /**
     * Natural-sign balance of an account at the end of $asOf (default: all
     * time), optionally for one party of a control account.
     */
    public function of(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int
    {
        $asOfDay = $asOf === null ? null : self::day($asOf);
        $net = $this->netByAccount($account->ledger_id, $asOfDay, [$account->getKey()], $party)[$account->getKey()] ?? 0;

        return $account->type->naturalBalance($net);
    }

    public function trialBalance(Ledger $ledger, DateTimeInterface|string|null $asOf = null): TrialBalance
    {
        $asOfDay = $asOf === null ? null : self::day($asOf);
        $net = $this->netByAccount($ledger->getKey(), $asOfDay);

        $rows = [];
        foreach (Account::query()->where('ledger_id', $ledger->getKey())->orderBy('code')->get() as $a) {
            $n = $net[$a->getKey()] ?? 0;
            if ($n !== 0) {
                $rows[] = new TrialBalanceRow($a->getKey(), $a->code, $a->name, $a->type, $n);
            }
        }

        return new TrialBalance($rows);
    }

    /**
     * Lines of an account between two dates (inclusive) with a running
     * balance, oldest first. Streams: safe on any history size.
     *
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(Account $account, DateTimeInterface|string $from, DateTimeInterface|string $to, ?Model $party = null): LazyCollection
    {
        $fromDay = self::day($from);
        $toDay = self::day($to);
        $before = CarbonImmutable::parse($fromDay, 'UTC')->subDay()->toDateString();
        $opening = $this->of($account, $before, $party);
        $type = $account->type;

        $query = AccountingDb::connection()->table('accounting_lines as l')
            ->join('accounting_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('l.account_id', $account->getKey())
            ->where('l.entry_date', '>=', $fromDay)
            ->where('l.entry_date', '<=', $toDay)
            ->orderBy('l.entry_date')->orderBy('l.entry_id')->orderBy('l.line_no')
            ->select(['l.entry_date', 'l.entry_id', 'e.number', 'e.description', 'l.memo', 'l.amount']);
        $this->whereParty($query, $party);

        return LazyCollection::make(function () use ($query, $opening, $type) {
            $running = $opening;
            foreach ($query->lazy(1000) as $r) {
                $amount = (int) $r->amount;
                $running += $type->naturalBalance($amount);
                yield new StatementLine(
                    CarbonImmutable::parse(substr((string) $r->entry_date, 0, 10), 'UTC'),
                    (string) $r->entry_id,
                    $r->number,
                    (string) $r->description,
                    $r->memo,
                    max($amount, 0),
                    max(-$amount, 0),
                    $running,
                );
            }
        });
    }

    /**
     * Signed (debit-positive) sums per account id.
     *
     * @param  list<string>|null  $accountIds
     * @return array<string, int>
     */
    public function netByAccount(string $ledgerId, ?string $asOfDay = null, ?array $accountIds = null, ?Model $party = null): array
    {
        $db = AccountingDb::connection();
        $net = [];

        // Closed-period totals carry no party dimension, so a party balance
        // always scans.
        $cutoff = null;
        if ($party === null) {
            $q = $db->table('accounting_periods')
                ->where('ledger_id', $ledgerId)
                ->where('status', PeriodStatus::Closed->value);
            if ($asOfDay !== null) {
                // ends_on is exclusive: a period is fully covered when it ends
                // by the day after $asOf.
                $q->where('ends_on', '<=', CarbonImmutable::parse($asOfDay, 'UTC')->addDay()->toDateString());
            }
            $end = $q->max('ends_on');
            $cutoff = $end === null ? null : substr((string) $end, 0, 10);

            // Roll forward only over a contiguous closed history: if any
            // entry before the cutoff sits in a still-open period (possible
            // when periods were closed out of order), scan everything.
            if ($cutoff !== null && $db->table('accounting_entries as e')
                ->join('accounting_periods as p', 'p.id', '=', 'e.period_id')
                ->where('e.ledger_id', $ledgerId)
                ->where('p.status', PeriodStatus::Open->value)
                ->where('e.entry_date', '<', $cutoff)
                ->exists()) {
                $cutoff = null;
            }
        }

        if ($cutoff !== null) {
            $closed = $db->table('accounting_period_balances as b')
                ->join('accounting_periods as p', 'p.id', '=', 'b.period_id')
                ->where('p.ledger_id', $ledgerId)
                ->where('p.status', PeriodStatus::Closed->value)
                ->where('p.ends_on', '<=', $cutoff)
                ->groupBy('b.account_id')
                ->selectRaw('b.account_id as account_id, sum(b.debit_total) - sum(b.credit_total) as net');
            if ($accountIds !== null) {
                $closed->whereIn('b.account_id', $accountIds);
            }
            foreach ($closed->get() as $r) {
                $net[(string) $r->account_id] = Ints::fromDb($r->net);
            }
        }

        $open = $db->table('accounting_lines as l')
            ->where('l.ledger_id', $ledgerId)
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id as account_id, sum(l.amount) as net');
        if ($cutoff !== null) {
            $open->where('l.entry_date', '>=', $cutoff);
        }
        if ($asOfDay !== null) {
            $open->where('l.entry_date', '<=', $asOfDay);
        }
        if ($accountIds !== null) {
            $open->whereIn('l.account_id', $accountIds);
        }
        $this->whereParty($open, $party);
        foreach ($open->get() as $r) {
            $id = (string) $r->account_id;
            $net[$id] = ($net[$id] ?? 0) + Ints::fromDb($r->net);
        }

        return $net;
    }

    private function whereParty($query, ?Model $party): void
    {
        if ($party !== null) {
            $query->where('l.party_type', $party->getMorphClass())
                ->where('l.party_id', (string) $party->getKey());
        }
    }

    private static function day(DateTimeInterface|string $d): string
    {
        $ymd = $d instanceof DateTimeInterface ? $d->format('Y-m-d') : $d;
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) ? CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC') : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $ymd) {
            throw new InvalidArgumentException("Expected a Y-m-d date (got {$ymd}).");
        }

        return $ymd;
    }
}
