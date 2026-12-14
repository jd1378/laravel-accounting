<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Models\Line;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

/**
 * Functional currency USD (2 decimals). Wallets in USDT (6 decimals).
 * 1 USDT = 100 cents here unless a test says otherwise.
 */
class MultiCurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['accounting.exchange.trading_account' => '7900']);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT hot wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
            ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'requires_party' => true, 'revaluable' => true],
            ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
        ]);
    }

    public function test_a_single_foreign_currency_entry_needs_no_trading_lines(): void
    {
        // A user deposits 100 USDT worth $100.00.
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('2150', 100_000000, $this->customer, currency: 'USDT', baseAmount: 10_000));

        $this->assertSame(2, $entry->line_count);
        $this->assertSame(100_000000, $this->accounting->balance($this->ledger->account('2150'), null, $this->customer, currency: 'USDT'));
        $this->assertSame(10_000, $this->accounting->balance($this->ledger->account('2150')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_an_exchange_is_netted_through_the_trading_account(): void
    {
        // Buy 100 USDT for $100.00 cash.
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));

        $this->assertSame(4, $entry->line_count);
        $trading = Line::query()->where('entry_id', $entry->getKey())->where('account_id', $this->ledger->account('7900')->getKey())->orderBy('line_no')->get();
        $this->assertSame([['USDT', -100_000000, -10_000], ['USD', 10_000, 10_000]],
            $trading->map(fn ($l) => [$l->currency, $l->amount, $l->base_amount])->all());
        // A fair exchange is no FX result.
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900')));
        // ...but the trading account shows the open USDT position.
        $this->assertSame(100_000000, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_revaluation_and_a_later_sale_book_the_fx_result(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));

        // USDT rises to $1.10: the wallet is now worth $110.00.
        $rate = fn ($account, string $currency, int $units): int => intdiv($units * 110, 1_000000);
        $reval = $this->accounting->revalue($this->ledger, '2026-03-14', $rate);
        $this->assertNotNull($reval);
        $this->assertSame(11_000, $this->accounting->balance($this->ledger->account('1150')));
        $this->assertSame(1_000, $this->accounting->balance($this->ledger->account('7900'))); // $10 gain

        // Re-running with nothing changed posts nothing.
        $this->assertSame($reval->getKey(), $this->accounting->revalue($this->ledger, '2026-03-14', $rate)->getKey());

        // Sell all 100 USDT for $110.00: the wallet empties at its book value.
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '2', 'convert', '2026-03-15', 'Sell USDT')
            ->debit('1100', 11_000)
            ->credit('1150', 100_000000, currency: 'USDT', baseAmount: 11_000));

        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1150'), currency: 'USDT'));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1150')));
        $this->assertSame(1_000, $this->accounting->balance($this->ledger->account('7900')));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT'));
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_revaluation_respects_parties_on_control_accounts(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->debit('1150', 50_000000, currency: 'USDT', baseAmount: 5_000)
            ->credit('2150', 50_000000, $this->customer, currency: 'USDT', baseAmount: 5_000));

        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $units) => intdiv($units * 90, 1_000000));

        $this->assertSame(4_500, $this->accounting->balance($this->ledger->account('2150'), null, $this->customer));
        $this->assertSame(4_500, $this->accounting->balance($this->ledger->account('1150')));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_conversion_rounding_of_one_unit_per_line_is_absorbed(): void
    {
        // 3 USDT at a rate that rounds: 1.003 -> parts 1.00 + 2.01 vs total 3.01
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('fee', '1', 'r', '2026-03-10', 'split')
            ->debit('1150', 3_000000, currency: 'USDT', baseAmount: 301)
            ->credit('2150', 1_000000, $this->customer, currency: 'USDT', baseAmount: 100)
            ->credit('2150', 2_000000, $this->customer, currency: 'USDT', baseAmount: 200));

        // One cent of rounding lands on the trading (FX result) account.
        $this->assertSame(4, $entry->line_count);
        $this->assertSame(1, $this->accounting->balance($this->ledger->account('7900')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_value_mismatch_without_an_exchange_is_refused(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('typo', '1', 'r', '2026-03-10', 'typo')
            ->debit('1150', 3_000000, currency: 'USDT', baseAmount: 3_000)
            ->credit('2150', 3_000000, $this->customer, currency: 'USDT', baseAmount: 300));
    }

    public function test_a_foreign_line_needs_its_base_amount(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')
            ->debit('1150', 3_000000, currency: 'USDT')
            ->credit('2150', 3_000000, $this->customer, currency: 'USDT', baseAmount: 300));
    }

    public function test_an_account_with_a_currency_refuses_others(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')
            ->debit('1150', 300)->credit('1100', 300));
    }

    public function test_mixed_currencies_need_a_trading_account(): void
    {
        config(['accounting.exchange.trading_account' => null]);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));
    }

    public function test_an_undefined_currency_is_refused(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')
            ->debit('1100', 300, currency: 'XYZ', baseAmount: 300)->credit('4000', 300, currency: 'XYZ', baseAmount: 300));
    }

    public function test_a_reversal_of_an_exchange_mirrors_both_amounts(): void
    {
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));

        $this->accounting->reverse($entry, 'wrong wallet');

        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1150'), currency: 'USDT'));
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('7900'), currency: 'USDT'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_closed_periods_roll_forward_foreign_balances(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-01-10', 'Deposit')
            ->debit('1150', 7_000000, currency: 'USDT', baseAmount: 700)
            ->credit('2150', 7_000000, $this->customer, currency: 'USDT', baseAmount: 700));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '2', 'deposit', '2026-03-10', 'Deposit')
            ->debit('1150', 1_000000, currency: 'USDT', baseAmount: 100)
            ->credit('2150', 1_000000, $this->customer, currency: 'USDT', baseAmount: 100));

        $this->assertSame(8_000000, $this->accounting->balance($this->ledger->account('1150'), currency: 'USDT'));
        $this->assertSame(7_000000, $this->accounting->balance($this->ledger->account('1150'), '2026-02-01', currency: 'USDT'));
        $statement = $this->accounting->statement($this->ledger->account('1150'), '2026-03-01', '2026-03-31', currency: 'USDT')->all();
        $this->assertSame(8_000000, $statement[0]->balance);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_mistyped_value_in_an_exchange_is_refused_not_booked_as_fx(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 100_000)
            ->credit('1100', 10_000));
    }

    public function test_units_moving_in_one_currency_only_are_refused(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('2150', 90_000000, $this->customer, currency: 'USDT', baseAmount: 10_000));
    }

    public function test_a_realized_difference_at_settlement_is_explicit(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1250', 'name' => 'USDT receivables', 'type' => 'asset', 'fixed_currency' => 'USDT', 'requires_party' => true],
        ]);
        // Invoiced 100 USDT when worth $100; paid when worth $110.
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'issue', '2026-03-01', 'Invoice')
            ->debit('1250', 100_000000, $this->customer, currency: 'USDT', baseAmount: 10_000)
            ->credit('4000', 10_000));
        $this->accounting->post($this->ledger, EntryDraft::forRef('inv', '1', 'payment', '2026-03-10', 'Payment')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 11_000)
            ->credit('1250', 100_000000, $this->customer, currency: 'USDT', baseAmount: 10_000)
            ->exchangeGain('USDT', 1_000));

        $this->assertSame(0, $this->accounting->balance($this->ledger->account('1250'), null, $this->customer));
        $this->assertSame(1_000, $this->accounting->balance($this->ledger->account('7900')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_trading_account_must_take_every_currency(): void
    {
        config(['accounting.exchange.trading_account' => '1150']);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));
    }

    public function test_fingerprint_treats_explicit_base_currency_amounts_alike(): void
    {
        $a = $this->accounting->post($this->ledger, $this->sale('S1', 500));
        $b = $this->accounting->post($this->ledger, EntryDraft::forRef('test_sale', 'S1', 'issue', '2026-03-10', 'Sale S1')
            ->debit('1100', 500, currency: 'USD', baseAmount: 500)
            ->credit('4000', 500));

        $this->assertSame($a->getKey(), $b->getKey());
    }

    public function test_a_revaluation_cannot_be_backdated_before_a_later_one(): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('swap', '1', 'convert', '2026-03-01', 'Buy USDT')
            ->debit('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->credit('1100', 10_000));
        $this->accounting->revalue($this->ledger, '2026-03-14', fn ($a, $c, int $u) => intdiv($u * 110, 1_000000));

        $this->expectException(InvalidEntry::class);
        $this->accounting->revalue($this->ledger, '2026-03-10', fn ($a, $c, int $u) => intdiv($u * 105, 1_000000));
    }
}
