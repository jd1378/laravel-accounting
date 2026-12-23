<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\Fixtures\Invoice;
use Jd1378\Accounting\Tests\TestCase;
use Carbon\CarbonImmutable;
use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Posting\ResolvedLine;
use Jd1378\Accounting\Posting\SystemEntry;

class IdempotencyTest extends TestCase
{
    public function test_a_retry_returns_the_entry_already_written(): void
    {
        $first = $this->accounting->post($this->ledger, $this->sale('S1'));
        $again = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertSame($first->getKey(), $again->getKey());
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, $this->entryCount());
    }

    public function test_reworded_text_reordered_lines_or_another_day_is_still_a_retry(): void
    {
        $first = $this->accounting->post($this->ledger, $this->sale('S1'));
        $again = $this->accounting->post($this->ledger,
            EntryDraft::forRef('test_sale', 'S1', 'issue', '2026-03-11', 'Different words')
                ->increase('4000', 10_000)->increase('1100', 10_000));

        $this->assertSame($first->getKey(), $again->getKey());
    }

    public function test_same_key_with_different_lines_is_refused(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 10_000));

        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($this->ledger, $this->sale('S1', 12_000));
    }

    public function test_a_retry_matches_after_the_base_currency_changed_under_a_stale_model(): void
    {
        $stale = $this->ledger->fresh();
        $this->ledger->fresh()->update(['base_currency' => 'EUR']); // allowed until the first entry

        $first = $this->accounting->post($stale, $this->sale('S1'));
        $this->assertSame('EUR', $first->transfers()->first()->currency);

        foreach ([$this->ledger->fresh(), $stale] as $model) {
            $again = $this->accounting->post($model, $this->sale('S1'));
            $this->assertSame($first->getKey(), $again->getKey());
        }
        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($stale, $this->sale('S1', 12_000));
    }

    public function test_an_explicit_base_amount_equal_to_the_amount_is_the_same_line(): void
    {
        $a = $this->accounting->post($this->ledger, $this->sale('S1', 500));
        $b = $this->accounting->post($this->ledger, EntryDraft::forRef('test_sale', 'S1', 'issue', '2026-03-10', 'Sale S1')
            ->increase('1100', 500, currency: 'USD', baseAmount: 500)
            ->increase('4000', 500));

        $this->assertSame($a->getKey(), $b->getKey());
    }

    public function test_one_document_can_have_several_purposes(): void
    {
        $invoice = Invoice::query()->create(['number' => 'INV-7']);

        $issue = $this->accounting->post($this->ledger,
            EntryDraft::for($invoice, 'issue', '2026-03-10', 'Invoice INV-7')
                ->increase('1200', 5_000, $this->customer)->increase('4000', 5_000));
        $paid = $this->accounting->post($this->ledger,
            EntryDraft::for($invoice, 'payment', '2026-03-12', 'Payment INV-7')
                ->increase('1100', 5_000)->decrease('1200', 5_000, $this->customer));

        $this->assertNotSame($issue->getKey(), $paid->getKey());
        $this->assertSame((string) $invoice->getKey(), $paid->source_id);
        $this->assertSame(0, $this->bal('1200', null, $this->customer));
    }

    public function test_an_unsaved_source_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EntryDraft::for(new Invoice(['number' => 'X']), 'issue', '2026-03-10', 'x');
    }

    public function test_a_fresh_post_says_it_was_just_written(): void
    {
        $first = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($this->accounting->post($this->ledger, $this->sale('S1'))->wasRecentlyCreated);
    }

    public function test_a_retry_as_an_adjusting_entry_is_a_conflict(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(IdempotencyConflict::class);
        $this->accounting->post($this->ledger, $this->sale('S1')->asAdjustingEntry());
    }

    public function test_package_source_types_are_reserved(): void
    {
        foreach ([Poster::REVERSAL_SOURCE, Poster::FISCAL_YEAR_SOURCE, Poster::REVALUATION_SOURCE] as $type) {
            try {
                EntryDraft::forRef($type, 'x', 'issue', '2026-03-10', 'x');
                $this->fail("{$type} accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('reserved', $e->getMessage());
            }
        }
    }

    public function test_keys_are_checked_against_their_columns(): void
    {
        // A 0x-prefixed 32-byte chain hash fits.
        $hash = '0x'.str_repeat('a', 64);
        $entry = $this->accounting->post($this->ledger, EntryDraft::forRef('chain_tx', $hash, 'settle', '2026-03-10', 'Deposit')
            ->increase('1100', 100)->increase('4000', 100));
        $this->assertSame($hash, $entry->source_id);

        foreach ([
            fn () => EntryDraft::forRef('chain_tx', str_repeat('a', 129), 'settle', '2026-03-10', 'x'),
            fn () => EntryDraft::forRef('chain_tx', 'x', str_repeat('p', 65), '2026-03-10', 'x'),
            fn () => EntryDraft::forRef(str_repeat('t', 101), 'x', 'settle', '2026-03-10', 'x'),
        ] as $draft) {
            try {
                $draft();
                $this->fail('over-long key accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('at most', $e->getMessage());
            }
        }
    }

    public function test_a_field_cannot_imitate_another_line_in_the_fingerprint(): void
    {
        $party = fn (string $key) => tap(new Customer, function (Customer $c) use ($key) {
            $c->id = $key;
            $c->exists = true;
        });
        $a = EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->increase('1100', 100, $party('7'))->decrease('1200', 100);
        $b = EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')
            ->increase('1100', 100, $party("7\x1e-\x1f1200\x1fUSD\x1f100\x1f\x1f\x1f"));

        $this->assertNotSame($a->fingerprint('USD'), $b->fingerprint('USD'));
    }

    public function test_an_actor_must_be_saved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sale('S1')->by(new Customer(['name' => 'not saved']));
    }

    public function test_a_retry_by_another_actor_is_a_retry_and_keeps_the_first_actor(): void
    {
        $alice = Customer::query()->create(['name' => 'Alice']);
        $bob = Customer::query()->create(['name' => 'Bob']);

        $first = $this->accounting->post($this->ledger, $this->sale('S1')->by($alice));
        $again = $this->accounting->post($this->ledger, $this->sale('S1')->by($bob));

        $this->assertSame($first->getKey(), $again->getKey());
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame((string) $alice->getKey(), $again->actor_id);
    }

    public function test_text_that_is_not_utf8_is_refused_before_fingerprinting(): void
    {
        foreach ([
            'account code' => fn () => $this->sale('S1')->increase("\xFF", 100),
            'currency' => fn () => $this->sale('S1')->increase('1100', 100, currency: "\xFF", baseAmount: 100),
            'source id' => fn () => EntryDraft::forRef('webhook', "evt_\xFF", 'payment', '2026-03-10', 'x'),
            'exchange currency' => fn () => $this->sale('S1')->exchangeGain("\xFF", 1),
        ] as $what => $build) {
            try {
                $build();
                $this->fail("accepted a non-UTF-8 {$what}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not valid UTF-8', $e->getMessage(), $what);
            }
        }
    }

    public function test_ledger_chart_and_currency_text_that_is_not_utf8_is_refused(): void
    {
        foreach ([
            'ledger name' => fn () => $this->accounting->createLedger("Books \xFF", 'USD', '2026-01-01', 'UTC'),
            'account code' => fn () => $this->accounting->seedChart($this->ledger, [['code' => "11\xFF", 'name' => 'x', 'type' => 'asset']]),
            'account name' => fn () => $this->accounting->seedChart($this->ledger, [['code' => '1190', 'name' => "x\xFF", 'type' => 'asset']]),
            'currency name' => fn () => $this->accounting->defineCurrency('XYZ', 2, "X\xFF"),
        ] as $what => $call) {
            try {
                $call();
                $this->fail("accepted a non-UTF-8 {$what}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not valid UTF-8', $e->getMessage(), $what);
            }
        }
        $this->assertSame(1, DB::table('accounting_ledgers')->count());
        $this->assertSame(0, DB::table('accounting_accounts')->where('code', '1190')->count());
    }

    public function test_a_system_entry_replayed_with_another_kind_is_a_conflict(): void
    {
        $ledger = $this->ledger;
        $postSystem = \Closure::bind(fn (SystemEntry $e) => $this->postSystem($ledger, $e), $this->app->make(Poster::class), Poster::class);
        $entry = fn (TransferKind $kind) => new SystemEntry('accounting_test', '1', 'p', CarbonImmutable::parse('2026-03-10'), 'x', lines: [
            new ResolvedLine('1100', 'USD', 100, 100, kind: $kind), new ResolvedLine('4000', 'USD', -100, -100, kind: $kind),
        ]);
        $postSystem($entry(TransferKind::Rounding));

        $this->expectException(IdempotencyConflict::class);
        $postSystem($entry(TransferKind::ExchangeResult));
    }

    public function test_application_code_cannot_post_a_system_entry(): void
    {
        // It skips the draft checks: a forged hold outcome, reversal or year-end close would pass.
        $entry = new SystemEntry(Poster::FISCAL_YEAR_SOURCE, 'x', 'hold_end', CarbonImmutable::parse('2026-03-10'), 'x', lines: [
            new ResolvedLine('1100', 'USD', 100, 100), new ResolvedLine('4000', 'USD', -100, -100),
        ]);

        try {
            $this->app->make(Poster::class)->postSystem($this->ledger, $entry);
            $this->fail('application code posted a system entry');
        } catch (\Error $e) {
            $this->assertStringContainsString('private method', $e->getMessage());
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_an_account_model_of_another_ledger_is_refused(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset']]);
        $draft = EntryDraft::forRef('t', '1', 'p', '2026-03-10', 'x')->increase($other->account('1100'), 500)->increase('4000', 500);

        foreach (['preview', 'post'] as $method) {
            try {
                $this->accounting->{$method}($this->ledger, $draft);
                $this->fail("{$method} remapped another ledger's account by its code");
            } catch (InvalidEntry $e) {
                $this->assertStringContainsString('model of another ledger', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->entryCount());
    }
}
