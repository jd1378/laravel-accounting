<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Exceptions\InsufficientBalance;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Exceptions\PeriodNotClosable;
use Jd1378\Accounting\Models\Period;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The exact edge of each rule (one unit too many, the first and the last
 * day, one changed field): an off-by-one or a dropped condition there would
 * pass every other test.
 */
class BoundariesTest extends TestCase
{
    private function credit(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2170', 'name' => 'Customer credit', 'type' => 'liability', 'never_negative' => true],
        ]);
    }

    public function test_overdraft_by_exactly_one_unit_is_refused(): void
    {
        $this->credit();
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '1', 'up', '2026-03-10', 'Credit')->increase('1100', 100)->increase('2170', 100));
        $this->expectException(InsufficientBalance::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '2', 'down', '2026-03-10', 'Refund')->decrease('2170', 101)->decrease('1100', 101));
    }

    public function test_a_later_decrease_in_another_currency_does_not_block_a_withdrawal(): void
    {
        $this->credit();
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '1', 'usd', '2026-03-10', 'Credit')->increase('1100', 100)->increase('2170', 100));
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '2', 'eur', '2026-03-10', 'Credit')
            ->increase('1100', 100, currency: 'EUR', baseAmount: 110)->increase('2170', 100, currency: 'EUR', baseAmount: 110));
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '3', 'eurout', '2026-03-20', 'Refund EUR')
            ->decrease('2170', 100, currency: 'EUR', baseAmount: 110)->decrease('1100', 100, currency: 'EUR', baseAmount: 110));
        $e = $this->accounting->post($this->ledger, EntryDraft::forRef('c', '4', 'usdout', '2026-03-11', 'Refund USD')->decrease('2170', 50)->decrease('1100', 50));
        $this->assertTrue($e->exists);
    }

    public function test_entries_on_the_first_day_after_a_hard_close_count_in_balances(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, $this->sale('S2', 500, '2026-02-01'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame(1_500, $this->bal('1100'));
        $this->assertSame(1_500, $this->bal('1100', '2026-02-01'));
    }

    public function test_a_statement_includes_its_last_day(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-03-10'));
        $this->assertCount(1, $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-10')->all());
    }

    public function test_a_close_waits_for_the_period_to_end(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');
        $this->expectException(PeriodNotClosable::class);
        $this->accounting->hardClosePeriod($this->ledger, '2026-03');
    }

    public function test_a_soft_close_waits_for_the_period_to_end(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $this->expectException(PeriodNotClosable::class);
        $this->accounting->softClosePeriod($this->ledger, '2026-03');
    }

    public function test_the_day_after_a_soft_close_takes_ordinary_entries(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        $e = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-02-01'));
        $this->assertTrue($e->exists);
    }

    public function test_an_adjusting_entry_never_enters_a_hard_closed_period(): void
    {
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->expectException(PeriodClosed::class);
        $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-31')->asAdjustingEntry());
    }

    public function test_reopening_a_period_leaves_earlier_soft_closes_alone(): void
    {
        $this->accounting->softClosePeriod($this->ledger, '2026-01');
        $this->accounting->softClosePeriod($this->ledger, '2026-02');
        $this->accounting->reopenPeriod($this->ledger, '2026-02');
        $this->assertSame('soft_closed', DB::table('accounting_periods')->where('key', '2026-01')->value('status'));
        $this->assertSame('open', DB::table('accounting_periods')->where('key', '2026-02')->value('status'));
    }

    #[DataProvider('forgeries')]
    public function test_a_raw_close_with_a_forged_certificate_is_refused(string $column, int $delta, int $count): void
    {
        if (! self::usingPgsql()) {
            $this->markTestSkipped('needs the PostgreSQL guards');
        }
        $this->accounting->post($this->ledger, $this->sale('S1', 500, '2026-01-10'));
        $period = Period::query()->where('key', '2026-01')->firstOrFail();
        $cash = $this->ledger->account('1100')->getKey();
        $sales = $this->ledger->account('4000')->getKey();
        $rows = [
            ['account_id' => $cash, 'net_amount' => 500, 'base_debit' => 500, 'base_credit' => 0],
            ['account_id' => $sales, 'net_amount' => -500, 'base_debit' => 0, 'base_credit' => 500],
        ];
        $rows[0][$column] += $delta;
        try {
            DB::transaction(function () use ($rows, $period, $count) {
                foreach ($rows as $r) {
                    DB::table('accounting_period_balances')->insert($r + ['period_id' => $period->getKey(), 'currency' => 'USD', 'party_key' => '']);
                }
                DB::table('accounting_periods')->where('id', $period->getKey())
                    ->update(['status' => 'closed', 'checksum' => str_repeat('0', 64), 'entry_count' => $count, 'closed_at' => now()]);
            });
            $this->fail('accepted a forged certificate');
        } catch (PDOException $e) {
            $this->assertStringContainsString('accounting:', $e->getMessage());
        }
    }

    public static function forgeries(): array
    {
        return [
            'base_debit' => ['base_debit', 7, 1],
            'net_amount' => ['net_amount', 7, 1],
            'entry_count' => ['net_amount', 0, 2],
            'base_credit' => ['base_credit', 7, 1],
        ];
    }

    public function test_raw_entries_outside_their_period_are_refused(): void
    {
        if (! self::usingPgsql()) {
            $this->markTestSkipped('needs the PostgreSQL guards');
        }
        $e = $this->accounting->post($this->ledger, $this->sale('S1', 500, '2026-01-10'));
        $p = DB::table('accounting_periods')->where('key', '2026-01')->first();
        $row = (array) DB::table('accounting_entries')->where('id', $e->getKey())->first();
        foreach (['2026-02-01' => 'on the first day after', '2025-12-31' => 'before'] as $day => $what) {
            try {
                DB::transaction(function () use ($row, $day) {
                    $row['id'] = strtolower((string) Str::ulid());
                    $row['entry_date'] = $day;
                    $row['source_id'] = 'x'.$day;
                    $row['number'] = null;
                    $row['transfer_count'] = 0;
                    DB::table('accounting_entries')->insert($row);
                });
                $this->fail("accepted an entry {$what} its period");
            } catch (PDOException $ex) {
                $this->assertStringContainsString('accounting:', $ex->getMessage());
            }
        }
    }

    private function names(): array
    {
        return array_values(array_unique(array_map(fn ($b) => $b->invariant, $this->accounting->verify()->breaches)));
    }

    private function sqliteOnly(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('the guards refuse these writes; SQLite has only the invariants');
        }
    }

    public function test_retrying_a_key_with_the_opposite_direction_is_a_conflict(): void
    {
        $a = EntryDraft::forRef('k', '1', 'p', '2026-03-10', 'Sale')->increase('1100', 100)->increase('4000', 100);
        $this->accounting->post($this->ledger, $a);
        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('k', '1', 'p', '2026-03-10', 'Sale')->decrease('1100', 100)->decrease('4000', 100));
    }

    public function test_retrying_a_key_for_another_party_is_a_conflict(): void
    {
        $other = Customer::query()->create(['name' => 'Other']);
        $this->accounting->post($this->ledger, EntryDraft::forRef('k', '1', 'p', '2026-03-10', 'Invoice')
            ->increase('1200', 100, $this->customer)->increase('4000', 100));
        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('k', '1', 'p', '2026-03-10', 'Invoice')
            ->increase('1200', 100, $other)->increase('4000', 100));
    }

    public function test_retrying_a_key_with_another_base_amount_is_a_conflict(): void
    {
        $d = fn (int $base) => EntryDraft::forRef('k', '1', 'p', '2026-03-10', 'FX')
            ->increase('1100', 100, currency: 'EUR', baseAmount: $base)->increase('4000', 100, currency: 'EUR', baseAmount: $base);
        $this->accounting->post($this->ledger, $d(110));
        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($this->ledger, $d(500));
    }

    public function test_the_checker_finds_each_planted_breach(): void
    {
        $this->sqliteOnly();
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->post($this->ledger, EntryDraft::forRef('fx', '1', 'p', '2026-01-11', 'FX')
            ->increase('1100', 100, currency: 'EUR', baseAmount: 110)->increase('4000', 100, currency: 'EUR', baseAmount: 110));
        $cases = [
            'entries_well_formed' => [
                fn () => DB::table('accounting_transfers')->where('currency', 'EUR')->update(['base_amount' => -5]),
                fn () => DB::table('accounting_transfers')->where('currency', 'USD')->update(['amount' => 0, 'base_amount' => 0]),
                fn () => DB::table('accounting_transfers')->where('currency', 'USD')->update(['base_amount' => DB::raw('amount + 1')]),
                fn () => DB::table('accounting_transfers')->where('currency', 'USD')->update(['credit_party_type' => 'x']),
            ],
            'entries_within_their_period' => [
                fn () => DB::table('accounting_periods')->where('key', '2026-01')->update(['starts_on' => '2026-01-11']),
                fn () => DB::table('accounting_periods')->where('key', '2026-01')->update(['ends_before' => '2026-01-10']),
            ],
            'transfers_match_their_accounts' => [
                fn () => DB::table('accounting_accounts')->where('code', '1100')->update(['is_postable' => false]),
                fn () => DB::table('accounting_accounts')->where('code', '1100')->update(['parties' => 'required']),
                fn () => DB::table('accounting_accounts')->where('code', '1100')->update(['parties' => 'none']) && DB::table('accounting_transfers')->where('currency', 'USD')->limit(1)->update(['debit_party_type' => 't', 'debit_party_id' => '1']),
                fn () => DB::table('accounting_accounts')->where('code', '1100')->update(['fixed_currency' => 'USD']),
            ],
        ];
        $snapshot = DB::table('accounting_transfers')->get()->map(fn ($r) => (array) $r)->all();
        foreach ($cases as $name => $plants) {
            foreach ($plants as $i => $plant) {
                DB::beginTransaction();
                $plant();
                $found = $this->names();
                $messages = implode(' | ', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
                DB::rollBack();
                $this->assertContains($name, $found, "{$name} #{$i} planted but not found: ".implode(',', $found));
                if ($name === 'entries_within_their_period') {
                    $this->assertStringContainsString('dated outside its period', $messages, "#{$i}");
                }
            }
        }
    }

    public function test_the_checker_finds_a_balance_one_unit_below_zero(): void
    {
        $this->sqliteOnly();
        $this->accounting->seedChart($this->ledger, [['code' => '2170', 'name' => 'Customer credit', 'type' => 'liability']]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '1', 'up', '2026-03-10', 'Credit')->increase('1100', 100)->increase('2170', 100));
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '2', 'dn', '2026-03-10', 'Refund')->decrease('2170', 101)->decrease('1100', 101));
        DB::table('accounting_accounts')->where('code', '2170')->update(['never_negative' => true]);
        $this->assertContains('never_negative_balances', $this->names());
    }

    public function test_the_checker_finds_a_tampered_closed_period(): void
    {
        $this->sqliteOnly();
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame([], $this->accounting->verify()->breaches);

        DB::table('accounting_period_balances')->where('net_amount', 1000)->update(['net_amount' => 1001]);
        $m = implode(' | ', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
        $this->assertStringContainsString('stored totals of period 2026-01 disagree', $m);
        DB::table('accounting_period_balances')->where('net_amount', 1001)->update(['net_amount' => 1000]);

        DB::table('accounting_periods')->where('key', '2026-01')->update(['entry_count' => 99]);
        $m = implode(' | ', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches));
        $this->assertStringContainsString('changed since its close', $m);
    }

    public function test_the_checker_finds_a_contra_balance_below_zero(): void
    {
        $this->sqliteOnly();
        $this->accounting->seedChart($this->ledger, [['code' => '1190', 'name' => 'Allowance', 'type' => 'asset', 'contra' => true]]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('a', '1', 'up', '2026-03-10', 'Allowance')->increase('1190', 500)->increase('5000', 500));
        $this->accounting->post($this->ledger, EntryDraft::forRef('a', '2', 'dn', '2026-03-10', 'Write-off')->decrease('1190', 600)->decrease('5000', 600));
        DB::table('accounting_accounts')->where('code', '1190')->update(['never_negative' => true]);
        $this->assertContains('never_negative_balances', $this->names());
    }
}
