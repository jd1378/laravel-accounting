<?php

namespace Jd1378\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Jd1378\Accounting\Accounting;
use Jd1378\Accounting\Models\Ledger;

/**
 * Run on a schedule (daily is typical). It only reports: the books are never
 * "fixed" by a job; a human posts the correcting entry.
 */
class VerifyCommand extends Command
{
    protected $signature = 'accounting:verify {--ledger=* : Only these ledger ids}';

    protected $description = 'Check the accounting invariants and report every breach';

    public function handle(Accounting $accounting): int
    {
        if ((array) config('accounting.invariants', []) === []) {
            // A published config replaces the package's list: an empty one checks nothing.
            $this->error('No invariant is configured under accounting.invariants; nothing was checked.');
            Log::error('accounting.invariants none configured');

            return self::FAILURE;
        }

        $ids = (array) $this->option('ledger');
        $ledgers = $ids === [] ? null : Ledger::query()->whereKey($ids)->get();
        $missing = $ledgers === null ? [] : array_values(array_diff($ids, $ledgers->modelKeys()));
        if ($missing !== []) {
            // A typo or a purged ledger must not turn the check into a silent pass.
            $this->error('No such ledger: '.implode(', ', $missing));
            Log::error('accounting.invariants unknown ledger', ['ledger_ids' => $missing]);

            return self::FAILURE;
        }

        if ($ledgers === null && ! Ledger::query()->exists()) {
            // An empty database, or a connection pointing at the wrong one:
            // schedulers read only the exit code, so this must not pass.
            $this->error('No ledger exists on the accounting connection; nothing was checked.');
            Log::error('accounting.invariants no ledgers');

            return self::FAILURE;
        }

        $report = $accounting->verify($ledgers);

        if ($report->ok()) {
            $this->info($ledgers === null ? 'All accounting invariants hold.' : 'All accounting invariants hold for '.count($ledgers).' ledger(s).');
            Log::info('accounting.invariants ok');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($report->breaches as $b) {
            Log::error('accounting.invariant breached', ['invariant' => $b->invariant, 'ledger_id' => $b->ledgerId] + $b->context);
            $rows[] = [$b->ledgerId, $b->invariant, $b->message];
        }
        $this->table(['Ledger', 'Invariant', 'Breach'], $rows);
        $this->error(count($rows).' breach(es).');

        return self::FAILURE;
    }
}
