<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Reports\Balances;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Every entry has all its transfers (at least one) in its own ledger,
 * numbered 1 to their count, and every transfer is well-formed: amounts >= 0, not both zero, the ledger's base currency,
 * base = amount in the base currency, a party type exactly when a party id,
 * not the same account and party on both sides, a known kind. On
 * PostgreSQL and MySQL these are CHECK constraints and foreign keys; on
 * SQLite this is the only check.
 *
 * Year-end closes and revaluations carry the key and date their writer
 * gives them: an ordinary entry relabelled as a year-end close would leave
 * the income statement. (A raw insert that copies the whole key
 * is not seen; see "Known limits" in ARCHITECTURE.md.)
 */
final class EntriesAreWellFormed implements Invariant
{
    public function name(): string
    {
        return 'entries_well_formed';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();

        $counts = $db->table('accounting_entries as e')
            // A transfer moved to another ledger is missing here: that ledger may not exist, so no other check would see it.
            ->leftJoin('accounting_transfers as t', fn ($join) => $join->on('t.entry_id', '=', 'e.id')->on('t.ledger_id', '=', 'e.ledger_id'))
            ->where('e.ledger_id', $ledger->getKey())
            ->groupBy('e.id', 'e.transfer_count')
            ->havingRaw('count(t.id) <> e.transfer_count or e.transfer_count < 1 or min(t.seq) < 1 or max(t.seq) > e.transfer_count')
            ->selectRaw('e.id as id, e.transfer_count as declared, count(t.id) as n')
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();
        foreach ($counts->take(Breach::LIST_LIMIT) as $r) {
            $what = (int) $r->n === (int) $r->declared && (int) $r->n > 0 ? "has a transfer numbered outside 1..{$r->declared}" : "has {$r->n} of its {$r->declared} transfers";
            yield new Breach($this->name(), $ledger->getKey(), "entry {$r->id} {$what}", [
                'entry_id' => $r->id, 'declared' => (int) $r->declared, 'transfers' => (int) $r->n,
            ]);
        }
        if ($counts->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'incomplete entries');
        }

        $bad = $db->table('accounting_transfers as t')
            ->where('t.ledger_id', $ledger->getKey())
            ->where(fn ($q) => $q
                ->where('t.amount', '<', 0)
                ->orWhere('t.base_amount', '<', 0)
                ->orWhere(fn ($q) => $q->where('t.amount', 0)->where('t.base_amount', 0))
                ->orWhere('t.base_currency', '<>', $ledger->base_currency)
                ->orWhere(fn ($q) => $q->whereColumn('t.currency', 't.base_currency')->whereColumn('t.amount', '<>', 't.base_amount'))
                ->orWhereRaw('(t.debit_party_type is null) <> (t.debit_party_id is null)')
                ->orWhereRaw('(t.credit_party_type is null) <> (t.credit_party_id is null)')
                ->orWhere(fn ($q) => $q->whereColumn('t.debit_account_id', 't.credit_account_id')
                    ->whereRaw("coalesce(t.debit_party_type, '') = coalesce(t.credit_party_type, '')")
                    ->whereRaw("coalesce(t.debit_party_id, '') = coalesce(t.credit_party_id, '')"))
                // SQLite keeps 10.5 in an integer column.
                ->when($db->getDriverName() === 'sqlite', fn ($q) => $q->orWhereRaw("typeof(t.amount) <> 'integer' or typeof(t.base_amount) <> 'integer'"))
                ->orWhereNotIn('t.kind', array_map(fn (TransferKind $k) => $k->value, TransferKind::cases())))
            ->limit(Breach::LIST_LIMIT + 1)
            ->pluck('t.id');
        foreach ($bad->take(Breach::LIST_LIMIT) as $id) {
            yield new Breach($this->name(), $ledger->getKey(), "transfer {$id} is malformed", ['transfer_id' => (int) $id]);
        }
        if ($bad->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'malformed transfers');
        }

        yield from $this->systemEntries($ledger);
    }

    /** @return iterable<Breach> */
    private function systemEntries(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();
        // One per fiscal year and per revaluation day (and their reruns): few.
        $calendar = $ledger->calendar();
        $prefix = $ledger->getKey().':';
        $found = 0;
        $entries = $db->table('accounting_entries')
            ->where('ledger_id', $ledger->getKey())
            ->whereIn('source_type', [Poster::FISCAL_YEAR_SOURCE, Poster::REVALUATION_SOURCE])
            ->orderBy('id')
            ->select(['id', 'source_type', 'source_id', 'purpose', 'entry_date', 'is_adjustment'])
            ->cursor();
        foreach ($entries as $e) {
            $day = substr((string) $e->entry_date, 0, 10);
            $named = str_starts_with((string) $e->source_id, $prefix) ? substr((string) $e->source_id, strlen($prefix)) : null;
            if ($e->source_type === Poster::FISCAL_YEAR_SOURCE) {
                $ok = $named !== null && (bool) $e->is_adjustment
                    && preg_match('/\A'.Balances::YEAR_END_PURPOSE.'(:[1-9][0-9]*)?\z/', (string) $e->purpose)
                    && self::lastDayOf($calendar, $named) === $day;
                $what = 'a year-end close';
            } else {
                $ok = $named === $day && preg_match('/\Arevaluation(:[1-9][0-9]*)?\z/', (string) $e->purpose);
                $what = 'a revaluation';
            }
            if (! $ok && ++$found <= Breach::LIST_LIMIT) {
                yield new Breach($this->name(), $ledger->getKey(), "entry {$e->id} is marked {$what} but is not keyed and dated as one", [
                    'entry_id' => (string) $e->id, 'source_id' => (string) $e->source_id, 'purpose' => (string) $e->purpose, 'entry_date' => $day,
                ]);
            }
        }
        if ($found > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'system entries keyed otherwise');
        }
    }

    /** The last day of $fiscalYear, or null when the calendar has no such year. */
    private static function lastDayOf(PeriodCalendar $calendar, string $fiscalYear): ?string
    {
        try {
            return $calendar->fiscalYearBounds($fiscalYear)[1]->subDay()->toDateString();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
