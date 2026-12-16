<?php

namespace Jd1378\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Jd1378\Accounting\Accounting;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Models\Ledger;
use Throwable;

/**
 * Run on a schedule (daily is typical). It only reports: the books are never
 * "fixed" by a job; a human posts the correcting entry.
 *
 * Exit codes, for schedulers that read only those: 0 every check passed;
 * 1 an integrity breach; 3 a check could not run, or nothing was checked;
 * 4 only states someone must act on (an overdraft left by a reversal).
 * The worst finding decides.
 */
class VerifyCommand extends Command
{
    protected $signature = 'accounting:verify {--ledger=* : Only these ledger ids}';

    protected $description = 'Check the accounting invariants and report every breach (exit 1 integrity, 3 unchecked, 4 attention)';

    public function handle(Accounting $accounting): int
    {
        try {
            return $this->check($accounting);
        } catch (Throwable $e) {
            // Uncaught, it would exit 1: "integrity breach", not "could not run".
            $this->error('The check could not run: '.$e->getMessage());
            Log::error('accounting.invariants could not run', ['exception' => $e]);

            return Severity::Unchecked->exitCode();
        }
    }

    private function check(Accounting $accounting): int
    {
        $ids = (array) $this->option('ledger');
        $ledgers = $ids === [] ? null : Ledger::query()->whereKey($ids)->get();
        $missing = $ledgers === null ? [] : array_values(array_diff($ids, $ledgers->modelKeys()));
        if ($missing !== []) {
            // A typo or a purged ledger must not turn the check into a silent pass.
            $this->error('No such ledger: '.implode(', ', $missing));
            Log::error('accounting.invariants unknown ledger', ['ledger_ids' => $missing]);

            return Severity::Unchecked->exitCode();
        }

        if ($ledgers === null && ! Ledger::query()->exists()) {
            // An empty database, or a connection pointing at the wrong one,
            // must not pass.
            $this->error('No ledger exists on the accounting connection; nothing was checked.');
            Log::error('accounting.invariants no ledgers');

            return Severity::Unchecked->exitCode();
        }

        $report = $accounting->verify($ledgers);
        $worst = $report->worst();

        if ($worst === null) {
            $this->info($ledgers === null ? 'All accounting invariants hold.' : 'All accounting invariants hold for '.count($ledgers).' ledger(s).');
            Log::info('accounting.invariants ok');

            return self::SUCCESS;
        }

        $rows = [];
        $counts = [];
        foreach ($report->breaches as $b) {
            $level = $b->severity === Severity::Attention ? 'warning' : 'error';
            Log::log($level, 'accounting.invariant breached', ['invariant' => $b->invariant, 'ledger_id' => $b->ledgerId, 'severity' => $b->severity->value] + $b->context);
            $rows[] = [$b->ledgerId, $b->severity->value, $b->invariant, $b->message];
            $counts[$b->severity->value] = ($counts[$b->severity->value] ?? 0) + 1;
        }
        $this->table(['Ledger', 'Severity', 'Invariant', 'Breach'], $rows);
        $summary = implode(', ', array_map(fn (string $s, int $n) => "{$n} {$s}", array_keys($counts), $counts));
        $worst === Severity::Attention ? $this->warn($summary.'.') : $this->error($summary.'.');

        return $worst->exitCode();
    }
}
