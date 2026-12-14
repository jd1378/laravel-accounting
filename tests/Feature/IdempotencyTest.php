<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\Fixtures\Invoice;
use Jd1378\Accounting\Tests\TestCase;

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
}
