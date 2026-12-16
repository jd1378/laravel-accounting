<?php

namespace Jd1378\Accounting\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @internal */
final class AccountingDb
{
    /** Ids bound in one query at most: PostgreSQL takes 65,535 parameters, SQLite as few as 32,766. */
    public const IDS_PER_QUERY = 10_000;

    public static function connection(): ConnectionInterface
    {
        return DB::connection(config('accounting.connection'));
    }

    /**
     * Some reads happen after waiting for a lock: a close reads balances
     * after the ledger lock, a never-negative check after the balance lock.
     * Under REPEATABLE READ the snapshot can predate the wait and miss rows
     * that committed meanwhile, without any error: refuse instead. On MySQL
     * the check is best effort: it reads the session's level, which a
     * one-shot SET TRANSACTION may leave unchanged.
     *
     * @param  list<string>  $drivers  where the check applies
     */
    public static function assertReadCommitted(string $what, array $drivers = ['pgsql', 'mysql', 'mariadb']): void
    {
        $db = self::connection();
        if (! in_array($db->getDriverName(), $drivers, true)) {
            return;
        }
        $level = self::isolationLevel();
        if ($level !== null && $level !== 'read committed') {
            throw new LogicException("{$what} must run under READ COMMITTED (got {$level}). ".($db->getDriverName() === 'pgsql'
                ? 'An outer transaction or SET TRANSACTION chose another level: open the transaction with the default level.'
                : "MySQL and MariaDB default to REPEATABLE READ: set 'isolation_level' => 'READ COMMITTED' on the accounting connection."));
        }
    }

    /**
     * SQLite enforces foreign keys, among them the composite ones that keep
     * a transfer's accounts and period in its ledger, only with the
     * foreign_keys pragma on (Laravel's foreign_key_constraints option).
     */
    public static function assertForeignKeys(): void
    {
        $db = self::connection();
        if ($db->getDriverName() === 'sqlite' && (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new LogicException('SQLite enforces the accounting foreign keys only with foreign_key_constraints on: enable it on the accounting connection.');
        }
    }

    /** The current isolation level, lower-case with spaces ('read committed'); null where it does not apply (SQLite). */
    public static function isolationLevel(): ?string
    {
        $db = self::connection();
        $raw = match ($db->getDriverName()) {
            'pgsql' => $db->selectOne("select current_setting('transaction_isolation') as level")->level,
            'mysql', 'mariadb' => self::mysqlIsolation($db),
            default => null,
        };

        return $raw === null ? null : self::normalizeIsolation($raw);
    }

    /** 'REPEATABLE-READ' (MySQL), 'repeatable read' (PostgreSQL) -> 'repeatable read'. */
    public static function normalizeIsolation(string $level): string
    {
        return strtolower(str_replace(['-', '_'], ' ', trim($level)));
    }

    private static function mysqlIsolation(ConnectionInterface $db): string
    {
        try {
            return (string) $db->selectOne('select @@session.transaction_isolation as level')->level;
        } catch (\Throwable) {
            // MySQL < 5.7.20 and MariaDB < 11.1 only know tx_isolation.
            return (string) $db->selectOne('select @@session.tx_isolation as level')->level;
        }
    }
}
