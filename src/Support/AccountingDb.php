<?php

namespace Jd1378\Accounting\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @internal */
final class AccountingDb
{
    public static function connection(): ConnectionInterface
    {
        return DB::connection(config('accounting.connection'));
    }

    /**
     * Closing reads balances after waiting for the ledger lock. Under
     * REPEATABLE READ the snapshot predates the wait and would miss postings
     * that committed meanwhile, without any error: refuse instead.
     */
    public static function assertReadCommitted(string $what): void
    {
        $db = self::connection();
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }
        $level = $db->selectOne("select current_setting('transaction_isolation') as level")->level;
        if ($level !== 'read committed') {
            throw new LogicException("{$what} must run under READ COMMITTED (got {$level}).");
        }
    }
}
