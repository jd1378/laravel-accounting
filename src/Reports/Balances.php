<?php

namespace Jd1378\Accounting\Reports;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Dates;
use Jd1378\Accounting\Support\Ints;

/**
 * Balances are derived, never stored: closed-period totals (immutable, so
 * never stale) plus the transfers dated after the last hard close. Every
 * read goes through the accounting_transfer_sides view: each transfer seen
 * from its debit side (+) and its credit side (-).
 */
final class Balances
{
    public const YEAR_END_PURPOSE = 'year_end_close';

    /**
     * An account's balance in one currency, at the end of $asOf (default: all
     * time, future-dated rows included), for one party or (null) for all
     * parties and the rows without one together. $currency defaults to the
     * account's fixed currency, else the ledger's base currency. A
     * DateTimeInterface counts by its own wall date: give it in the ledger's timezone.
     */
    public function of(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null, ?string $currency = null): Balance
    {
        self::assertPostable($account);
        $currency ??= $account->fixed_currency ?? $account->ledger->base_currency;
        $day = $asOf === null ? null : self::day($asOf);
        $only = self::party($party);

        // Units and base from the same statements, so they describe one moment.
        [$units, $base] = $this->sums($account->ledger_id, $day, [$account->getKey()], $only, $currency)[$account->getKey()] ?? [0, 0];

        return new Balance($currency, $account->natural($units), $account->natural($base));
    }

    /**
     * One Balance per currency the account holds units or value in, by code.
     *
     * @return list<Balance>
     */
    public function all(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): array
    {
        self::assertPostable($account);
        $currencies = AccountingDb::connection()->table('accounting_transfer_sides')
            ->where('account_id', $account->getKey())
            ->distinct()->orderBy('currency')->pluck('currency');
        $out = [];
        foreach ($currencies as $currency) {
            $balance = $this->of($account, $asOf, $party, (string) $currency);
            if ($balance->amount !== 0 || $balance->baseAmount !== 0) {
                $out[] = $balance;
            }
        }

        return $out;
    }

    /** The account's value in the base currency, across every currency it holds. */
    public function base(Account $account, DateTimeInterface|string|null $asOf = null, ?Model $party = null): int
    {
        self::assertPostable($account);
        $net = $this->net($account->ledger_id, $asOf === null ? null : self::day($asOf), [$account->getKey()], self::party($party), null, false);

        return $account->natural($net[$account->getKey()] ?? 0);
    }

    /**
     * The lowest natural units of exactly one (account, currency, party)
     * balance at the end of $fromDay or of any later day with rows, where a
     * null party means the rows without a party (not "every party"): the
     * never_negative check. @internal
     */
    public function lowestUnitsFrom(Account $account, string $currency, ?string $partyType, ?string $partyId, string $fromDay): int
    {
        $running = $this->net($account->ledger_id, $fromDay, [$account->getKey()], [$partyType, $partyId], $currency, true)[$account->getKey()] ?? 0;
        $lowest = $account->natural($running);

        $later = AccountingDb::connection()->table('accounting_transfer_sides')
            ->where('account_id', $account->getKey())
            ->where('currency', $currency)
            ->where('entry_date', '>', $fromDay)
            ->when($partyId === null, fn ($q) => $q->whereNull('party_id'), fn ($q) => $q->where('party_type', $partyType)->where('party_id', $partyId))
            ->groupBy('entry_date')
            ->orderBy('entry_date')
            ->selectRaw('entry_date, sum(amount) as units')
            ->get();
        foreach ($later as $r) {
            $running = Ints::add($running, Ints::fromDb($r->units));
            $lowest = min($lowest, $account->natural($running));
        }

        return $lowest;
    }

    public function trialBalance(Ledger $ledger, DateTimeInterface|string|null $asOf = null): TrialBalance
    {
        $net = $this->net($ledger->getKey(), $asOf === null ? null : self::day($asOf), null, null, null, false);

        $rows = [];
        foreach (Account::query()->where('ledger_id', $ledger->getKey())->orderBy('code')->get() as $a) {
            $n = $net[$a->getKey()] ?? 0;
            if ($n !== 0) {
                $rows[] = new TrialBalanceRow($a->getKey(), $a->code, $a->name, $a->type, $n, $a->contra, $a->parent_id);
            }
        }

        return new TrialBalance($rows);
    }

    /**
     * Revenue and expense accounts over [$from, $to] (inclusive), in the
     * base currency, leaving out the year-end closing entries (otherwise a
     * closed year would show zero).
     */
    public function incomeStatement(Ledger $ledger, DateTimeInterface|string $from, DateTimeInterface|string $to): IncomeStatement
    {
        self::range($from, $to);
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_entries as e', 'e.id', '=', 's.entry_id')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->whereIn('a.type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where('s.entry_date', '>=', self::day($from))
            ->where('s.entry_date', '<=', self::day($to))
            ->where('e.source_type', '<>', Poster::FISCAL_YEAR_SOURCE)
            ->groupBy('s.account_id')
            ->selectRaw('s.account_id as account_id, sum(s.base_amount) as net')
            ->pluck('net', 'account_id');

        $out = [];
        foreach (Account::query()->whereKey($rows->keys()->all())->orderBy('code')->get() as $a) {
            $n = Ints::fromDb($rows[$a->getKey()]);
            if ($n !== 0) {
                $out[] = new TrialBalanceRow($a->getKey(), $a->code, $a->name, $a->type, $n, $a->contra, $a->parent_id);
            }
        }

        return new IncomeStatement($out);
    }

    /**
     * An account's movements between two dates (inclusive) with a running
     * balance, oldest first.
     *
     * Lines: one per entry by default, so an invoice with 20 revenue lines
     * shows once, with the accounts on the other side of the entry as
     * counter-accounts. An entry that nets to zero on the account (in the
     * statement's amounts) is left out: in base amounts, that includes a
     * conversion between two currencies within the account. $detailed gives
     * one line per line as written (per side, currency, party and memo),
     * whatever pairing stored it, with the same counter-accounts.
     *
     * Amounts: $currency defaults like balance(): the account's fixed
     * currency, so the last running balance is balance()->amount. On an
     * account without one, null reads base amounts across currencies (as
     * baseBalance()); pass a code for that currency's units.
     *
     * Paging: streams in keyset pages of 500, oldest first. Memory stays
     * flat, and an entry committed mid-stream is never shown twice, but each
     * page reads the whole remaining range again: keep the range short on
     * busy accounts (a month). Each page is its own read, so an entry
     * committed mid-stream that sorts at or before the last row streamed is
     * left out (and the last running balance then differs from balance()): a
     * backdated one, and also one dated on the cursor's date whose id (a
     * ULID made before it committed) sorts below the cursor's. For one
     * consistent statement, enumerate it inside a REPEATABLE READ transaction.
     *
     * @return LazyCollection<int, StatementLine>
     */
    public function statement(
        Account $account,
        DateTimeInterface|string $from,
        DateTimeInterface|string $to,
        ?Model $party = null,
        ?string $currency = null,
        bool $detailed = false,
    ): LazyCollection {
        [$fromDay, $toDay] = self::range($from, $to);
        self::assertPostable($account);
        self::party($party); // refuse an unsaved party now, not on enumeration
        $currency ??= $account->fixed_currency;
        // Read when the rows are, so a backdated entry committed in between
        // is in both or in neither. Nothing is dated before 0001-01-01.
        $opening = function () use ($fromDay, $account, $party, $currency): int {
            if ($fromDay === '0001-01-01') {
                return 0;
            }
            $before = CarbonImmutable::parse($fromDay, 'UTC')->subDay()->toDateString();

            return $currency === null ? $this->base($account, $before, $party) : $this->of($account, $before, $party, $currency)->amount;
        };
        $column = $currency === null ? 's.base_amount' : 's.amount';
        $partyType = $party?->getMorphClass();
        $partyId = $party === null ? null : (string) $party->getKey();

        $db = AccountingDb::connection();
        $rows = $db->table('accounting_transfer_sides as s')
            ->join('accounting_entries as e', 'e.id', '=', 's.entry_id')
            ->where('s.account_id', $account->getKey())
            ->where('s.entry_date', '>=', $fromDay)
            ->where('s.entry_date', '<=', $toDay);
        if ($currency !== null) {
            $rows->where('s.currency', $currency);
        }
        if ($partyId !== null) {
            $rows->where('s.party_type', $partyType)->where('s.party_id', $partyId);
        }

        if ($detailed) {
            // A written line may be stored over several transfers: its sides
            // summed back per side, currency, party and memo are the line.
            $keys = ['entry_date', 'entry_id', 'seq', 'side'];
            $rows->groupBy('s.entry_date', 's.entry_id', 's.side', 's.currency', 's.party_type', 's.party_id', 's.memo', 'e.number', 'e.description')
                ->select(['s.entry_date', 's.entry_id', 's.side', 'e.number', 'e.description', 's.memo'])
                ->selectRaw("min(s.seq) as seq, sum({$column}) as net");
        } else {
            $keys = ['entry_date', 'entry_id'];
            $rows->groupBy('s.entry_id', 's.entry_date', 'e.number', 'e.description')
                ->select(['s.entry_date', 's.entry_id', 'e.number', 'e.description'])
                ->selectRaw("sum({$column}) as net");
        }
        // Grouped first, so the keyset below compares whole lines.
        $query = $db->query()->fromSub($rows, 's')->select('s.*');
        foreach ($keys as $k) {
            $query->orderBy("s.{$k}");
        }

        $accountId = $account->getKey();

        return LazyCollection::make(function () use ($query, $keys, $opening, $account, $detailed, $accountId, $currency) {
            $running = $opening();
            $after = null;
            do {
                // A fresh query per page, continuing after the last row seen:
                // offsets would skip or repeat rows when entries are posted
                // mid-stream, and would carry over between enumerations.
                $page = clone $query;
                if ($after !== null) {
                    self::after($page, $keys, $after);
                }
                $chunk = $page->limit(500)->get();
                if ($chunk->isNotEmpty()) {
                    $last = $chunk->last();
                    $after = array_map(fn (string $k) => $last->{$k}, $keys);
                }
                $counters = $this->counterAccounts($accountId, $chunk->pluck('entry_id')->unique()->values()->all());
                foreach ($chunk as $r) {
                    $net = Ints::fromDb($r->net);
                    if ($net === 0 && ! $detailed) {
                        continue;
                    }
                    $running = Ints::add($running, $account->natural($net));
                    // The other side of the entry: a row's own side when
                    // detailed (its net can be 0 in units), else the net's.
                    $side = $detailed ? ($r->side === 'debit' ? 'credit' : 'debit') : ($net >= 0 ? 'credit' : 'debit');
                    yield new StatementLine(
                        CarbonImmutable::parse(substr((string) $r->entry_date, 0, 10), 'UTC'),
                        (string) $r->entry_id,
                        $r->number,
                        (string) $r->description,
                        $counters[$r->entry_id][$side] ?? [],
                        $detailed ? $r->memo : null,
                        max($net, 0),
                        $net < 0 ? Ints::neg($net) : 0,
                        $running,
                        $currency,
                    );
                }
            } while ($chunk->count() === 500);
        });
    }

    /**
     * Rows strictly after $values in the order of $keys.
     *
     * @param  list<string>  $keys
     * @param  list<mixed>  $values
     */
    private static function after(\Illuminate\Database\Query\Builder $query, array $keys, array $values): void
    {
        $query->where(function ($q) use ($keys, $values) {
            foreach ($keys as $i => $key) {
                $q->orWhere(function ($q) use ($keys, $values, $i, $key) {
                    for ($j = 0; $j < $i; $j++) {
                        $q->where("s.{$keys[$j]}", $values[$j]);
                    }
                    $q->where("s.{$key}", '>', $values[$i]);
                });
            }
        });
    }

    /**
     * Per entry, the accounts on each side other than $accountId, from the
     * whole entry (never from how lines were paired).
     *
     * @param  list<string>  $entryIds
     * @return array<string, array{debit?: list<string>, credit?: list<string>}>
     */
    private function counterAccounts(string $accountId, array $entryIds): array
    {
        $rows = AccountingDb::connection()->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->whereIn('s.entry_id', $entryIds)
            ->where('s.account_id', '<>', $accountId)
            ->distinct()
            ->orderBy('a.code')
            ->get(['s.entry_id', 's.side', 'a.code']);

        $out = [];
        foreach ($rows as $r) {
            $list = $out[$r->entry_id][$r->side] ?? [];
            if (! in_array($r->code, $list, true)) {
                $out[$r->entry_id][$r->side][] = $r->code;
            }
        }

        return $out;
    }

    /**
     * Signed (debit-positive) sums per account id: base amounts, or the
     * units of $currency ($units).
     *
     * @param  list<string>|null  $accountIds
     * @param  array{0: ?string, 1: ?string}|null  $party  null = every party; [type, id] = that
     *                                                      party; [null, null] = rows without a party
     * @return array<string, int>
     */
    public function net(string $ledgerId, ?string $asOfDay, ?array $accountIds, ?array $party, ?string $currency, bool $units): array
    {
        if ($units && $currency === null) {
            throw new InvalidArgumentException('Units are only meaningful in one currency.');
        }

        return array_map(fn (array $p) => $p[$units ? 0 : 1], $this->sums($ledgerId, $asOfDay, $accountIds, $party, $currency));
    }

    /**
     * [units, base] per account id, signed debit-positive. Units are only
     * meaningful with $currency. Closed-period totals are immutable and the
     * open rows are read in one statement, so both numbers come from the
     * same moment even while postings commit.
     *
     * @param  list<string>|null  $accountIds
     * @param  array{0: ?string, 1: ?string}|null  $party
     * @return array<string, array{0: int, 1: int}>
     */
    private function sums(string $ledgerId, ?string $asOfDay, ?array $accountIds, ?array $party, ?string $currency): array
    {
        $db = AccountingDb::connection();

        // One read of the closed periods decides both the totals and the
        // contiguity test below: a period that closes between the reads is
        // left out of the totals and seen as unclosed, never neither.
        $q = $db->table('accounting_periods')->where('ledger_id', $ledgerId)->where('status', PeriodStatus::Closed->value);
        if ($asOfDay !== null) {
            // A period is fully covered when it ends before the day after $asOf.
            $q->where('ends_before', '<=', CarbonImmutable::parse($asOfDay, 'UTC')->addDay()->toDateString());
        }
        $closed = $q->pluck('ends_before', 'id')->map(fn ($end) => substr((string) $end, 0, 10));
        $cutoff = $closed->isEmpty() ? null : $closed->max();
        $closedIds = $closed->keys()->map(fn ($id) => (string) $id)->all();

        $net = $this->rolledForward($ledgerId, $cutoff, $closedIds, $asOfDay, $accountIds, $party, $currency);

        // Roll forward only over a contiguous closed history: if a period
        // before the cutoff is not among those totals (possible after
        // out-of-order closes) and holds an entry, scan everything. Checked
        // after the read, so it sees every entry that read could have missed
        // (an entry committed into such a period in between). Periods tile
        // time, so this looks at the few unclosed periods, not at the history.
        if ($cutoff !== null && $db->table('accounting_periods as p')
            ->where('p.ledger_id', $ledgerId)
            ->whereNotIn('p.id', $closedIds)
            ->where('p.starts_on', '<', $cutoff)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('accounting_entries as e')->whereColumn('e.period_id', 'p.id'))
            ->exists()) {
            $net = $this->rolledForward($ledgerId, null, [], $asOfDay, $accountIds, $party, $currency);
        }

        return $net;
    }

    /**
     * The totals of the closed periods $closedIds (which end by $cutoff)
     * plus the rows dated from $cutoff on (every row when $cutoff is null).
     *
     * @param  list<string>  $closedIds
     * @param  list<string>|null  $accountIds
     * @param  array{0: ?string, 1: ?string}|null  $party
     * @return array<string, array{0: int, 1: int}>
     */
    private function rolledForward(string $ledgerId, ?string $cutoff, array $closedIds, ?string $asOfDay, ?array $accountIds, ?array $party, ?string $currency): array
    {
        $db = AccountingDb::connection();
        [$partyType, $partyId] = $party ?? [null, null];
        $net = [];
        // Units of several currencies add up to nothing, and their sum could
        // overflow where every real balance fits.
        $closedUnits = $currency === null ? '0' : 'sum(b.net_amount)';
        $openUnits = $currency === null ? '0' : 'sum(s.amount)';

        if ($cutoff !== null) {
            $closed = $db->table('accounting_period_balances as b')
                ->whereIn('b.period_id', $closedIds)
                ->groupBy('b.account_id')
                ->selectRaw("b.account_id as account_id, {$closedUnits} as units, sum(b.base_debit) - sum(b.base_credit) as base");
            if ($currency !== null) {
                $closed->where('b.currency', $currency);
            }
            if ($party !== null) {
                $closed->where('b.party_key', $partyId === null ? '' : "{$partyType}:{$partyId}");
            }
            if ($accountIds !== null) {
                $closed->whereIn('b.account_id', $accountIds);
            }
            foreach ($closed->get() as $r) {
                $net[(string) $r->account_id] = [Ints::fromDb($r->units), Ints::fromDb($r->base)];
            }
        }

        $open = $db->table('accounting_transfer_sides as s')
            ->where('s.ledger_id', $ledgerId)
            ->groupBy('s.account_id')
            ->selectRaw("s.account_id as account_id, {$openUnits} as units, sum(s.base_amount) as base");
        if ($cutoff !== null) {
            $open->where('s.entry_date', '>=', $cutoff);
        }
        if ($asOfDay !== null) {
            $open->where('s.entry_date', '<=', $asOfDay);
        }
        if ($accountIds !== null) {
            $open->whereIn('s.account_id', $accountIds);
        }
        if ($currency !== null) {
            $open->where('s.currency', $currency);
        }
        if ($party !== null && $partyId === null) {
            $open->whereNull('s.party_id');
        } elseif ($party !== null) {
            $open->where('s.party_type', $partyType)->where('s.party_id', $partyId);
        }
        foreach ($open->get() as $r) {
            $id = (string) $r->account_id;
            [$u, $b] = $net[$id] ?? [0, 0];
            $net[$id] = [Ints::add($u, Ints::fromDb($r->units)), Ints::add($b, Ints::fromDb($r->base))];
        }

        return $net;
    }

    /** A group account holds no rows: its balance would be a silent zero, not a total. */
    private static function assertPostable(Account $account): void
    {
        if (! $account->is_postable) {
            throw new InvalidArgumentException("Account {$account->code} is a group account and holds no rows; "
                .'reports do not roll up into it: sum its postable descendants.');
        }
    }

    /** @return array{0: string, 1: string}|null null = every party */
    private static function party(?Model $party): ?array
    {
        if ($party !== null && ! $party->exists) {
            // Its null key would match no row: a silent zero, not an answer.
            throw new InvalidArgumentException('A party must be a saved model.');
        }

        return $party === null ? null : [$party->getMorphClass(), (string) $party->getKey()];
    }

    /** @return array{0: string, 1: string} a swapped range is refused, not read as an empty report */
    private static function range(DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        [$fromDay, $toDay] = [self::day($from), self::day($to)];
        if ($fromDay > $toDay) {
            throw new InvalidArgumentException("Date range starts after it ends ({$fromDay} > {$toDay}).");
        }

        return [$fromDay, $toDay];
    }

    private static function day(DateTimeInterface|string $d): string
    {
        return Dates::ymd($d);
    }
}
