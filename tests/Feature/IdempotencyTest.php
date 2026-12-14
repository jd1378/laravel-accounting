<?php

namespace Jd1378\Accounting\Tests\Feature;

use Jd1378\Accounting\Exceptions\IdempotencyConflict;
use Jd1378\Accounting\Posting\EntryDraft;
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
}
