<?php

namespace Jd1378\Accounting\Sequences;

use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use LogicException;

/**
 * Gapless counters. A number is taken under a row lock inside the caller's
 * transaction, so it is used if and only if that transaction commits: a
 * rollback gives it back. The price: writers of one (ledger, series, scope)
 * serialize on that row until they commit.
 */
final class SequenceAllocator
{
    public function next(Ledger $ledger, string $series, string $scope): int
    {
        $db = AccountingDb::connection();
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Allocate a sequence number inside the transaction that uses it, or gaps appear.');
        }

        $key = ['ledger_id' => $ledger->getKey(), 'series' => $series, 'scope' => $scope];

        $db->table('accounting_sequences')->insertOrIgnore($key + ['next_value' => 1]);
        $value = (int) $db->table('accounting_sequences')->where($key)->lockForUpdate()->value('next_value');
        $db->table('accounting_sequences')->where($key)->update(['next_value' => $value + 1]);

        return $value;
    }

    public static function format(string $series, string $scope, int $value): string
    {
        return sprintf('%s-%s-%06d', $series, $scope, $value);
    }
}
