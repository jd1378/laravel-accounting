<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Holds;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * A reversal is the exact mirror of its original, transfer by transfer (each
 * with its sides swapped: same accounts, parties, currency, amounts and
 * kind), is dated on or after it, and is never itself reversed. Year-end
 * closes and hold entries are never reversed either (Poster::reverse()
 * refuses them). An entry is flagged a reversal exactly when it names what
 * it reverses (the CHECK that SQLite lacks).
 */
final class ReversalsMirrorOriginals implements Invariant
{
    public function name(): string
    {
        return 'reversals_mirror_originals';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        $flags = $db->table('accounting_entries')
            ->where('ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('reverses_entry_id')
                    ->where(fn ($q) => $q->where('is_reversal', true)->orWhereNotNull('reversed_is_reversal')))
                ->orWhere(fn ($q) => $q->whereNotNull('reverses_entry_id')
                    ->where(fn ($q) => $q->where('is_reversal', false)->orWhereNull('reversed_is_reversal')->orWhere('reversed_is_reversal', true))))
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('id');
        yield from $this->list($ledger, $flags, 'has reversal flags that disagree with reverses_entry_id', 'entries with inconsistent reversal flags');

        $chained = $db->table('accounting_entries as r')
            ->join('accounting_entries as o', 'o.id', '=', 'r.reverses_entry_id')
            ->where('r.ledger_id', $ledger->getKey())
            ->whereNotNull('o.reverses_entry_id')
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('r.id');
        yield from $this->list($ledger, $chained, 'reverses a reversal', 'reversals of reversals');

        $final = $db->table('accounting_entries as r')
            ->join('accounting_entries as o', 'o.id', '=', 'r.reverses_entry_id')
            ->where('r.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q->where('o.source_type', Poster::FISCAL_YEAR_SOURCE)->orWhereIn('o.purpose', [Holds::PLACE, Holds::END]))
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('r.id');
        yield from $this->list($ledger, $final, 'reverses a year-end close or a hold entry, which are never reversed', 'reversals of year-end closes or hold entries');

        $foreign = $db->table('accounting_entries as r')
            ->leftJoin('accounting_entries as o', fn ($j) => $j->on('o.id', '=', 'r.reverses_entry_id')->on('o.ledger_id', '=', 'r.ledger_id'))
            ->where('r.ledger_id', $ledger->getKey())
            ->whereNotNull('r.reverses_entry_id')
            ->whereNull('o.id')
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('r.id');
        yield from $this->list($ledger, $foreign, 'reverses an entry outside this ledger', 'reversals of entries outside this ledger');

        $early = $db->table('accounting_entries as r')
            ->join('accounting_entries as o', 'o.id', '=', 'r.reverses_entry_id')
            ->where('r.ledger_id', $ledger->getKey())
            ->whereColumn('r.entry_date', '<', 'o.entry_date')
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('r.id');
        yield from $this->list($ledger, $early, 'is dated before the entry it reverses', 'reversals dated before their original');

        // Each original transfer, sides swapped, counts +1; each reversal
        // transfer counts -1. Any row left over is not mirrored.
        $rows = fn (string $entryColumn, string $d, string $c, int $n) => $db->table('accounting_entries as r')
            // Same ledger: an original elsewhere leaves this reversal unmatched.
            ->join('accounting_transfers as t', fn ($j) => $j->on('t.entry_id', '=', "r.{$entryColumn}")->on('t.ledger_id', '=', 'r.ledger_id'))
            ->where('r.ledger_id', $ledger->getKey())
            ->whereNotNull('r.reverses_entry_id')
            ->selectRaw("r.id as rid, t.{$d}_account_id as d, t.{$d}_party_type as dt, t.{$d}_party_id as di,
                t.{$c}_account_id as c, t.{$c}_party_type as ct, t.{$c}_party_id as ci,
                t.currency, t.amount, t.base_amount, t.kind, {$n} as n");
        $unmatched = $db->query()
            ->fromSub($rows('reverses_entry_id', 'credit', 'debit', 1)->unionAll($rows('id', 'debit', 'credit', -1)), 'm')
            ->groupBy('rid', 'd', 'dt', 'di', 'c', 'ct', 'ci', 'currency', 'amount', 'base_amount', 'kind')
            ->havingRaw('sum(n) <> 0')
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('rid');
        foreach ($unmatched->take(Breach::LIST_LIMIT)->unique() as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "reversal {$id} is not the mirror of its original", ['entry_id' => $id]);
        }
        if ($unmatched->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'unmatched reversal rows');
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, string>  $ids  at most LIST_LIMIT + 1
     * @return iterable<Breach>
     */
    private function list(Ledger $ledger, \Illuminate\Support\Collection $ids, string $what, string $plural): iterable
    {
        foreach ($ids->take(Breach::LIST_LIMIT) as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "entry {$id} {$what}", ['entry_id' => $id]);
        }
        if ($ids->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), $plural);
        }
    }
}
