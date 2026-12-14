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
        $ids = (array) $this->option('ledger');
        $ledgers = $ids === [] ? null : Ledger::query()->whereKey($ids)->get();

        $report = $accounting->verify($ledgers);

        if ($report->ok()) {
            $this->info('All accounting invariants hold.');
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
