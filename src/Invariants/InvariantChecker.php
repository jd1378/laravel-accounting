<?php

namespace Jd1378\Accounting\Invariants;

use Illuminate\Contracts\Container\Container;
use Jd1378\Accounting\Models\Ledger;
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
            foreach ((array) config('accounting.invariants', []) as $class) {
                /** @var Invariant $invariant */
                $invariant = $this->container->make($class);
                try {
                    foreach ($invariant->check($ledger) as $breach) {
                        $breaches[] = $breach;
                    }
                } catch (Throwable $e) {
                    // A check that cannot run is itself a finding; it must not
                    // hide the results of the others.
                    $breaches[] = new Breach($invariant->name(), $ledger->getKey(), 'check failed: '.$e->getMessage());
                }
            }
        }

        return new InvariantReport($breaches);
    }
}
