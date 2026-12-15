<?php

namespace Jd1378\Accounting\Invariants;

use Illuminate\Contracts\Container\Container;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Throwable;

final class InvariantChecker
{
    public function __construct(private readonly Container $container)
    {
    }

    /** @param  iterable<Ledger>|null  $ledgers  null = every ledger */
    public function run(?iterable $ledgers = null): InvariantReport
    {
        $breaches = [];
        $ledgers ??= Ledger::query()->lazyById(100);

        foreach ($ledgers as $ledger) {
            array_push($breaches, ...$this->inOneSnapshot(fn () => $this->checkLedger($ledger)));
        }

        return new InvariantReport($breaches);
    }

    /** @return list<Breach> */
    private function checkLedger(Ledger $ledger): array
    {
        $breaches = [];
        foreach ((array) config('accounting.invariants', []) as $class) {
            $name = (string) $class;
            try {
                /** @var Invariant $invariant */
                $invariant = $this->container->make($class);
                $name = $invariant->name();
                // Its own (sub)transaction: a failed statement cannot abort the
                // snapshot the other checks still read.
                array_push($breaches, ...AccountingDb::connection()->transaction(
                    fn () => iterator_to_array($invariant->check($ledger), false),
                ));
            } catch (Throwable $e) {
                // A check that cannot run is itself a finding; it must not
                // hide the results of the others.
                $breaches[] = new Breach($name, $ledger->getKey(), 'check failed: '.$e->getMessage());
            }
        }

        return $breaches;
    }

    /**
     * One ledger's checks read one snapshot, so a posting that commits
     * meanwhile cannot make two reads disagree (e.g. a counter and its
     * entries). Outside a caller's transaction only (inside one, the
     * caller's isolation applies); SQLite writers are serialized anyway.
     *
     * @param  callable(): list<Breach>  $work
     * @return list<Breach>
     */
    private function inOneSnapshot(callable $work): array
    {
        $db = AccountingDb::connection();
        if ($db->transactionLevel() > 0 || ! in_array($db->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            return $work();
        }
        if ($db->getDriverName() !== 'pgsql') {
            // MySQL and MariaDB: set before the transaction, for that one only.
            $db->statement('set transaction isolation level repeatable read');

            return $db->transaction(fn () => $work());
        }

        return $db->transaction(function () use ($db, $work) {
            $db->statement('set transaction isolation level repeatable read, read only');

            return $work();
        });
    }
}
