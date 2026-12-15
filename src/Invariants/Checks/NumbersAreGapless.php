<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Each entry-number counter has issued exactly as many numbers as there are
 * numbered entries in its scope, the lowest is 1 and the highest is the
 * last issued. With the unique (ledger, number) index that means 1..n with
 * no gap and no duplicate. Numbered entries of a scope with no counter
 * (a deleted counter), and entries without a number in a fiscal year that
 * has a counter, are reported too.
 */
final class NumbersAreGapless implements Invariant
{
    public function name(): string
    {
        return 'numbers_are_gapless';
    }

    public function check(Ledger $ledger): iterable
    {
        if (! config('accounting.numbering.enabled', true)) {
            return;
        }

        $db = AccountingDb::connection();
        $series = (string) config('accounting.numbering.series', 'JE');

        $counters = $db->table('accounting_sequences')
            ->where('ledger_id', $ledger->getKey())
            ->where('series', $series)
            ->get(['scope', 'next_value']);

        // substr, not LIKE: LIKE escaping differs per driver. substr counts
        // characters on every driver: so must the length.
        $inScope = fn (string $prefix) => $db->table('accounting_entries')
            ->where('ledger_id', $ledger->getKey())
            ->whereRaw('substr(number, 1, ?) = ?', [mb_strlen($prefix), $prefix]);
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
        foreach ($counters as $c) {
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
            // Numbering turned off for a while, or a raw insert: an entry
            // outside the year's continuous sequence.
            $unnumbered = $db->table('accounting_entries as e')
                ->join('accounting_periods as p', 'p.id', '=', 'e.period_id')
                ->where('e.ledger_id', $ledger->getKey())
                ->where('p.fiscal_year', $c->scope)
                ->whereNull('e.number')
                ->count();
            if ($unnumbered > 0) {
                yield new Breach($this->name(), $ledger->getKey(), "{$unnumbered} entries of fiscal year {$c->scope} have no {$series} number", [
                    'scope' => $c->scope, 'unnumbered' => $unnumbered,
                ]);
            }
        }

        $all = $inScope("{$series}-")->count();
        if ($all !== $counted) {
            yield new Breach($this->name(), $ledger->getKey(), ($all - $counted)." {$series} entries are numbered in a scope with no counter", [
                'entries' => $all - $counted,
            ]);
        }
    }
}
