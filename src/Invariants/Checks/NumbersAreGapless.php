<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Sequences\SequenceAllocator;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * Each entry-number counter has issued exactly as many numbers as there are
 * numbered entries in its scope. With the unique (ledger, number) index that
 * means 1..n with no gap and no duplicate.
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

        foreach ($counters as $c) {
            $prefix = substr(SequenceAllocator::format($series, (string) $c->scope, 0), 0, -6);
            $issued = (int) $c->next_value - 1;
            $numbered = $db->table('accounting_entries')
                ->where('ledger_id', $ledger->getKey())
                // substr, not LIKE: LIKE escaping differs per driver.
                // substr counts characters on every driver: so must the length.
                ->whereRaw('substr(number, 1, ?) = ?', [mb_strlen($prefix), $prefix])
                ->count();

            if ($numbered !== $issued) {
                yield new Breach($this->name(), $ledger->getKey(), "{$prefix}* has {$numbered} entries for {$issued} issued numbers", [
                    'scope' => $c->scope, 'issued' => $issued, 'entries' => $numbered,
                ]);
            }
        }
    }
}
