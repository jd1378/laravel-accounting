<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Str;
use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\InsufficientBalance;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\Fixtures\Invoice;
use Jd1378\Accounting\Tests\TestCase;
use Symfony\Component\Uid\Ulid;

/** never_negative balances and withdrawal holds, on USDT user wallets. */
class WalletTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1150', 'name' => 'USDT hot wallet', 'type' => 'asset', 'fixed_currency' => 'USDT'],
            ['code' => '2150', 'name' => 'User USDT balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2160', 'name' => 'Withdrawals pending', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true],
        ]);
    }

    private function deposit(string $ref, int $usdt, ?Customer $user = null): \Jd1378\Accounting\Models\Entry
    {
        return $this->accounting->post($this->ledger, EntryDraft::forRef('dep', $ref, 'deposit', '2026-03-10', 'Deposit')
            ->increase('1150', $usdt, currency: 'USDT', baseAmount: intdiv($usdt, 10_000))
            ->increase('2150', $usdt, $user ?? $this->customer, 'USDT', intdiv($usdt, 10_000)));
    }

    private function withdraw(string $ref, int $usdt): EntryDraft
    {
        return EntryDraft::forRef('wd', $ref, 'withdraw', '2026-03-11', 'Withdrawal')
            ->decrease('2150', $usdt, $this->customer, 'USDT', intdiv($usdt, 10_000))
            ->decrease('1150', $usdt, currency: 'USDT', baseAmount: intdiv($usdt, 10_000));
    }

    private function usdt(string $code, ?\Illuminate\Database\Eloquent\Model $party = null): int
    {
        return $this->accounting->balance($this->ledger->account($code), party: $party ?? $this->customer)->amount;
    }

    /** Units and base value of everything on a held account, over every hold. */
    private function pending(string $code = '2160'): array
    {
        $b = $this->accounting->balance($this->ledger->account($code));

        return [$b->amount, $b->baseAmount];
    }

    /** Units and base value one hold keeps on the held account. */
    private function heldFor(Invoice $withdrawal, string $code = '2161', ?string $asOf = null): array
    {
        $b = $this->accounting->balance($this->ledger->account($code), $asOf, party: $withdrawal);

        return [$b->amount, $b->baseAmount];
    }

    public function test_a_user_cannot_withdraw_more_than_they_have(): void
    {
        $this->deposit('1', 100_000000);
        $other = Customer::query()->create(['name' => 'Other']);
        $this->deposit('2', 500_000000, $other);

        try {
            $this->accounting->post($this->ledger, $this->withdraw('1', 150_000000));
            $this->fail('overdrew the wallet');
        } catch (InsufficientBalance) {
        }
        $this->accounting->post($this->ledger, $this->withdraw('2', 60_000000));

        $this->assertSame(40_000000, $this->usdt('2150'));
        $this->assertSame(500_000000, $this->usdt('2150', $other));
    }

    public function test_a_reversal_may_go_negative_and_is_reported(): void
    {
        $deposit = $this->deposit('1', 100_000000);
        $this->accounting->post($this->ledger, $this->withdraw('1', 60_000000));

        // The deposit turns out to be a mistake after the user spent part of it.
        $this->accounting->reverse($deposit, 'chargeback');

        $this->assertSame(-60_000000, $this->usdt('2150'));
        $breaches = $this->accounting->verify()->breaches;
        $this->assertSame(['never_negative_balances'], array_values(array_unique(array_map(fn ($b) => $b->invariant, $breaches))));
        $this->assertSame(-60_000000, $breaches[0]->context['balance']);
    }

    public function test_rows_without_a_party_are_their_own_balance(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2200', 'name' => 'Deposits', 'type' => 'liability', 'parties' => 'optional', 'never_negative' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('d', '1', 'in', '2026-03-10', 'in')
            ->increase('1100', 100)->increase('2200', 100, $this->customer));

        // The customer's 100 must not cover a withdrawal from the no-party balance.
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('d', '2', 'out', '2026-03-10', 'out')
                ->decrease('2200', 100)->decrease('1100', 100));
            $this->fail('the no-party balance went negative');
        } catch (InsufficientBalance) {
        }
        $this->accounting->post($this->ledger, EntryDraft::forRef('d', '3', 'out', '2026-03-10', 'out')
            ->decrease('2200', 100, $this->customer)->decrease('1100', 100));

        $this->assertSame(0, $this->accounting->baseBalance($this->ledger->account('2200')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_reversed_hold_cannot_end(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);

        $hold = $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);
        $this->accounting->reverse($hold, 'requested by mistake');

        $this->assertSame('reversed', $holds->status($withdrawal));
        $this->expectException(InvalidEntry::class);
        $holds->release($withdrawal);
    }

    public function test_a_reversed_outcome_opens_the_hold_again(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);

        $sent = $holds->settle($withdrawal, paidFrom: '1150');
        $this->accounting->reverse($sent, 'transaction failed on chain');
        $this->assertSame('held', $holds->status($withdrawal));

        $back = $holds->release($withdrawal);
        $this->assertSame('hold_end:2', $back->purpose);
        $this->assertSame('ended', $holds->status($withdrawal));
        $this->assertSame([100_000000, 0], [$this->usdt('2150'), $this->pending()[0]]);
        $this->assertSame($back->getKey(), $holds->release($withdrawal)->getKey());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_hold_is_placed_then_settled(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);

        $holds->place($withdrawal, from: '2150', heldIn: '2160', amount: 70_000000, party: $this->customer, currency: 'USDT', baseAmount: 7_000);
        $this->assertSame([30_000000, 70_000000], [$this->usdt('2150'), $this->pending()[0]]);
        $this->assertSame('held', $holds->status($withdrawal));

        // A second hold cannot take more than what is left.
        try {
            $holds->place(Invoice::query()->create(['number' => 'WD-2']), from: '2150', heldIn: '2160', amount: 50_000000,
                party: $this->customer, currency: 'USDT', baseAmount: 5_000);
            $this->fail('held more than available');
        } catch (InsufficientBalance) {
        }

        $holds->settle($withdrawal, paidFrom: '1150');
        $this->assertSame([30_000000, 0], [$this->usdt('2150'), $this->pending()[0]]);
        $this->assertSame(30_000000, $this->accounting->balance($this->ledger->account('1150'))->amount);
        $this->assertSame('ended', $holds->status($withdrawal));

        // Settling again is a no-op; releasing a settled hold is refused.
        $holds->settle($withdrawal, paidFrom: '1150');
        $this->expectException(InvalidEntry::class);
        $holds->release($withdrawal);
    }

    public function test_a_released_hold_gives_the_money_back(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);

        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);
        $holds->release($withdrawal);

        $this->assertSame([100_000000, 0], [$this->usdt('2150'), $this->pending()[0]]);
        $this->expectException(InvalidEntry::class);
        $holds->settle($withdrawal, paidFrom: '1150');
    }

    public function test_a_hold_is_not_reversed_while_its_outcome_stands(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $placed = $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);
        $sent = $holds->settle($withdrawal, paidFrom: '1150');

        try {
            $this->accounting->reverse($placed, 'mistake');
            $this->fail('refunded a hold that was already paid out');
        } catch (CannotReverse) {
        }
        $this->assertSame(30_000000, $this->usdt('2150'));

        // Undo the outcome first, then the hold itself.
        $this->accounting->reverse($sent, 'chain failed');
        $this->accounting->reverse($placed, 'cancelled');
        $this->assertSame(100_000000, $this->usdt('2150'));
        $this->assertSame(0, $this->pending()[0]);
        $this->assertSame('reversed', $holds->status($withdrawal));
    }

    public function test_a_hold_ends_for_a_party_hidden_by_a_global_scope(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);

        Customer::addGlobalScope('hidden', fn ($q) => $q->whereRaw('1 = 0')); // e.g. soft-deleted since
        try {
            $holds->release($withdrawal);
        } finally {
            Customer::clearBootedModels();
        }
        $this->assertSame(100_000000, $this->usdt('2150'));
    }

    public function test_a_contra_never_negative_account_is_guarded_on_its_own_side(): void
    {
        // A contra asset (e.g. an allowance) increases on the credit side.
        $this->accounting->seedChart($this->ledger, [
            ['code' => '1190', 'name' => 'Allowance', 'type' => 'asset', 'contra' => true, 'never_negative' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('a', '1', 'up', '2026-03-10', 'Allowance')
            ->increase('1190', 500)->increase('5000', 500));

        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('a', '2', 'down', '2026-03-10', 'Write-off')
                ->decrease('1190', 600)->decrease('5000', 600));
            $this->fail('took a contra account below zero');
        } catch (InsufficientBalance) {
        }
        $this->accounting->post($this->ledger, EntryDraft::forRef('a', '3', 'down', '2026-03-10', 'Write-off')
            ->decrease('1190', 500)->decrease('5000', 500));
        $this->assertSame(0, $this->bal('1190'));
    }

    public function test_a_never_negative_balance_is_guarded_per_currency(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2170', 'name' => 'Customer credit', 'type' => 'liability', 'never_negative' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '1', 'usd', '2026-03-10', 'Credit')->increase('1100', 100)->increase('2170', 100));
        $this->accounting->post($this->ledger, EntryDraft::forRef('c', '1', 'eur', '2026-03-10', 'Credit')
            ->increase('1100', 100, currency: 'EUR', baseAmount: 110)->increase('2170', 100, currency: 'EUR', baseAmount: 110));

        // Worth 210 in base, but only 100 of it is USD.
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('c', '2', 'refund', '2026-03-11', 'Refund')->decrease('2170', 150)->decrease('1100', 150));
            $this->fail('took the USD balance below zero on the strength of EUR');
        } catch (InsufficientBalance) {
        }
        $this->assertSame(100, $this->accounting->balance($this->ledger->account('2170'))->amount);
    }

    public function test_only_a_placement_made_by_place_can_end(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        // forHold() is private to Holds: this stands in for a raw or older writer.
        $forHold = \Closure::bind(fn (...$args) => EntryDraft::forHold(...$args), null, EntryDraft::class);
        $this->accounting->post($this->ledger, $forHold($withdrawal, 'hold', '2026-03-11', 'Hand-made hold')
            ->decrease('2150', 100_000000, $this->customer, 'USDT', 10_000)
            ->increase('2160', 60_000000, $this->customer, 'USDT', 6_000)
            ->increase('2160', 40_000000, $this->customer, 'USDT', 4_000));

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('not placed by Holds::place()');
        $this->accounting->holds($this->ledger)->settle($withdrawal, paidFrom: '1150');
    }

    public function test_a_hold_ends_after_its_party_row_is_deleted(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);

        \Illuminate\Support\Facades\DB::table('test_customers')->where('id', $this->customer->getKey())->delete(); // e.g. an erasure job
        $holds->release($withdrawal);

        $this->assertSame([100_000000, 0], [$this->usdt('2150'), $this->pending()[0]]);
    }

    public function test_a_second_settle_elsewhere_says_the_hold_already_ended(): void
    {
        $this->accounting->seedChart($this->ledger, [['code' => '1151', 'name' => 'USDT cold wallet', 'type' => 'asset', 'fixed_currency' => 'USDT']]);
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);
        $holds->settle($withdrawal, paidFrom: '1150');

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('already ended with another outcome');
        $holds->settle($withdrawal, paidFrom: '1151');
    }

    public function test_a_hold_refuses_accounts_of_another_ledger(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD');
        $this->accounting->seedChart($other, [['code' => '2150', 'name' => 'Balances', 'type' => 'liability', 'parties' => 'required']]);
        $this->deposit('1', 100_000000);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('its own ledger');
        $this->accounting->holds($this->ledger)->place(Invoice::query()->create(['number' => 'WD-1']), $other->account('2150'), '2160',
            70_000000, $this->customer, 'USDT', 7_000);
    }

    public function test_the_hold_purposes_belong_to_holds(): void
    {
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        foreach (['hold', 'hold_end', 'hold_end:2'] as $purpose) {
            foreach ([fn () => EntryDraft::for($withdrawal, $purpose, '2026-03-11', 'x'), fn () => EntryDraft::forRef('wd', '1', $purpose, '2026-03-11', 'x')] as $make) {
                try {
                    $make();
                    $this->fail("a draft took the purpose {$purpose}");
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString('reserved for Holds', $e->getMessage());
                }
            }
        }
        // Other purposes stay free, 'holdings' included.
        $this->assertSame('holdings', EntryDraft::for($withdrawal, 'holdings', '2026-03-11', 'x')->purpose);

        // Holds' own factory is not reachable from application code either.
        try {
            EntryDraft::forHold($withdrawal, 'hold_end', '2026-03-11', 'x');
            $this->fail('an application draft took a hold purpose through forHold()');
        } catch (\Error $e) {
            $this->assertStringContainsString('private method', $e->getMessage());
        }
    }

    public function test_place_does_not_replay_a_hold_that_was_reversed_or_ended(): void
    {
        $this->deposit('1', 100_000000);
        $holds = $this->accounting->holds($this->ledger);
        $place = fn (Invoice $w) => $holds->place($w, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);

        $first = Invoice::query()->create(['number' => 'WD-1']);
        $placed = $place($first);
        $this->assertSame($placed->getKey(), $place($first)->getKey(), 'a retry while held is a replay');
        $this->accounting->reverse($placed, 'cancelled');
        try {
            $place($first);
            $this->fail('a reversed hold was reported as held');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('already placed and is reversed', $e->getMessage());
        }

        $second = Invoice::query()->create(['number' => 'WD-2']);
        $place($second);
        $holds->release($second);
        try {
            $place($second);
            $this->fail('a released hold was reported as held');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('already placed and is ended', $e->getMessage());
        }
        $this->assertSame([100_000000, 0], [$this->usdt('2150'), $this->pending()[0]]);
    }

    public function test_reversing_a_release_cannot_hold_the_same_money_twice(): void
    {
        $this->deposit('1', 100_000000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-A']), Invoice::query()->create(['number' => 'WD-B'])];
        $holds->place($a, '2150', '2160', 100_000000, $this->customer, 'USDT', 10_000);
        $released = $holds->release($a);
        $holds->place($b, '2150', '2160', 100_000000, $this->customer, 'USDT', 10_000);

        // Reopening hold A would take 100 USDT from a user balance that already holds it for B.
        try {
            $this->accounting->reverse($released, 'chain tx failed');
            $this->fail('the same 100 USDT was held twice');
        } catch (InsufficientBalance) {
        }
        $this->assertSame([0, 100_000000], [$this->usdt('2150'), $this->pending()[0]]);
        $this->assertSame('ended', $holds->status($a));

        $holds->release($b);
        $this->accounting->reverse($released, 'chain tx failed');
        $this->assertSame('held', $holds->status($a));
        $this->assertSame([0, 100_000000], [$this->usdt('2150'), $this->pending()[0]]);
    }

    public function test_a_hold_moves_money_between_liabilities_only(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('between two liability accounts');
        $this->accounting->holds($this->ledger)->place($withdrawal, '1150', '2160', 100, $this->customer, 'USDT', 1);
    }

    public function test_a_future_dated_deposit_does_not_fund_a_withdrawal_today(): void
    {
        // Within max_future_days; the user has nothing today.
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', 'F', 'deposit', '2026-04-04', 'Deposit')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2150', 100_000000, $this->customer, 'USDT', 10_000));
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);

        try {
            $this->accounting->holds($this->ledger)->place($withdrawal, '2150', '2160', 100_000000, $this->customer, 'USDT', 10_000);
            $this->fail('held money the user has only from 2026-04-04');
        } catch (InsufficientBalance $e) {
            $this->assertStringContainsString('on or after 2026-03-15', $e->getMessage());
        }
        $this->assertSame(0, $this->accounting->balance($this->ledger->account('2150'), '2026-03-15', $this->customer)->amount);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_backdated_decrease_cannot_take_a_balance_negative_in_between(): void
    {
        $this->deposit('1', 100_000000);                                         // 2026-03-10
        $this->accounting->post($this->ledger, $this->withdraw('1', 100_000000)); // 2026-03-11: 0
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '2', 'deposit', '2026-03-13', 'Deposit')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2150', 100_000000, $this->customer, 'USDT', 10_000));     // 2026-03-13: 100

        // 50 out on 03-10 leaves 50 all time, but -50 on 03-11 and 03-12.
        $late = EntryDraft::forRef('wd', 'late', 'withdraw', '2026-03-10', 'Backdated withdrawal')
            ->decrease('2150', 50_000000, $this->customer, 'USDT', 5_000)
            ->decrease('1150', 50_000000, currency: 'USDT', baseAmount: 5_000);
        $this->expectException(InsufficientBalance::class);
        $this->accounting->post($this->ledger, $late);
    }

    public function test_a_shortfall_hidden_by_a_future_deposit_is_reported(): void
    {
        $deposit = $this->deposit('1', 100_000000);
        $this->accounting->post($this->ledger, $this->withdraw('1', 100_000000));
        $this->accounting->reverse($deposit, 'chargeback');                     // -100 from today
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', 'F', 'deposit', '2026-04-04', 'Deposit')
            ->increase('1150', 200_000000, currency: 'USDT', baseAmount: 20_000)
            ->increase('2150', 200_000000, $this->customer, 'USDT', 20_000));  // +100 all time

        $this->assertSame(100_000000, $this->usdt('2150'));
        $breaches = $this->accounting->verify()->breaches;
        $this->assertSame(['never_negative_balances'], array_values(array_unique(array_map(fn ($b) => $b->invariant, $breaches))));
        $this->assertSame(-100_000000, $breaches[0]->context['balance']);
    }

    public function test_holds_record_who_placed_settled_and_released_them(): void
    {
        $this->deposit('1', 100_000000);
        $holds = $this->accounting->holds($this->ledger);
        $admin = Customer::query()->create(['name' => 'Approver']);
        $a = Invoice::query()->create(['number' => 'WD-1']);
        $b = Invoice::query()->create(['number' => 'WD-2']);

        $entries = [
            $holds->place($a, '2150', '2160', 30_000000, $this->customer, 'USDT', 3_000, actor: $admin),
            $holds->settle($a, paidFrom: '1150', actor: $admin),
            $holds->place($b, '2150', '2160', 20_000000, $this->customer, 'USDT', 2_000, actor: $admin),
            $holds->release($b, actor: $admin),
        ];

        foreach ($entries as $e) {
            $this->assertSame([$admin->getMorphClass(), (string) $admin->getKey()], [$e->actor_type, $e->actor_id]);
        }
    }

    public function test_settle_takes_the_paying_asset_out_at_its_own_carrying_value(): void
    {
        config(['accounting.exchange.account' => '7900']);
        $this->accounting->seedChart($this->ledger, [['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue']]);
        // The house buys 100 USDT for $90; a user deposits 100 USDT worth $100.
        $this->accounting->post($this->ledger, EntryDraft::forRef('buy', '1', 'convert', '2026-03-10', 'Buy USDT')
            ->increase('1150', 100_000000, currency: 'USDT', baseAmount: 9_000)->decrease('1100', 9_000));
        $this->deposit('1', 100_000000);
        $holds = $this->accounting->holds($this->ledger);
        $wallet = fn () => $this->accounting->balance($this->ledger->account('1150'));

        // Weighted average 95: paying 50 USDT relieves 4_750, the user's liability 5_000.
        $first = Invoice::query()->create(['number' => 'WD-1']);
        $holds->place($first, from: '2150', heldIn: '2160', amount: 50_000000, party: $this->customer, currency: 'USDT', baseAmount: 5_000);
        $settled = $holds->settle($first, paidFrom: '1150', paidBaseAmount: 4_750);
        $this->assertSame([150_000000, 14_250], [$wallet()->amount, $wallet()->baseAmount]);
        $this->assertSame(250, $this->bal('7900'));
        $this->assertContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());

        // Paid at more than the liability carried: a loss.
        $second = Invoice::query()->create(['number' => 'WD-2']);
        $holds->place($second, from: '2150', heldIn: '2160', amount: 50_000000, party: $this->customer, currency: 'USDT', baseAmount: 5_000);
        $holds->settle($second, paidFrom: '1150', paidBaseAmount: 5_250);
        $this->assertSame([100_000000, 9_000], [$wallet()->amount, $wallet()->baseAmount]);
        $this->assertSame(0, $this->bal('7900'));
        $this->assertSame([0, 0], $this->pending());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_hold_on_a_revalued_account_ends_at_its_carrying_value(): void
    {
        config(['accounting.exchange.account' => '7900']);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
            ['code' => '1151', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
            ['code' => '2151', 'name' => 'User balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true, 'revaluable' => true],
            ['code' => '2161', 'name' => 'Pending', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true, 'revaluable' => true],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1151', 200_000000, currency: 'USDT', baseAmount: 20_000)
            ->increase('2151', 200_000000, $this->customer, 'USDT', 20_000));
        $holds = $this->accounting->holds($this->ledger);
        [$first, $second] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        foreach ([$first, $second] as $wd) {
            $holds->place($wd, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        }
        // The rate rises 10%: the pending liability and the wallet are both re-measured, net P&L 0.
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($a, $c, int $units) => intdiv($units * 11, 100_000));
        $this->assertSame(22_000, $this->bal('2161'));
        $this->assertSame(0, $this->bal('7900'));

        // Paid at the wallet's carrying value: nothing was realized.
        $settled = $holds->settle($first, paidFrom: '1151', paidBaseAmount: 11_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame(0, $this->bal('7900'));
        $this->assertFalse($holds->settle($first, paidFrom: '1151', paidBaseAmount: 11_000)->wasRecentlyCreated);

        // Released: the rest goes back at its carrying value, leaving no base value without units.
        $holds->release($second);
        $this->assertSame([0, 0], $this->pending('2161'));
        $user = $this->accounting->balance($this->ledger->account('2151'), party: $this->customer);
        $this->assertSame([100_000000, 11_000], [$user->amount, $user->baseAmount]);
        $this->assertSame(11_000, $this->bal('1151'));
        $this->assertSame(0, $this->bal('7900'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    /** USDT accounts that a revaluation re-measures, for holds. */
    private function revaluableHolds(): void
    {
        config(['accounting.exchange.account' => '7900']);
        $this->accounting->seedChart($this->ledger, [
            ['code' => '7900', 'name' => 'Exchange gains and losses', 'type' => 'revenue'],
            ['code' => '1151', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
            ['code' => '2151', 'name' => 'User balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true, 'revaluable' => true],
            ['code' => '2161', 'name' => 'Pending', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true, 'revaluable' => true],
        ]);
    }

    private function revaluableDeposit(string $ref, int $base): void
    {
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', $ref, 'deposit', '2026-03-15', 'Deposit')
            ->increase('1151', 100_000000, currency: 'USDT', baseAmount: $base)
            ->increase('2151', 100_000000, $this->customer, 'USDT', $base));
    }

    public function test_a_reversed_revaluation_does_not_average_the_holds_it_touched(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 12_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 12_000);
        $run = $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units, 10_000));
        $this->accounting->reverse($run, 'Wrong rate');

        // Back at historical values: A carries 10_000 and B 12_000, not 11_000 each.
        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 10_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame(0, $this->bal('7900'));
        $holds->release($b);
        $user = $this->accounting->balance($this->ledger->account('2151'), party: $this->customer);
        $this->assertSame([100_000000, 12_000], [$user->amount, $user->baseAmount]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_hold_placed_after_a_revaluation_on_its_date_was_not_revalued(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        // Revalued at 1.10 today, then more is deposited and held today at 1.20.
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        $this->revaluableDeposit('3', 12_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 12_000);

        // A carries the closing rate (11_000), B its own (12_000), not 11_500 each.
        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 11_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame([0, 0], $this->heldFor($a));
        $this->assertSame([100_000000, 12_000], $this->heldFor($b));
        $this->assertSame(0, $this->bal('7900'));
    }

    public function test_a_row_backdated_behind_a_revaluation_stays_apart_from_the_holds(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        // Written after the run, dated before it: the run never measured it.
        $this->accounting->post($this->ledger, EntryDraft::forRef('late', '1', 'pending', '2026-03-12', 'Late pending')
            ->increase('1151', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2161', 100_000000, $this->customer, 'USDT', 10_000));

        // A carries what the run made of it (11_000), whatever else sits on 2161.
        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 11_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame([100_000000, 11_000], $this->heldFor($b));
        $this->assertSame([200_000000, 21_000], $this->pending('2161'));
        $this->assertSame(0, $this->bal('7900'));
    }

    public function test_an_entry_written_after_a_revaluation_sorts_after_it_whatever_its_clock(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $run = $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));

        // Written next on a host whose clock lags: its ULIDs sort below the run's.
        Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(new \DateTimeImmutable('2020-01-01'))));
        try {
            $this->revaluableDeposit('3', 12_000);
            $placed = $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 12_000);
        } finally {
            Str::createUlidsNormally();
        }
        $this->assertGreaterThan($run->getKey(), $placed->getKey());

        // A carries the closing rate (11_000), B its own (12_000).
        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 11_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame([100_000000, 12_000], $this->heldFor($b));

        // A later run sorts after every entry, a lagging clock's included.
        $this->freezeAt('2026-03-16 10:00:00');
        Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(new \DateTimeImmutable('2020-01-01'))));
        try {
            $later = $this->accounting->revalue($this->ledger, '2026-03-16', fn ($acc, $c, int $units) => intdiv($units * 13, 100_000));
        } finally {
            Str::createUlidsNormally();
        }
        $this->assertGreaterThan($settled->getKey(), $later->getKey());
    }

    public function test_a_release_is_not_reversed_once_a_revaluation_remeasured_the_released_money(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $released = $holds->release($a);
        // The run re-measures A's released units on the user's balance, and B on its own (to 11_000).
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));

        // The mirror would take the units off the user's balance at 10_000 and leave 1_000 there with no units.
        try {
            $this->accounting->reverse($released, 'chain tx failed');
            $this->fail('a release was reversed under a revaluation of the released money');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('Place a new hold', $e->getMessage());
        }
        $user = $this->accounting->balance($this->ledger->account('2151'), party: $this->customer);
        $this->assertSame([100_000000, 11_000], [$user->amount, $user->baseAmount]);
        $this->assertSame([[0, 0], [100_000000, 11_000]], [$this->heldFor($a), $this->heldFor($b)]);
    }

    public function test_a_reversed_release_restores_the_hold_at_its_own_value(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 12_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 12_000);
        $this->accounting->reverse($holds->release($a), 'chain tx failed');

        $this->assertSame([[100_000000, 10_000], [100_000000, 12_000]], [$this->heldFor($a), $this->heldFor($b)]);
        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 10_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame([100_000000, 12_000], $this->pending('2161'));
    }

    public function test_each_hold_is_revalued_on_its_own(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $this->revaluableDeposit('2', 12_000);
        $this->revaluableDeposit('3', 9_000);
        $holds = $this->accounting->holds($this->ledger);
        [$a, $b] = [Invoice::query()->create(['number' => 'WD-1']), Invoice::query()->create(['number' => 'WD-2'])];
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $holds->place($b, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 12_000);
        // At 1.10 the run takes A up by 1_000 and B down by 1_000, apart.
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        $this->assertSame([[100_000000, 11_000], [100_000000, 11_000]], [$this->heldFor($a), $this->heldFor($b)]);

        $settled = $holds->settle($a, paidFrom: '1151', paidBaseAmount: 11_000);
        $this->assertNotContains('exchange_result', $settled->transfers()->get()->map(fn ($t) => $t->kind->value)->all());
        $this->assertSame([100_000000, 11_000], $this->pending('2161'));
        $holds->release($b);
        $this->assertSame([0, 0], $this->pending('2161'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_revalued_hold_is_released_not_reversed(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        $a = Invoice::query()->create(['number' => 'WD-1']);
        $placed = $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 12, 100_000));

        // Reversing would leave the 2_000 re-measurement on 2161 with no units.
        try {
            $this->accounting->reverse($placed, 'requested by mistake');
            $this->fail('a revalued hold was reversed');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('release the hold', $e->getMessage());
        }
        $holds->release($a);
        $this->assertSame([0, 0], $this->pending('2161'));
        $user = $this->accounting->balance($this->ledger->account('2151'), party: $this->customer);
        $this->assertSame([100_000000, 12_000], [$user->amount, $user->baseAmount]);
    }

    public function test_a_held_account_must_take_the_document_as_party(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2162', 'name' => 'Pending, no parties', 'type' => 'liability', 'fixed_currency' => 'USDT'],
        ]);
        $this->deposit('1', 100_000000);

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('takes no party');
        $this->accounting->holds($this->ledger)->place(Invoice::query()->create(['number' => 'WD-1']), '2150', '2162', 100, $this->customer, 'USDT', 1);
    }

    public function test_a_hold_does_not_end_when_other_rows_sit_under_its_document(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2160', 70_000000, $this->customer, 'USDT', 7_000);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'stray', '2026-03-10', 'Stray')
            ->increase('1150', 10_000000, currency: 'USDT', baseAmount: 1_000)
            ->increase('2160', 10_000000, $withdrawal, 'USDT', 1_000));

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('something other than Holds posted under the held document');
        $holds->settle($withdrawal, paidFrom: '1150');
    }

    /** USD accounts for a hold in the base currency. */
    private function baseCurrencyHold(Invoice $withdrawal): \Jd1378\Accounting\Models\Entry
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2250', 'name' => 'User USD balances', 'type' => 'liability', 'fixed_currency' => 'USD', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2260', 'name' => 'USD withdrawals pending', 'type' => 'liability', 'fixed_currency' => 'USD', 'parties' => 'required'],
        ]);
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', 'usd', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1100', 100_00)->increase('2250', 100_00, $this->customer));

        return $this->accounting->holds($this->ledger)->place($withdrawal, from: '2250', heldIn: '2260', amount: 100_00, party: $this->customer);
    }

    public function test_a_base_currency_hold_does_not_end_when_other_rows_sit_under_its_document(): void
    {
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $placed = $this->baseCurrencyHold($withdrawal);
        // A fee posted under the document: only 95.00 is still held.
        $this->accounting->post($this->ledger, EntryDraft::forRef('fee', '1', 'fee', '2026-03-15', 'Fee')
            ->decrease('2260', 5_00, $withdrawal)->increase('4000', 5_00));

        try {
            $this->accounting->holds($this->ledger)->settle($withdrawal, paidFrom: '1100');
            $this->fail('a base-currency hold paid out more than it holds');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('something other than Holds posted under the held document', $e->getMessage());
        }
        try {
            $this->accounting->reverse($placed, 'cancelled');
            $this->fail('a base-currency hold was reversed past a stray row');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('something else was posted under the held document', $e->getMessage());
        }
        $this->assertSame(95_00, $this->bal('2260', party: $withdrawal));
    }

    public function test_a_placement_reversal_is_not_dated_before_the_rows_under_its_document(): void
    {
        $this->freezeAt('2026-03-10 10:00:00');
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $placed = $holds->place($withdrawal, '2150', '2160', 100_000000, $this->customer, 'USDT', 10_000);
        $this->freezeAt('2026-03-12 10:00:00');
        $settled = $holds->settle($withdrawal, paidFrom: '1150');
        $this->freezeAt('2026-03-15 10:00:00');
        $this->accounting->reverse($settled, 'chain tx failed', date: '2026-03-14');

        // On the placement's date the hold would be undone on Mar 10 and paid out again on Mar 12.
        try {
            $this->accounting->reverse($placed, 'cancelled', date: '2026-03-10');
            $this->fail('a placement reversal was dated before its outcome');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('on or after that day', $e->getMessage());
        }
        $reversal = $this->accounting->reverse($placed, 'cancelled');
        $this->assertSame('2026-03-14', $reversal->entry_date->toDateString());
        foreach (['2026-03-10', '2026-03-12', '2026-03-13', '2026-03-14'] as $day) {
            $this->assertGreaterThanOrEqual(0, $this->accounting->balance($this->ledger->account('2160'), $day, party: $withdrawal)->amount, $day);
        }
        $this->assertSame([0, 0], $this->pending());
        $this->assertSame(100_000000, $this->usdt('2150'));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_hold_does_not_end_before_a_reversal_dated_ahead_reopens_it(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '2163', 'name' => 'Pending, may go negative', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required'],
        ]);
        $this->freezeAt('2026-03-12 10:00:00');
        $this->deposit('1', 100_000000);
        $withdrawal = Invoice::query()->create(['number' => 'WD-1']);
        $holds = $this->accounting->holds($this->ledger);
        $holds->place($withdrawal, '2150', '2163', 100_000000, $this->customer, 'USDT', 10_000);
        $this->accounting->reverse($holds->settle($withdrawal, paidFrom: '1150'), 'chain tx failed', date: '2026-03-14');

        // Released today, the user would have the money back two days before the wallet does.
        try {
            $holds->release($withdrawal);
            $this->fail('a hold ended before the reversal that reopens it');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('dated up to 2026-03-14', $e->getMessage());
        }
        $this->assertSame(0, $this->usdt('2150'));

        $this->freezeAt('2026-03-14 10:00:00');
        $holds->release($withdrawal);
        $this->assertSame(100_000000, $this->usdt('2150'));
        $this->assertSame([0, 0], $this->heldFor($withdrawal, '2163'));
    }

    public function test_a_placement_reversal_after_revaluations_that_cancel_out_is_dated_after_them(): void
    {
        $this->revaluableHolds();
        $this->freezeAt('2026-03-10 10:00:00');
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1151', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2151', 100_000000, $this->customer, 'USDT', 10_000));
        $a = Invoice::query()->create(['number' => 'WD-1']);
        $placed = $this->accounting->holds($this->ledger)->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $this->freezeAt('2026-03-15 10:00:00');
        $this->accounting->revalue($this->ledger, '2026-03-12', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        $this->accounting->revalue($this->ledger, '2026-03-13', fn ($acc, $c, int $units) => intdiv($units, 10_000));

        // Dated on the placement (Mar 10), the Mar 12 run's 1_000 would sit on the document with no units.
        $reversal = $this->accounting->reverse($placed, 'requested by mistake');
        $this->assertSame('2026-03-13', $reversal->entry_date->toDateString());
        $this->assertSame([100_000000, 11_000], $this->heldFor($a, asOf: '2026-03-12'));
        $this->assertSame([0, 0], $this->heldFor($a));
        $user = $this->accounting->balance($this->ledger->account('2151'), party: $this->customer);
        $this->assertSame([100_000000, 10_000], [$user->amount, $user->baseAmount]);
    }

    public function test_a_revaluation_is_not_reversed_once_a_hold_it_remeasured_ended_at_that_value(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        $a = Invoice::query()->create(['number' => 'WD-1']);
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $run = $this->accounting->revalue($this->ledger, '2026-03-15', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        $holds->settle($a, paidFrom: '1151', paidBaseAmount: 11_000);

        // The settle took the run's 1_000 out; reversing the run would leave -1_000 on the document with no units.
        try {
            $this->accounting->reverse($run, 'Wrong rate');
            $this->fail('a revaluation was reversed under a hold that ended at its value');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('Run a new revaluation', $e->getMessage());
        }
        $this->assertSame([0, 0], $this->heldFor($a));
    }

    public function test_reversing_a_run_dated_before_an_earlier_written_outcome_clears_what_it_left(): void
    {
        $this->revaluableHolds();
        $this->freezeAt('2026-03-10 10:00:00');
        $this->accounting->post($this->ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1151', 100_000000, currency: 'USDT', baseAmount: 10_000)
            ->increase('2151', 100_000000, $this->customer, 'USDT', 10_000));
        $holds = $this->accounting->holds($this->ledger);
        $a = Invoice::query()->create(['number' => 'WD-1']);
        $holds->place($a, from: '2151', heldIn: '2161', amount: 100_000000, party: $this->customer, currency: 'USDT', baseAmount: 10_000);
        $this->freezeAt('2026-03-12 10:00:00');
        $holds->settle($a, paidFrom: '1151', paidBaseAmount: 10_000);
        // Run later for Mar 11: it measures the hold as still open, and leaves 1_000 on it from Mar 12 on.
        $run = $this->accounting->revalue($this->ledger, '2026-03-11', fn ($acc, $c, int $units) => intdiv($units * 11, 100_000));
        $this->assertSame([0, 1_000], $this->heldFor($a));

        // Reversed the next day, as a run in a close-later workflow is: nothing is left.
        $this->accounting->reverse($run, 'auto-reversal', date: '2026-03-12');
        $this->assertSame([0, 0], $this->heldFor($a));
    }

    public function test_a_document_that_cannot_be_a_party_is_not_held(): void
    {
        $this->deposit('1', 100_000000);
        $withdrawal = new class extends Invoice
        {
            protected $table = 'test_invoices';

            public function getKey(): mixed
            {
                return '0x'.str_repeat('ab', 32); // a 66-character chain tx hash
            }

            public function getMorphClass(): string
            {
                return Invoice::class;
            }
        };

        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('at most 64 characters');
        $this->accounting->holds($this->ledger)->place($withdrawal, '2150', '2160', 100, $this->customer, 'USDT', 1);
    }

    public function test_a_revaluation_does_not_ask_for_holds_that_ended(): void
    {
        $this->revaluableHolds();
        $this->revaluableDeposit('1', 10_000);
        $holds = $this->accounting->holds($this->ledger);
        foreach (['WD-1', 'WD-2'] as $number) {
            $wd = Invoice::query()->create(['number' => $number]);
            $holds->place($wd, from: '2151', heldIn: '2161', amount: 50_000000, party: $this->customer, currency: 'USDT', baseAmount: 5_000);
            $holds->release($wd);
        }

        $asked = [];
        $this->accounting->revalue($this->ledger, '2026-03-15', function ($acc, $c, int $units) use (&$asked) {
            $asked[] = [$acc->code, $units];

            return intdiv($units * 11, 100_000);
        });
        $this->assertEqualsCanonicalizing([['1151', 100_000000], ['2151', -100_000000]], $asked);
    }
}
