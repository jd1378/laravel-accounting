<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;

class InvariantsTest extends TestCase
{
    public function test_a_healthy_ledger_passes_every_check(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->reverse($this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-01-11')), 'dup');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, $this->sale('S3', 700));

        $this->assertSame([], $this->accounting->verify()->breaches);
        $this->artisan('accounting:verify')->assertExitCode(0);
    }

    public function test_a_raw_write_that_bypasses_the_app_is_caught(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $tamper = fn () => DB::table('accounting_transfers')->insert([
            'entry_id' => $entry->getKey(), 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-01-10', 'seq' => 2,
            'debit_account_id' => $this->ledger->account('5000')->getKey(),
            'credit_account_id' => $this->ledger->account('1100')->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 999, 'base_amount' => 999, 'kind' => 'normal',
        ]);

        if (self::usingPgsql()) {
            // The database refuses it outright.
            $this->expectException(PDOException::class);
            $tamper();

            return;
        }

        // SQLite has no guards: the invariants are the safety net.
        $tamper();
        $names = array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches);

        $this->assertContains('entries_balance', $names);
        $this->assertContains('closed_periods_unchanged', $names);
        $this->artisan('accounting:verify')->assertExitCode(1);
    }
}
