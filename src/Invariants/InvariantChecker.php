<?php

namespace Jd1378\Accounting\Invariants;

use Illuminate\Contracts\Container\Container;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Throwable;

final class InvariantChecker
{
    /**
     * Always run, whatever the config says: a published config that copied
     * an older list must not silently drop a check added since.
     */
    public const BUILT_IN = [
        Checks\EntriesAreWellFormed::class,
        Checks\LedgerBalances::class,
        Checks\TransfersMatchTheirAccounts::class,
        Checks\EntriesWithinTheirPeriod::class,
        Checks\ReversalsMirrorOriginals::class,
        Checks\ClosedPeriodsUnchanged::class,
        Checks\NumbersAreGapless::class,
        Checks\NeverNegativeBalances::class,
        Checks\EmptyHoldingsCarryNoValue::class,
        Checks\BalancesFit::class,
    ];

    public function __construct(private readonly Container $container)
    {
    }

    /** @param  iterable<Ledger>|null  $ledgers  null = every ledger */
    public function run(?iterable $ledgers = null): InvariantReport
    {
        $breaches = [];
        if ($ledgers === null) {
            array_push($breaches, ...$this->withoutLedger());
        }
        $ledgers ??= Ledger::query()->lazyById(100);

        $checked = 0;
        foreach ($ledgers as $ledger) {
            $checked++;
            array_push($breaches, ...$this->inOneSnapshot(function () use ($ledger) {
                // Read again in the snapshot: its settings may have changed since it was loaded.
                $current = Ledger::query()->find($ledger->getKey());

                return $current !== null ? $this->checkLedger($current)
                    : [new Breach('ledger_exists', (string) $ledger->getKey(), 'the ledger does not exist; nothing was checked', severity: Severity::Unchecked)];
            }));
        }
        if ($checked === 0) {
            // A wrong selection must not read as sound books.
            $breaches[] = new Breach('ledger_exists', '', 'no ledger was given; nothing was checked', severity: Severity::Unchecked);
        }

        return new InvariantReport($breaches);
    }

    /**
     * Accounts and periods of a ledger whose row is gone: no check would
     * visit them. Every entry needs a period and every transfer its accounts,
     * so these two small tables are enough to notice.
     *
     * @return list<Breach>
     */
    private function withoutLedger(): array
    {
        try {
            $db = AccountingDb::connection();
            $ids = [];
            foreach (['accounting_accounts', 'accounting_periods'] as $table) {
                $ids = array_merge($ids, $db->table("{$table} as t")
                    ->leftJoin('accounting_ledgers as l', 'l.id', '=', 't.ledger_id')
                    ->whereNull('l.id')
                    ->distinct()
                    ->limit(Breach::LIST_LIMIT)
                    ->pluck('t.ledger_id')
                    ->map(fn ($id) => (string) $id)
                    ->all());
            }
        } catch (Throwable $e) {
            return [new Breach('ledger_exists', '', 'check failed: '.$e->getMessage(), severity: Severity::Unchecked)];
        }

        return array_map(fn (string $id) => new Breach('ledger_exists', $id, "accounts or periods of ledger {$id} remain, but the ledger does not exist; they were not checked"),
            array_values(array_unique($ids)));
    }

    /** @return list<Breach> */
    private function checkLedger(Ledger $ledger): array
    {
        $breaches = [];
        foreach (array_unique([...self::BUILT_IN, ...(array) config('accounting.invariants', [])]) as $class) {
            $name = (string) $class;
            try {
                /** @var Invariant $invariant */
                $invariant = $this->container->make($class);
                $name = $invariant->name();
                // Its own (sub)transaction: a failed statement cannot abort the
                // snapshot the other checks still read.
                AccountingDb::connection()->transaction(function () use ($invariant, $ledger, &$breaches) {
                    // One by one: what it found before it failed still counts.
                    foreach ($invariant->check($ledger) as $breach) {
                        $breaches[] = $breach;
                    }
                });
            } catch (Throwable $e) {
                // A check that cannot run is itself a finding; it must not
                // hide the results of the others.
                $breaches[] = new Breach($name, $ledger->getKey(), 'check failed: '.$e->getMessage(), severity: Severity::Unchecked);
            }
        }

        return $breaches;
    }

    /**
     * One ledger's checks read one snapshot, so a posting that commits
     * meanwhile cannot make two reads disagree (e.g. a counter and its
     * entries). Outside a caller's transaction only (inside one, the
     * caller's isolation applies). On SQLite each check runs in its own
     * transaction (checkLedger()), which reads one snapshot of the database.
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
