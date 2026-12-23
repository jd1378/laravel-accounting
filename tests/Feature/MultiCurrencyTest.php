<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;
use Jd1378\Accounting\Exceptions\CannotReverse;

/**
 * Base currency USD (2 decimals). Wallets in USDT (6 decimals).
 * 1 USDT = 100 cents unless a test says otherwise.
 */
class MultiCurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->useExchangeAccount('7900');
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT hot wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
            ['code' => '1250', 'name' => 'USDT receivables', 'type' => 'asset', 'fixed_currency' => 'USDT', 'parties' => 'required'],
            ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'revaluable' => true],
            ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
        ]);
    }

    private function deposit(string $ref, int $usdt, int $cents, string $date = '2026-03-10'): EntryDraft
    {
        return EntryDraft::forRef('dep', $ref, 'deposit', $date, 'Deposit')
            ->increase('1150', $usdt, currency: 'USDT', baseAmount: $cents)
            ->increase('2150', $usdt, $this->customer, 'USDT', $cents);
    }

    private function buyUsdt(string $ref, int $usdt, int $cents, string $date = '2026-03-10'): EntryDraft
    {
        return EntryDraft::forRef('swap', $ref, 'convert', $date, 'Buy USDT')
            ->increase('1150', $usdt, currency: 'USDT', baseAmount: $cents)
            ->decrease('1100', $cents);
    }

    public function test_a_single_currency_entry_needs_no_exchange_rows(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->deposit('1', 100_000000, 10_000));

        $this->assertSame(1, $entry->transfer_count);
        $balance = $this->accounting->balance($this->ledger->account('2150'), party: $this->customer);
        $this->assertSame(['USDT', 100_000000, 10_000], [$balance->currency, $balance->amount, $balance->baseAmount]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_an_exchange_goes_through_the_exchange_account(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));

        $this->assertSame(2, $entry->transfer_count);
        $this->assertEqualsCanonicalizing(
            [['1150', '7900', 'USDT', 100_000000, 10_000, 'exchange'], ['7900', '1100', 'USD', 10_000, 10_000, 'exchange']],
            $entry->transfers->map(fn ($t) => [$t->debitAccount->code, $t->creditAccount->code, $t->currency, $t->amount, $t->base_amount, $t->kind->value])->all(),
        );
        $this->assertSame(0, $this->bal('7900'));                     // a fair exchange is no result
        $this->assertSame(100_000000, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT')->amount); // open position
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_revaluation_and_a_later_sale_book_the_exchange_result(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));

        $rate = fn ($account, string $currency, int $amount): int => intdiv($amount * 110, 1_000000);
        $reval = $this->accounting->revalue($this->ledger, '2026-03-14', $rate);
        $this->assertSame(11_000, $this->bal('1150'));
        $this->assertSame(1_000, $this->bal('7900'));
        $this->assertSame($reval->getKey(), $this->accounting->revalue($this->ledger, '2026-03-14', $rate)->getKey());

        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '2', 'convert', '2026-03-15', 'Sell USDT')
            ->increase('1100', 11_000)
            ->decrease('1150', 100_000000, currency: 'USDT', baseAmount: 11_000));

        $wallet = $this->accounting->balance($this->ledger->account('1150'));
        $this->assertSame([0, 0], [$wallet->amount, $wallet->baseAmount]);
        $this->assertSame(1_000, $this->bal('7900'));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT')->amount);
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_revaluation_works_per_party(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 50_000000, 5_000));

        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $amount) => intdiv($amount * 90, 1_000000));

        $this->assertSame(4_500, $this->bal('2150', null, $this->customer));
        $this->assertSame(4_500, $this->bal('1150'));
        $this->assertSame(0, $this->bal('7900'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_conversion_rounding_of_one_per_line_lands_on_the_exchange_account(): void
    {
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('split', '1', 'r', '2026-03-10', 'split')
            ->increase('1150', 3_000000, currency: 'USDT', baseAmount: 301)
            ->increase('2150', 1_000000, $this->customer, 'USDT', 100)
            ->increase('2150', 2_000000, $this->customer, 'USDT', 200));

        $this->assertSame(3, $entry->transfer_count);
        $this->assertSame(1, $this->bal('7900'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_typos_are_refused_not_booked_as_exchange_results(): void
    {
        foreach ([
            // value off by far more than rounding, no exchange
            EntryDraft::forRef('t', '1', 'r', '2026-03-10', 'x')
                ->increase('1150', 3_000000, currency: 'USDT', baseAmount: 3_000)
                ->increase('2150', 3_000000, $this->customer, 'USDT', 300),
            // an exchange whose base amount was mistyped
            EntryDraft::forRef('t', '2', 'r', '2026-03-10', 'x')
                ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 100_000)
                ->decrease('1100', 10_000),
            // units moving in one currency only
            EntryDraft::forRef('t', '3', 'r', '2026-03-10', 'x')
                ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
                ->increase('2150', 90_000000, $this->customer, 'USDT', 10_000),
        ] as $i => $draft) {
            try {
                $this->accounting->post($this->ledger, $draft);
                $this->fail("typo {$i} posted");
            } catch (InvalidEntry) {
            }
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_realized_difference_at_settlement_is_explicit(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-03-01', 'Invoice')
            ->increase('1250', 100_000000, $this->customer, 'USDT', 10_000)
            ->increase('4000', 10_000));
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'payment', '2026-03-10', 'Payment')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 11_000)
            ->decrease('1250', 100_000000, $this->customer, 'USDT', 10_000)
            ->exchangeGain('USDT', 1_000));

        $this->assertSame(0, $this->bal('1250', null, $this->customer));
        $this->assertSame(1_000, $this->bal('7900'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_account_and_currency_rules(): void
    {
        $cases = [
            'the exchange account is not writable' => EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')->increase('7900', 100)->increase('1100', 100),
            'a fixed-currency account refuses others' => EntryDraft::forRef('x', '2', 'r', '2026-03-10', 'x')->increase('1150', 300)->decrease('1100', 300),
            'an undefined currency' => EntryDraft::forRef('x', '3', 'r', '2026-03-10', 'x')
                ->increase('1100', 300, currency: 'XYZ', baseAmount: 300)->increase('4000', 300, currency: 'XYZ', baseAmount: 300),
            'a foreign line needs its base amount' => EntryDraft::forRef('x', '4', 'r', '2026-03-10', 'x')
                ->increase('1150', 3_000000, currency: 'USDT')->increase('2150', 3_000000, $this->customer, 'USDT', 300),
        ];
        foreach ($cases as $what => $draft) {
            try {
                $this->accounting->post($this->ledger, $draft);
                $this->fail($what);
            } catch (InvalidEntry) {
            }
        }
        $this->useExchangeAccount('1150');
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
    }

    public function test_a_revaluable_exchange_account_is_refused(): void
    {
        // An asset-type exchange account (revenue cannot be revaluable at all).
        $this->accounting->seedChart($this->ledger, [['code' => '7950', 'name' => 'Currency position', 'type' => 'asset', 'revaluable' => true]]);
        $this->useExchangeAccount('7950');

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
    }

    public function test_a_reversed_revaluation_can_be_redone_at_another_rate(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);

        $first = $this->accounting->revalue($this->ledger, '2026-03-14', $at(110));
        $this->accounting->reverse($this->ledger, $first, 'wrong rate');
        $this->assertSame([10_000, 0], [$this->bal('1150'), $this->bal('7900')]);

        $second = $this->accounting->revalue($this->ledger, '2026-03-14', $at(105));

        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertSame('revaluation:2', $second->purpose);
        $this->assertSame([10_500, 500], [$this->bal('1150'), $this->bal('7900')]);
        $this->assertSame(100_000000, $this->accounting->balance($this->ledger->account('1150'))->amount);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_the_year_end_close_moves_value_and_leaves_foreign_units(): void
    {
        $this->freezeAt('2027-01-10 10:00:00');
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-06-10', 'USDT invoice')
            ->increase('1250', 100_000000, $this->customer, 'USDT', 10_000)
            ->increase('4000', 100_000000, currency: 'USDT', baseAmount: 10_000));

        $close = $this->accounting->postYearEndClose($this->ledger, '2026', '3900');

        // P&L is measured in the base currency: its value moves to retained
        // earnings, while the USDT units stay on the revenue account (the
        // closing rows move base amount only).
        $sales = $this->accounting->balance($this->ledger->account('4000'), currency: 'USDT');
        $retained = $this->accounting->balance($this->ledger->account('3900'), currency: 'USDT');
        $this->assertSame([100_000000, 0], [$sales->amount, $sales->baseAmount]);
        $this->assertSame([0, 10_000], [$retained->amount, $retained->baseAmount]);
        $this->assertSame([0, 10_000], [$this->bal('4000'), $this->bal('3900')]);
        $this->assertSame(['closing'], $close->transfers->map(fn ($t) => $t->kind->value)->unique()->values()->all());
        $this->assertSame(10_000, $this->accounting->incomeStatement($this->ledger, '2026-01-01', '2026-12-31')->netIncome());
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_the_exchange_account_code_matches_byte_for_byte(): void
    {
        // A lookup that ignored case or trailing spaces would use 7900 as the
        // exchange account while the direct-write guard compares '7900 '.
        $this->accounting->seedChart($this->ledger, [['code' => 'FXR', 'name' => 'Exchange result', 'type' => 'revenue']]);
        foreach (['7900 ', 'fxr'] as $code) {
            $this->useExchangeAccount($code);
            try {
                $this->accounting->post($this->ledger, $this->buyUsdt($code, 100_000000, 10_000));
                $this->fail("exchanged through {$code}");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('must exist in this ledger', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->ledger->entries()->count());
    }

    public function test_mixed_currencies_need_an_exchange_account(): void
    {
        $this->useExchangeAccount(null);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
    }

    public function test_a_reversal_of_an_exchange_mirrors_both_amounts(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));

        $this->accounting->reverse($this->ledger, $entry, 'wrong wallet');

        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1150'))->amount);
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT')->amount);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_closed_periods_roll_forward_foreign_and_party_balances(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 7_000000, 700, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, $this->deposit('2', 1_000000, 100));

        $this->assertSame(8_000000, $this->accounting->balance($this->ledger->account('1150'))->amount);
        $this->assertSame(7_000000, $this->accounting->balance($this->ledger->account('1150'), '2026-02-01')->amount);
        $this->assertSame(8_000000, $this->accounting->balance($this->ledger->account('2150'), party: $this->customer)->amount);
        $statement = $this->accounting->statement($this->ledger->account('1150'), '2026-03-01', '2026-03-31', currency: 'USDT')->all();
        $this->assertSame(8_000000, $statement[0]->balance);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_revaluation_cannot_be_backdated_before_a_later_one(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));

        $this->expectException(InvalidEntry::class);
        $this->accounting->revalue($this->ledger, '2026-03-10', fn ($a, $c, int $u) => intdiv($u * 105, 1_000000));
    }

    public function test_sums_past_64_bits_are_refused_not_crashed(): void
    {
        config(['accounting.posting.max_line_amount' => null]); // reach the sums, not the typo guard
        $drafts = [
            // The exchange-account lines merge past PHP_INT_MAX.
            EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')
                ->decrease('1100', 100, currency: 'USDT', baseAmount: PHP_INT_MAX)
                ->increase('5000', 100, currency: 'USDT', baseAmount: 0)
                ->exchangeLoss('USDT', PHP_INT_MAX)->exchangeLoss('USDT', 1),
            // A currency nets to exactly PHP_INT_MIN, whose negation does not fit.
            EntryDraft::forRef('x', '2', 'r', '2026-03-10', 'x')
                ->decrease('1100', PHP_INT_MAX, currency: 'USDT', baseAmount: PHP_INT_MAX)
                ->increase('4000', 1, currency: 'USDT', baseAmount: 1)
                ->increase('5000', PHP_INT_MAX, currency: 'EUR', baseAmount: PHP_INT_MAX)
                ->increase('5000', 1),
        ];
        foreach ($drafts as $draft) {
            try {
                $this->accounting->preview($this->ledger, $draft);
                $this->fail('overflowing entry accepted');
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('overflow', $e->getMessage());
            }
        }
    }

    public function test_revaluation_uses_a_usable_exchange_account(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
        $rate = fn ($a, $c, int $u) => intdiv($u * 110, 1_000000);

        $this->ledger->account('7900')->update(['archived_at' => now()]);
        try {
            $this->accounting->revalue($this->ledger, '2026-03-14', $rate);
            $this->fail('revalued into an archived exchange account');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('Exchange account', $e->getMessage());
        }
    }

    public function test_revaluation_dates_are_capped_like_postings(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));

        $this->expectException(InvalidEntry::class);
        $this->accounting->revalue($this->ledger, '2030-01-01', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));
    }

    public function test_a_reversed_revaluation_no_longer_blocks_earlier_dates(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
        $later = $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));
        $this->accounting->reverse($this->ledger, $later, 'wrong rate');

        // Back at cost: an unchanged run posts nothing and returns no reversed entry.
        $this->assertNull($this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 100, 1_000000)));
        $earlier = $this->accounting->revalue($this->ledger, '2026-03-12', fn ($a, $c, int $u) => intdiv($u * 105, 1_000000));

        $this->assertSame(10_500, $this->accounting->balance($this->ledger->account('1150'))->baseAmount);
        $this->assertSame('2026-03-12', $earlier->entry_date->toDateString());
    }

    public function test_base_reads_do_not_add_up_units_of_different_currencies(): void
    {
        $this->startBooksOn('2026-02-01');
        // Each currency's units fit 64 bits; their meaningless sum does not.
        foreach (['USDT', 'EUR'] as $i => $currency) {
            foreach (['2026-02-10', '2026-03-10'] as $j => $date) {
                $this->accounting->post($this->ledger, EntryDraft::forRef('big', "{$i}{$j}", 'sale', $date, 'Big sale')
                    ->increase('1100', 3_000_000_000_000_000_000, currency: $currency, baseAmount: 100)
                    ->increase('4000', 3_000_000_000_000_000_000, currency: $currency, baseAmount: 100));
            }
        }
        $this->accounting->hardClosePeriod($this->ledger, '2026-02');

        $this->assertSame(400, $this->accounting->baseBalance($this->ledger->account('1100')));
        $this->assertSame(400, collect($this->accounting->trialBalance($this->ledger)->rows)->firstWhere('code', '1100')->debit());
        $this->assertSame(6_000_000_000_000_000_000, $this->accounting->balance($this->ledger->account('1100'), currency: 'EUR')->amount);
    }

    public function test_revaluation_totals_past_64_bits_are_refused(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 100_000000, 10_000));
        foreach (['2', '3'] as $ref) {
            $other = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => "Other {$ref}"]);
            $this->accounting->post($this->ledger, EntryDraft::forRef('dep', $ref, 'deposit', '2026-03-10', 'Deposit')
                ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
                ->increase('2150', 100_000000, $other, 'USDT', 10_000));
        }

        // Three user balances each re-measured to -4e18 (each below 2^62): their exchange total passes 64 bits.
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('overflow');
        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $units) => $units < 0 ? -4_000_000_000_000_000_000 : 20_000);
    }

    public function test_an_exchange_result_the_lines_do_not_carry_is_refused(): void
    {
        $results = ['gain' => fn (EntryDraft $d) => $d->exchangeGain('USDT', 1), 'loss' => fn (EntryDraft $d) => $d->exchangeLoss('USDT', 1)];
        foreach ($results as $what => $result) {
            $drafts = [
                // no USDT moves at all: the result would earn its own rounding slack
                $result(EntryDraft::forRef('t', "{$what}-1", 'p', '2026-03-10', 'x')->increase('1100', 1000)->increase('4000', 1000)),
                // USDT moves but its base amounts balance: a rounding row would cancel the result
                $result(EntryDraft::forRef('t', "{$what}-2", 'p', '2026-03-10', 'x')
                    ->increase('1150', 100, currency: 'USDT', baseAmount: 300)
                    ->increase('2150', 100, $this->customer, 'USDT', 300)),
            ];
            foreach ($drafts as $i => $draft) {
                try {
                    $this->accounting->post($this->ledger, $draft);
                    $this->fail("a 1-unit exchange {$what} ({$i}) was dropped");
                } catch (InvalidEntry) {
                }
            }
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_result_in_a_currency_that_does_not_move_says_so(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('The exchange result in USDT (-50) is not carried by the base amounts of the USDT lines');
        $this->accounting->post($this->ledger, EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->increase('1100', 10, currency: 'EUR', baseAmount: 1050)
            ->increase('4000', 1000)
            ->exchangeGain('USDT', 50));
    }

    public function test_a_redo_after_reversing_a_revaluation_in_a_soft_closed_month(): void
    {
        $this->startBooksOn('2026-03-01');
        $this->freezeAt('2026-04-10 10:00:00');
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $this->accounting->softClosePeriod($this->ledger, '2026-03');
        $at110 = fn ($a, $c, int $u): int => intdiv($u * 110, 1_000000);

        $first = $this->accounting->revalue($this->ledger, '2026-03-14', $at110);
        // An adjusting original: its mirror still fits its soft-closed date.
        $reversal = $this->accounting->reverse($this->ledger, $first, 'wrong run');
        $this->assertSame('2026-03-14', $reversal->entry_date->toDateString());
        $this->assertSame(10_000, $this->bal('1150'));

        $redo = $this->accounting->revalue($this->ledger, '2026-03-14', $at110);
        $this->assertNotNull($redo);
        $this->assertSame('revaluation:2', $redo->purpose);
        $this->assertSame([11_000, 11_000], [$this->bal('1150'), $this->bal('1150', '2026-03-14')]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_an_earlier_revaluation_is_not_reversed_under_a_later_one(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $first = $this->accounting->revalue($this->ledger, '2026-03-10', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));
        $later = $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 105, 1_000000));

        try {
            $this->accounting->reverse($this->ledger, $first, 'rate error');
            $this->fail('reversed a revaluation a later one builds on');
        } catch (CannotReverse) {
        }
        $this->assertSame(10_500, $this->bal('1150'));

        // Latest first, then the earlier one.
        $this->accounting->reverse($this->ledger, $later, 'rate error');
        $this->accounting->reverse($this->ledger, $first, 'rate error');
        $this->assertSame(10_000, $this->bal('1150'));
    }

    public function test_the_line_cap_applies_to_each_line_not_each_transfer(): void
    {
        config(['accounting.posting.max_line_amount' => 100]);
        // 150 splits into transfers of 100 and 50 against the two credits.
        $draft = EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->increase('1100', 150)->increase('4000', 100)->increase('2300', 50);

        foreach (['preview', 'post'] as $method) {
            try {
                $this->accounting->{$method}($this->ledger, $draft);
                $this->fail("{$method} accepted a line over the cap");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('Base amount 150 on 1100 exceeds', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_retrying_a_revaluation_reversal_under_a_later_run_returns_the_reversal(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $first = $this->accounting->revalue($this->ledger, '2026-03-10', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));
        $reversal = $this->accounting->reverse($this->ledger, $first, 'rate error');
        // The reversed run no longer stands, so a later run is allowed...
        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 105, 1_000000));

        // ...and a retry of the committed reversal is a replay, not a refusal.
        $this->assertSame($reversal->getKey(), $this->accounting->reverse($this->ledger, $first, 'rate error')->getKey());
        $this->assertSame(10_500, $this->bal('1150'));
    }

    public function test_a_declared_exchange_result_must_equal_the_gap_its_lines_carry(): void
    {
        // The lines differ by 1000; a declared 999 would be rewritten to 1000 by the rounding row.
        $draft = fn (int $gain) => EntryDraft::forRef('t', (string) $gain, 'p', '2026-03-10', 'Settle')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 11_000)
            ->decrease('1250', 100_000000, $this->customer, 'USDT', 10_000)
            ->exchangeGain('USDT', $gain);

        try {
            $this->accounting->post($this->ledger, $draft(999));
            $this->fail('a 999 gain was booked as 1000');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('The exchange result in USDT (-999) is not carried by the base amounts', $e->getMessage());
        }
        $this->accounting->post($this->ledger, $draft(1_000));
        $this->assertSame(1_000, $this->bal('7900'));
    }

    public function test_the_exchange_account_is_a_revenue_or_expense_account(): void
    {
        // Its base balance is the exchange result: an asset would never be swept at year end.
        $this->accounting->seedChart($this->ledger, [['code' => '1960', 'name' => 'Currency position', 'type' => 'asset']]);
        $this->useExchangeAccount('1960');

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('be a revenue or expense account');
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
    }

    public function test_an_exchange_result_in_the_base_currency_is_refused(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('in a currency other than the base currency');
        $this->accounting->post($this->ledger, EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->increase('1100', 100)->increase('4000', 100)->exchangeGain('USD', 10));
    }

    public function test_a_direct_row_on_the_exchange_account_is_reported(): void
    {
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-03');
        \Illuminate\Support\Facades\DB::transaction(function () use ($period) {
            $id = (string) \Illuminate\Support\Str::ulid();
            \Illuminate\Support\Facades\DB::table('accounting_entries')->insert(['id' => $id, 'ledger_id' => $this->ledger->getKey(),
                'period_id' => $period->getKey(), 'entry_date' => '2026-03-10', 'description' => 'raw', 'source_type' => 'raw',
                'source_id' => '1', 'purpose' => 'raw', 'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1, 'created_at' => now()]);
            \Illuminate\Support\Facades\DB::table('accounting_transfers')->insert(['entry_id' => $id, 'ledger_id' => $this->ledger->getKey(),
                'entry_date' => '2026-03-10', 'seq' => 1, 'debit_account_id' => $this->ledger->account('7900')->getKey(),
                'credit_account_id' => $this->ledger->account('1100')->getKey(), 'currency' => 'USD', 'base_currency' => 'USD',
                'amount' => 500, 'base_amount' => 500, 'kind' => 'normal']);
        });

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertCount(1, preg_grep('/^transfers_match_their_accounts: debit side of transfer \d+ breaks/', $messages));
    }

    public function test_a_revaluation_is_not_dated_before_a_later_reversal_of_an_earlier_one(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-01-10'));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);
        $r1 = $this->accounting->revalue($this->ledger, '2026-01-31', $at(105));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->assertSame('2026-03-15', $this->accounting->reverse($this->ledger, $r1, 'wrong rate')->entry_date->toDateString());

        try {
            // Measured against 10_500 on 02-28, then the reversal takes 500 off again on 03-15.
            $this->accounting->revalue($this->ledger, '2026-02-28', $at(103));
            $this->fail('revalued under a later reversal of an earlier run');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('A reversal of an earlier revaluation is dated 2026-03-15', $e->getMessage());
        }

        $this->accounting->revalue($this->ledger, '2026-03-15', $at(103));
        $this->assertSame(10_300, $this->bal('1150'));
        $this->assertSame(300, $this->bal('7900'));
    }

    public function test_the_refusal_names_the_latest_reversal_that_blocks_a_revaluation(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-01-10'));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);
        $r1 = $this->accounting->revalue($this->ledger, '2026-01-31', $at(105));
        $r2 = $this->accounting->revalue($this->ledger, '2026-02-10', $at(104));
        $this->accounting->reverse($this->ledger, $r2, 'wrong rate', date: '2026-03-12');
        $this->accounting->reverse($this->ledger, $r1, 'wrong rate', date: '2026-03-14');

        try {
            $this->accounting->revalue($this->ledger, '2026-02-28', $at(103));
            $this->fail('revalued under later reversals of earlier runs');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('A reversal of an earlier revaluation is dated 2026-03-14', $e->getMessage());
        }
        $this->assertNotNull($this->accounting->revalue($this->ledger, '2026-03-14', $at(103)));
    }

    public function test_the_refusal_names_the_latest_later_revaluation(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-01-10'));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);
        $this->accounting->revalue($this->ledger, '2026-03-05', $at(105));
        $last = $this->accounting->revalue($this->ledger, '2026-03-10', $at(104));

        $this->assertRevaluationRefused('2026-03-01', 'A revaluation dated 2026-03-10 exists');

        // Reversed later, it still stood on 03-10: a run on that date would be refused for the reversal.
        $this->accounting->reverse($this->ledger, $last, 'auto-reverse', date: '2026-03-12');
        $this->assertRevaluationRefused('2026-03-01', 'A reversal of an earlier revaluation is dated 2026-03-12');
        $this->assertNotNull($this->accounting->revalue($this->ledger, '2026-03-12', $at(103)));
    }

    private function assertRevaluationRefused(string $date, string $message): void
    {
        try {
            $this->accounting->revalue($this->ledger, $date, fn ($a, $c, int $u): int => intdiv($u * 103, 1_000000));
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail("revalued on {$date}");
    }

    public function test_a_revaluation_never_puts_a_balance_where_verify_warns_of_it(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-01-10'));

        foreach ([PHP_INT_MAX, 2 ** 62] as $target) {
            try {
                $this->accounting->revalue($this->ledger, '2026-03-14', fn () => $target);
                $this->fail("revalued to {$target}");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('below 2^62', $e->getMessage());
            }
        }
        $this->accounting->revalue($this->ledger, '2026-03-14', fn () => 2 ** 62 - 1);
        $this->assertSame([], array_values(array_filter($this->accounting->verify()->breaches, fn ($b) => $b->invariant === 'balances_fit')));
    }

    public function test_a_revaluation_never_puts_an_accounts_parties_together_where_verify_warns_of_it(): void
    {
        $other = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => 'Other']);
        foreach ([$this->customer, $other] as $party) {
            $this->accounting->post($this->ledger, EntryDraft::forRef('dep', (string) $party->getKey(), 'deposit', '2026-03-10', 'Deposit')
                ->increase('1100', 100, currency: 'USDT', baseAmount: 100)
                ->increase('2150', 100, $party, 'USDT', 100));
        }

        try {
            $this->accounting->revalue($this->ledger, '2026-03-14', fn () => -(2 ** 61));
            $this->fail('two parties were revalued to 2^62 together');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('over all its parties', $e->getMessage());
        }
        $sizes = [2 ** 61, 2 ** 61 - 1];
        $this->accounting->revalue($this->ledger, '2026-03-14', function () use (&$sizes) {
            return -array_shift($sizes);
        });
        $this->assertSame([], preg_grep('/^account 2150 /', array_map(fn ($b) => $b->message, $this->accounting->verify()->breaches)));
    }

    public function test_a_declared_result_in_an_exchanged_currency_is_carried_exactly(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000));
        // Carried at 10_000, sold for 11_000: the gain is 1_000, not 1_001.
        $sell = fn (int $gain) => EntryDraft::forRef('swap', (string) $gain, 'convert', '2026-03-12', 'Sell USDT')
            ->decrease('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('1100', 11_000)
            ->exchangeGain('USDT', $gain);

        foreach ([1_001, 999] as $wrong) {
            try {
                $this->accounting->post($this->ledger, $sell($wrong));
                $this->fail("a declared gain of {$wrong} was booked as 1000");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('must balance exactly', $e->getMessage());
            }
        }
        $this->accounting->post($this->ledger, $sell(1_000));
        $this->assertSame([1_000, 0], [$this->bal('7900'), $this->bal('1150')]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_holding_sold_at_its_current_value_instead_of_its_carrying_value_is_reported(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1160', 'name' => 'USDT at cost', 'type' => 'asset', 'fixed_currency' => 'USDT'],
            ['code' => '1170', 'name' => 'USDT at cost, other', 'type' => 'asset', 'fixed_currency' => 'USDT'],
        ]);
        $buy = fn (string $code) => EntryDraft::forRef('buy', $code, 'convert', '2026-03-10', 'Buy USDT')
            ->increase($code, 100_000000, currency: 'USDT', baseAmount: 10_000)->decrease('1100', 10_000);
        $this->accounting->post($this->ledger, $buy('1160'));
        $this->accounting->post($this->ledger, $buy('1170'));

        // Right: relieve the carrying value, declare the gain.
        $this->accounting->post($this->ledger, EntryDraft::forRef('sell', '1160', 'convert', '2026-03-12', 'Sell USDT')
            ->decrease('1160', 100_000000, currency: 'USDT', baseAmount: 10_000)->increase('1100', 11_000)->exchangeGain('USDT', 1_000));
        $this->assertTrue($this->accounting->verify()->ok());

        // Wrong: relieved at today's value, the gain stays on the asset.
        $this->accounting->post($this->ledger, EntryDraft::forRef('sell', '1170', 'convert', '2026-03-12', 'Sell USDT')
            ->decrease('1170', 100_000000, currency: 'USDT', baseAmount: 11_000)->increase('1100', 11_000));
        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertSame(['empty_holdings_carry_no_value: account 1170 holds no USDT but carries -1000 in the base currency'], $messages);
    }

    public function test_a_later_revaluation_reversed_on_a_later_date_still_blocks_an_earlier_run(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);
        $later = $this->accounting->revalue($this->ledger, '2026-03-12', $at(120));
        // Auto-reversed the next day: it stands on 03-12.
        $this->accounting->reverse($this->ledger, $later, 'auto-reverse', date: '2026-03-13');

        try {
            $this->accounting->revalue($this->ledger, '2026-03-10', $at(110));
            $this->fail('revalued under a revaluation that stands on 03-12');
        } catch (InvalidEntry $e) {
            // Not 03-12, the run's own date: its reversal would refuse that one too.
            $this->assertStringContainsString('A reversal of an earlier revaluation is dated 2026-03-13', $e->getMessage());
        }
        $this->assertSame([12_000, 10_000], [$this->bal('1150', '2026-03-12'), $this->bal('1150', '2026-03-13')]);
    }

    public function test_an_earlier_revaluation_is_not_reversed_into_the_days_a_reversed_later_one_stood(): void
    {
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 100_000000, 10_000, '2026-03-01'));
        $at = fn (int $cents) => fn ($a, $c, int $u): int => intdiv($u * $cents, 1_000000);
        $first = $this->accounting->revalue($this->ledger, '2026-03-05', $at(110));
        $later = $this->accounting->revalue($this->ledger, '2026-03-12', $at(120));
        $this->accounting->reverse($this->ledger, $later, 'auto-reverse', date: '2026-03-13');

        try {
            // Dated 03-05, it would leave 11_000 on 03-12 instead of the closing-rate 12_000.
            $this->accounting->reverse($this->ledger, $first, 'rate error');
            $this->fail('reversed under a revaluation that stood on 03-12');
        } catch (CannotReverse) {
        }

        // From the later one's reversal on, nothing stands on top of it.
        $this->accounting->reverse($this->ledger, $first, 'rate error', date: '2026-03-13');
        $this->assertSame([12_000, 10_000], [$this->bal('1150', '2026-03-12'), $this->bal('1150', '2026-03-13')]);
    }

    public function test_a_revaluation_is_not_dated_after_today(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 100_000000, 10_000));
        // A rate of a later date is not known, and a posting before that date would leave the run's value behind.
        try {
            $this->accounting->revalue($this->ledger, '2026-03-31', fn ($a, $c, int $units) => intdiv($units * 105, 1_000_000));
            $this->fail('a future-dated revaluation was posted');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('on or before today', $e->getMessage());
        }
        $this->assertNotNull($this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units * 105, 1_000_000)));
    }

    public function test_a_revaluation_target_keeps_the_sign_of_its_units(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 100_000000, 10_000));
        // A magnitude for the user balance (debit-positive -100 USDT) would book about twice the liability as a gain.
        try {
            $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $units) => intdiv(abs($units) * 105, 1_000_000));
            $this->fail('a liability was revalued to a debit balance');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('debit-positive', $e->getMessage());
        }
        $this->assertSame(1, $this->entryCount());

        // A balance with no units is worth nothing (one left empty in both units and base is not even asked).
        $this->accounting->post($this->ledger, EntryDraft::forRef('wd', '1', 'withdraw', '2026-03-11', 'Withdrawal')
            ->decrease('1150', 100_000000, currency: 'USDT', baseAmount: 9_000)
            ->decrease('2150', 100_000000, $this->customer, 'USDT', 9_000));
        try {
            $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $units) => 1);
            $this->fail('a value was given to no units');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('0 for no units', $e->getMessage());
        }
    }

    public function test_the_rounding_tolerance_stops_at_one_per_converting_line(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '1110', 'name' => 'EUR bank', 'type' => 'asset', 'fixed_currency' => 'EUR']]);
        $netZero = fn (string $ref, int $gap) => EntryDraft::forRef('r', $ref, 'r', '2026-03-10', 'x')
            ->increase('1150', 1_000000, currency: 'USDT', baseAmount: 100 + $gap)
            ->increase('2150', 1_000000, $this->customer, 'USDT', 100);
        $exchange = fn (string $ref, int $gap) => EntryDraft::forRef('x', $ref, 'r', '2026-03-10', 'x')
            ->increase('1150', 1_000000, currency: 'USDT', baseAmount: 100 + $gap)
            ->decrease('1100', 100);
        $cases = [
            // [draft, posts?, what]
            [$netZero('a', 2), true, 'a net-zero currency: its two lines absorb 2'],
            [$netZero('b', 3), false, 'a net-zero currency: 3 on two lines'],
            [$exchange('c', 1), true, 'an exchange: its one converting line absorbs 1'],
            [$exchange('d', 2), false, 'an exchange: 2 on one converting line'],
            // Pooled over the entry this would pass (3 on three converting
            // lines), but each net-zero currency is capped by its own lines.
            [$netZero('e', 3)->increase('1110', 1_00, currency: 'EUR', baseAmount: 110)->decrease('1100', 110), false, 'a net-zero currency inside a larger pool'],
            // A result folded into an exchange row earns no tolerance.
            [EntryDraft::forRef('x', 'f', 'r', '2026-03-10', 'x')->increase('1150', 1_000000, currency: 'USDT', baseAmount: 100)
                ->decrease('1100', 98)->exchangeGain('USDT', 1), false, 'a folded result one off'],
        ];
        foreach ($cases as [$draft, $posts, $what]) {
            try {
                $this->accounting->post($this->ledger, $draft);
                $this->assertTrue($posts, "posted {$what}");
            } catch (InvalidEntry $e) {
                $this->assertFalse($posts, "refused {$what}: {$e->getMessage()}");
            }
        }
        $this->assertSame(3, $this->bal('7900'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_an_exchange_result_takes_a_positive_amount_and_says_which_call_to_use(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('record a loss with exchangeLoss()');
        EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')->exchangeGain('USDT', -5);
    }

    public function test_balances_lists_every_currency_an_account_holds(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '1300', 'name' => 'Mixed wallet', 'type' => 'asset']]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'buy', '2026-03-10', 'Buy USDT')
            ->increase('1300', 2_000000, currency: 'USDT', baseAmount: 200)->decrease('1100', 200));
        $wallet = $this->ledger->account('1300');

        // balance() reads one currency, the base currency by default here.
        $this->assertSame(['USD', 0], [$this->accounting->balance($wallet)->currency, $this->accounting->balance($wallet)->amount]);
        $this->assertSame([['USDT', 2_000000, 200]], array_map(fn ($b) => [$b->currency, $b->amount, $b->baseAmount], $this->accounting->balances($wallet)));
        $this->assertSame([], $this->accounting->balances($this->ledger->account('2150')));
    }

    public function test_balances_reads_every_currency_of_one_party_as_of_a_date(): void
    {
        $other = \Jd1378\Accounting\Tests\Fixtures\Customer::query()->create(['name' => 'Other']);
        $owe = fn (string $ref, $party, int $amount, string $currency, int $base, string $date) => EntryDraft::forRef('x', $ref, 'owe', $date, 'Owe')
            ->increase('1200', $amount, $party, currency: $currency, baseAmount: $base)
            ->decrease('1100', $amount, currency: $currency, baseAmount: $base);
        $this->accounting->post($this->ledger, $owe('1', $this->customer, 100, 'USD', 100, '2026-01-10'));
        $this->accounting->post($this->ledger, $owe('2', $this->customer, 5_000000, 'USDT', 50, '2026-01-20'));
        $this->accounting->post($this->ledger, $owe('3', $other, 7_000000, 'USDT', 70, '2026-01-20'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, $owe('4', $this->customer, 2_000000, 'USDT', 20, '2026-03-10'));
        $receivables = $this->ledger->account('1200');
        $shape = fn (array $balances) => array_map(fn ($b) => [$b->currency, $b->amount, $b->baseAmount], $balances);

        $this->assertSame([['USD', 100, 100], ['USDT', 7_000000, 70]], $shape($this->accounting->balances($receivables, party: $this->customer)));
        $this->assertSame([['USD', 100, 100], ['USDT', 5_000000, 50]], $shape($this->accounting->balances($receivables, '2026-02-28', $this->customer)));
        $this->assertSame([['USDT', 7_000000, 70]], $shape($this->accounting->balances($receivables, '2026-02-28', $other)));
        $this->assertSame([['USD', 100, 100], ['USDT', 14_000000, 140]], $shape($this->accounting->balances($receivables)));
        $this->assertSame([], $this->accounting->balances($receivables, '2026-01-09'));
    }

    public function test_a_statement_reads_a_fixed_currency_account_in_its_own_units(): void
    {
        $this->accounting->post($this->ledger, $this->deposit('1', 5_000000, 500));
        $this->accounting->post($this->ledger, $this->deposit('2', 2_000000, 210));
        $wallet = $this->ledger->account('2150');

        $lines = $this->accounting->statement($wallet, '2026-03-01', '2026-03-31', $this->customer)->all();
        $this->assertSame([['USDT', 5_000000], ['USDT', 7_000000]], array_map(fn ($l) => [$l->currency, $l->balance], $lines));
        $this->assertSame($this->accounting->balance($wallet, party: $this->customer)->amount, end($lines)->balance);

        // Without a fixed currency, base amounts across currencies.
        $this->accounting->post($this->ledger, $this->buyUsdt('1', 1_000000, 100));
        $cash = $this->accounting->statement($this->ledger->account('1100'), '2026-03-01', '2026-03-31')->all();
        $this->assertSame([[null, -100]], array_map(fn ($l) => [$l->currency, $l->balance], $cash));
    }
}
