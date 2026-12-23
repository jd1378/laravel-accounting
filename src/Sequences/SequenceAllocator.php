<?php

namespace Jd1378\Accounting\Sequences;

use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Text;
use InvalidArgumentException;
use LogicException;

/**
 * Gapless counters. A number is taken under a row lock inside the caller's
 * transaction, so it is used if and only if that transaction commits: a
 * rollback gives it back. The price: writers of one (ledger, series, scope)
 * serialize on that row until they commit.
 */
final class SequenceAllocator
{
    /**
     * Put before a series in the counters that number the journal. No other
     * series has a '-', so a counter says by its name whether it numbers
     * entries or the application's documents. @internal
     */
    public const JOURNAL = '-';

    /**
     * A number for the application's own documents (Accounting::nextNumber()).
     * The entry-number series (numbering.series, and any series the ledger's
     * entries were numbered in) is the ledger's own and refused: a number
     * taken there would leave a gap in the journal for good.
     */
    public function next(Ledger $ledger, string $series, string $scope): int
    {
        self::assertSeries($series);
        Text::assertStorable($series, 'A series', 32);
        Text::assertStorable($scope, 'A scope', 32);
        if ($series === (string) config('accounting.numbering.series', 'JE')
            || AccountingDb::connection()->table('accounting_sequences')->where('ledger_id', $ledger->getKey())->where('series', self::JOURNAL.$series)->exists()) {
            throw new InvalidArgumentException("Series {$series} numbers journal entries; use another series for your documents.");
        }

        if (AccountingDb::connection()->transactionLevel() > 0 && $ledger->exists) {
            $ledger->lockedRow(); // before the counter, in the lock order; a purge is waited for, then named
        }

        return $this->take($ledger, $series, $scope);
    }

    /** Any counter, the journal's own included: Poster's only. */
    private function take(Ledger $ledger, string $series, string $scope): int
    {
        $db = AccountingDb::connection();
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Allocate a sequence number inside the transaction that uses it, or gaps appear.');
        }

        if (! $ledger->exists) {
            throw new LogicException('Numbers belong to a saved ledger.');
        }
        $key = ['ledger_id' => $ledger->getKey(), 'series' => $series, 'scope' => $scope];

        // One upsert that always writes (and so locks) the row: never a
        // silent skip. Under REPEATABLE READ a counter row committed after
        // this snapshot raises a serialization failure (retry) instead of
        // being invisible.
        if ($db->getDriverName() === 'pgsql') {
            // One round trip: the row stays locked until commit, and every
            // posting of the ledger-year waits on it.
            $taken = $db->selectOne('insert into accounting_sequences (ledger_id, series, scope, next_value) values (?, ?, ?, 2)
                on conflict (ledger_id, series, scope) do update set next_value = accounting_sequences.next_value + 1
                returning next_value', array_values($key), false)?->next_value;
        } else {
            $next = $db->raw($db->getQueryGrammar()->wrap('accounting_sequences.next_value').' + 1');
            $db->table('accounting_sequences')->upsert($key + ['next_value' => 2], array_keys($key), ['next_value' => $next]);
            $taken = $db->table('accounting_sequences')->where($key)->value('next_value');
        }
        if ($taken === null) {
            throw new LogicException("Counter {$series}/{$scope} was not written.");
        }

        return (int) $taken - 1;
    }

    /** "series-scope-000042". The series has no '-', so the text names one counter. */
    public static function format(string $series, string $scope, int $value): string
    {
        self::assertSeries($series);

        return sprintf('%s-%s-%06d', $series, $scope, $value);
    }

    /** '-' separates the parts of a formatted number: in a series it would make ('A-1', '2') and ('A', '1-2') print alike. */
    public static function assertSeries(string $series): void
    {
        if ($series === '' || str_contains($series, '-')) {
            throw new InvalidArgumentException("A series is non-empty and has no '-' (got '{$series}').");
        }
        Text::assertStorable($series, 'A series');
    }
}
