<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Periods\PeriodCertificate;
use Jd1378\Accounting\Periods\PeriodManager;

/**
 * A closed period still holds exactly what its close certified, and the
 * stored period totals (used by balance roll-forward) still match. Only a
 * bypass (disabled trigger, raw SQL, non-pgsql driver) can break this.
 */
final class ClosedPeriodsUnchanged implements Invariant
{
    public function __construct(private readonly PeriodManager $periods)
    {
    }

    public function name(): string
    {
        return 'closed_periods_unchanged';
    }

    public function check(Ledger $ledger): iterable
    {
        $closed = Period::query()
            ->where('ledger_id', $ledger->getKey())
            ->where('status', PeriodStatus::Closed->value)
            ->with('balances')
            ->orderBy('starts_on')
            ->get();

        foreach ($closed as $period) {
            $live = $this->periods->certify($period);

            if ($live->checksum !== $period->checksum || $live->entryCount !== $period->entry_count) {
                yield new Breach($this->name(), $ledger->getKey(), "closed period {$period->key} changed since its close", [
                    'period' => $period->key,
                    'certified_entries' => $period->entry_count, 'live_entries' => $live->entryCount,
                ]);
            }

            $stored = [];
            foreach ($period->balances as $b) {
                $stored["{$b->account_id}|{$b->currency}|{$b->party_key}"] = [(int) $b->net_amount, (int) $b->base_debit, (int) $b->base_credit];
            }
            if (PeriodCertificate::of($stored, $live->entryCount)->checksum !== $live->checksum) {
                yield new Breach($this->name(), $ledger->getKey(), "stored totals of period {$period->key} disagree with its lines", [
                    'period' => $period->key,
                ]);
            }
        }
    }
}
