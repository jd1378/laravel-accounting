<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Each entry-number counter has issued exactly as many numbers as there are
 * numbered entries in its scope, the lowest is 1 and the highest is the
 * last issued. With the unique (ledger, number) index that means 1..n with
 * no gap and no duplicate. Entry counters are those of numbering.series
 * (while numbering is on) and of every series that numbered an entry (the
 * settings may have changed).
 * Numbered entries of a scope with no counter (a deleted counter), a fiscal
 * year numbered in more than one series, and entries without a number in a
 * fiscal year that has a counter, are reported too.
 */
final class NumbersAreGapless implements Invariant
{
    public function name(): string
    {
        return 'numbers_are_gapless';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();
        // A fiscal year keeps the numbering it started with, so the years
        // numbered before numbering was turned off are still checked.
        $configured = config('accounting.numbering.enabled', false) ? [(string) config('accounting.numbering.series', 'JE')] : [];

        // A series numbered entries if the first number of one of its
        // counters is an entry's (an exact, indexed lookup); the others
        // number the application's documents.
        $all = $db->table('accounting_sequences')
            ->where('ledger_id', $ledger->getKey())
            ->where('series', '<>', Poster::YEAR_LOCK)
            ->get(['series', 'scope', 'next_value']);
        $first = fn ($c) => SequenceAllocator::format((string) $c->series, (string) $c->scope, 1);
        $used = [];
        foreach ($all->chunk(500) as $chunk) {
            foreach ($db->table('accounting_entries')->where('ledger_id', $ledger->getKey())->whereIn('number', $chunk->map($first)->all())->pluck('number') as $n) {
                $used[$n] = true;
            }
        }
        $entrySeries = $all->filter(fn ($c) => isset($used[$first($c)]))->pluck('series')->merge($configured)->unique()->all();
        // Entries are numbered per fiscal year: a counter of the same series
        // in another scope numbered documents, before the series became the journal's.
        $years = $db->table('accounting_periods')->where('ledger_id', $ledger->getKey())->distinct()->pluck('fiscal_year')->map(fn ($y) => (string) $y)->all();
        $counters = $all->filter(fn ($c) => isset($used[$first($c)])
            || (in_array($c->series, $entrySeries, true) && in_array((string) $c->scope, $years, true)))->values();

        // A range of the unique (ledger, number) index: numbers compare byte
        // for byte (the column's collation), and a prefix ends with '-', so
        // the numbers that start with it are those from it up to the same
        // text ending in '.', the next byte.
        $inScope = fn (string $prefix) => $db->table('accounting_entries')
            ->where('ledger_id', $ledger->getKey())
            ->where('number', '>=', $prefix)
            ->where('number', '<', substr($prefix, 0, -1).'.');
        // Numbers are zero-padded, so the longest, then greatest, is the highest.
        $suffix = fn (?string $number, string $prefix) => $number === null ? null : (int) substr($number, strlen($prefix));

        // Characters, as substr counts them (MySQL's length() counts bytes).
        $length = in_array($db->getDriverName(), ['mysql', 'mariadb'], true) ? 'char_length' : 'length';
        $nonDigit = match ($db->getDriverName()) {
            'pgsql' => "~ '[^0-9]'",
            'sqlite' => "GLOB '*[^0-9]*'",
            default => "REGEXP '[^0-9]'",
        };
        $counted = 0;
        $unnumberedByYear = null;
        $seriesOfScope = [];
        $unnumberedChecked = [];
        foreach ($counters as $c) {
            $series = (string) $c->series;
            $prefix = substr(SequenceAllocator::format($series, (string) $c->scope, 0), 0, -6);
            $issued = (int) $c->next_value - 1;
            $numbered = $inScope($prefix)->count();
            $counted += $numbered;
            $lowest = $suffix($inScope($prefix)->orderByRaw('length(number), number')->value('number'), $prefix);
            $highest = $suffix($inScope($prefix)->orderByRaw('length(number) desc, number desc')->value('number'), $prefix);

            // Canonical: digits only, zero-padded to 6, never longer with a
            // leading zero. Otherwise '000003' and '0000003', or a suffix that
            // sorts among the digits ('00000:'), could hide a gap.
            $chars = mb_strlen($prefix) + 6;
            $odd = $inScope($prefix)->where(fn ($q) => $q
                ->whereRaw("{$length}(number) < ?", [$chars])
                ->orWhereRaw("{$length}(number) > ? and substr(number, ?, 1) = ?", [$chars, mb_strlen($prefix) + 1, '0'])
                ->orWhereRaw("substr(number, ?) {$nonDigit}", [mb_strlen($prefix) + 1]))
                ->count();
            if ($odd > 0) {
                yield new Breach($this->name(), $ledger->getKey(), "{$prefix}* has {$odd} entries numbered in a non-canonical form", [
                    'scope' => $c->scope, 'non_canonical' => $odd,
                ]);
            }
            if ($numbered !== $issued || ($numbered > 0 && ($lowest !== 1 || $highest !== $issued))) {
                yield new Breach($this->name(), $ledger->getKey(), "{$prefix}* has {$numbered} entries numbered {$lowest}..{$highest} for {$issued} issued numbers", [
                    'scope' => $c->scope, 'issued' => $issued, 'entries' => $numbered, 'lowest' => $lowest, 'highest' => $highest,
                ]);
            }
            if ($numbered > 0) {
                $seriesOfScope[(string) $c->scope][] = $series;
            }
            if (isset($unnumberedChecked[(string) $c->scope])) {
                continue;
            }
            $unnumberedChecked[(string) $c->scope] = true;
            // Numbering turned off for a while, or a raw insert: an entry
            // outside the year's continuous sequence. Every year in one read.
            $unnumberedByYear ??= $db->table('accounting_entries as e')
                ->join('accounting_periods as p', 'p.id', '=', 'e.period_id')
                ->where('e.ledger_id', $ledger->getKey())
                ->whereNull('e.number')
                ->groupBy('p.fiscal_year')
                ->selectRaw('p.fiscal_year as fiscal_year, count(*) as n')
                ->pluck('n', 'fiscal_year');
            $unnumbered = (int) ($unnumberedByYear[(string) $c->scope] ?? 0);
            if ($unnumbered > 0) {
                yield new Breach($this->name(), $ledger->getKey(), "{$unnumbered} entries of fiscal year {$c->scope} have no {$series} number", [
                    'scope' => $c->scope, 'unnumbered' => $unnumbered,
                ]);
            }
        }

        // numbering.series changed mid-year: each series may be gapless, the
        // year's numbering is not one continuous sequence.
        foreach ($seriesOfScope as $scope => $series) {
            if (count($series) > 1) {
                sort($series);
                yield new Breach($this->name(), $ledger->getKey(), "fiscal year {$scope} is numbered in ".count($series).' series ('.implode(', ', $series).')', [
                    'scope' => (string) $scope, 'series' => $series,
                ]);
            }
        }

        $numberedAll = $db->table('accounting_entries')->where('ledger_id', $ledger->getKey())->whereNotNull('number')->count();
        if ($numberedAll !== $counted) {
            yield new Breach($this->name(), $ledger->getKey(), ($numberedAll - $counted).' entries are numbered in a scope with no counter', [
                'entries' => $numberedAll - $counted,
            ]);
        }
    }
}
