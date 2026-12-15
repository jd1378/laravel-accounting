<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Jd1378\Accounting\Exceptions\CannotReverse;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

class ReversalTest extends TestCase
{
    public function test_a_reversal_mirrors_every_transfer_in_the_open_period(): void
    {
        $original = $this->accounting->post($this->ledger,
            EntryDraft::forRef('test_invoice', 'INV-1', 'issue', '2026-03-10', 'Invoice')
                ->increase('1200', 11_000, $this->customer)->increase('4000', 10_000)->increase('2300', 1_000));

        $reversal = $this->accounting->reverse($this->ledger, $original, 'wrong customer');

        $this->assertSame($original->getKey(), $reversal->reverses_entry_id);
        $this->assertTrue($reversal->is_reversal);
        $this->assertSame('2026-03-10', $reversal->entry_date->toDateString());
        $this->assertSame($original->transfer_count, $reversal->transfer_count);
        foreach ($original->transfers as $i => $t) {
            $m = $reversal->transfers[$i];
            $this->assertSame([$t->debit_account_id, $t->credit_account_id, $t->amount, $t->debit_party_id],
                [$m->credit_account_id, $m->debit_account_id, $m->amount, $m->credit_party_id]);
        }
        $this->assertSame(0, $this->bal('1200'));
        $this->assertSame($reversal->getKey(), $original->fresh()->reversal->getKey());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_reversing_twice_returns_the_same_reversal(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1'));

        $a = $this->accounting->reverse($this->ledger, $original, 'typo');
        $b = $this->accounting->reverse($this->ledger, $original->fresh(), 'typo again');

        $this->assertSame($a->getKey(), $b->getKey());
        $this->assertSame(2, $this->entryCount());
    }

    public function test_a_reversal_cannot_be_reversed(): void
    {
        $reversal = $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S1')), 'typo');

        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($this->ledger, $reversal, 'undo the undo');
    }

    public function test_a_reversal_needs_a_reason(): void
    {
        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S1')), '  ');
    }

    public function test_an_archived_account_can_still_be_reversed(): void
    {
        $original = $this->accounting->post($this->ledger, $this->expense('rent', 300));
        $this->ledger->account('5000')->update(['archived_at' => now()]);

        $this->accounting->reverse($this->ledger, $original, 'duplicate bill');

        $this->assertSame(0, $this->bal('5000'));
    }

    public function test_a_reversal_of_a_closed_period_is_dated_today(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertSame('2026-03-15', $this->accounting->reverse($this->ledger, $original, 'late find')->entry_date->toDateString());
    }

    public function test_today_is_the_ledgers_day_not_utc(): void
    {
        // 21:00 UTC on the 14th is 00:30 on the 15th in Tehran.
        $this->freezeAt('2026-03-14 21:00:00');
        $tehran = $this->accounting->createLedger('Tehran books', 'USD', '2026-01-01', 'Asia/Tehran');
        $this->accounting->seedChart($tehran, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $there = $this->accounting->post($tehran, $this->sale('T1', 100, '2026-01-10'));
        $here = $this->accounting->post($this->ledger, $this->sale('U1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($tehran, '2026-01');
        $this->accounting->hardClosePeriod($this->ledger, '2026-01');

        $this->assertSame('2026-03-15', $this->accounting->reverse($tehran, $there, 'late find')->entry_date->toDateString());
        $this->assertSame('2026-03-14', $this->accounting->reverse($this->ledger, $here, 'late find')->entry_date->toDateString());
    }

    public function test_reversal_works_with_an_enforced_morph_map(): void
    {
        Relation::enforceMorphMap([]);
        try {
            $reversal = $this->accounting->reverse($this->ledger, $this->accounting->post($this->ledger, $this->sale('S1')), 'typo');
            $this->assertSame('accounting_entry', $reversal->source_type);
        } finally {
            Relation::requireMorphMap(false);
        }
    }

    public function test_an_explicit_reversal_date_is_checked_like_a_posting_date(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1'));

        foreach (['2099-01-01' => InvalidEntry::class, '2026-02-30' => \InvalidArgumentException::class, 'not-a-date' => \InvalidArgumentException::class] as $date => $error) {
            try {
                $this->accounting->reverse($this->ledger, $original, 'typo', null, $date);
                $this->fail("reversal dated {$date} accepted");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($error, $e, $date);
            }
        }
        $this->assertSame(1, $this->entryCount());
    }

    public function test_a_reason_too_long_for_the_description_is_refused(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(CannotReverse::class);
        $this->accounting->reverse($this->ledger, $original, str_repeat('x', 490));
    }

    public function test_a_lowered_line_cap_does_not_block_a_reversal(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 50_000_000_000));
        config(['accounting.posting.max_line_amount' => 1_000_000_000]);

        $this->accounting->reverse($this->ledger, $original, 'wrong amount');

        $this->assertSame(0, $this->bal('1100'));
    }

    public function test_a_second_reversal_with_another_date_is_refused(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));
        $first = $this->accounting->reverse($this->ledger, $original, 'typo');

        // Same date (or none): the same reversal.
        $this->assertSame($first->getKey(), $this->accounting->reverse($this->ledger, $original, 'typo', date: '2026-03-10')->getKey());
        $this->assertSame($first->getKey(), $this->accounting->reverse($this->ledger, $original, 'typo')->getKey());

        $this->expectException(CannotReverse::class);
        $this->expectExceptionMessage('already reversed by '.$first->getKey().' on 2026-03-10');
        $this->accounting->reverse($this->ledger, $original, 'late fix', date: '2026-03-14');
    }

    public function test_an_unsaved_entry_is_refused_as_an_invalid_argument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Reverse a saved entry of a saved ledger.');
        $this->accounting->reverse($this->ledger, new \Jd1378\Accounting\Models\Entry(), 'typo');
    }

    public function test_an_actor_too_long_for_its_columns_is_refused_before_writing(): void
    {
        $sale = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-01-10'));
        $actor = new class extends \Illuminate\Database\Eloquent\Model
        {
            public $incrementing = false;

            protected $keyType = 'string';

            public function getMorphClass()
            {
                return 'user';
            }
        };
        $actor->setAttribute('id', str_repeat('a', 65));
        $actor->exists = true;

        foreach ([
            'reverse' => fn () => $this->accounting->reverse($this->ledger, $sale, 'typo', $actor),
            'softClosePeriod' => fn () => $this->accounting->softClosePeriod($this->ledger, '2026-01', $actor),
            'reopenPeriod' => fn () => $this->accounting->reopenPeriod($this->ledger, '2026-01', $actor),
            'hardClosePeriod' => fn () => $this->accounting->hardClosePeriod($this->ledger, '2026-01', $actor),
        ] as $what => $call) {
            try {
                $call();
                $this->fail("{$what} took a 65-character actor key");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame("An actor's key has at most 64 characters.", $e->getMessage(), $what);
            }
        }
        $this->assertSame(1, $this->entryCount());
        $this->assertSame('open', app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-01')->status->value);
    }

    public function test_a_reversal_mirrors_the_stored_entry_not_the_relation_the_caller_loaded(): void
    {
        $original = $this->accounting->post($this->ledger,
            EntryDraft::forRef('test_invoice', 'INV-1', 'issue', '2026-03-10', 'Invoice')
                ->increase('1200', 11_000, $this->customer)->increase('4000', 10_000)->increase('2300', 1_000));
        $this->assertSame(2, $original->transfer_count);

        // A statement or admin view loaded only part of the entry's transfers.
        $partial = \Jd1378\Accounting\Models\Entry::query()->with(['transfers' => fn ($q) => $q->where('seq', 1)])->find($original->getKey());
        $partial->is_reversal = true; // a stale in-memory attribute is ignored too
        $reversal = $this->accounting->reverse($this->ledger, $partial, 'wrong customer');

        $this->assertSame(2, $reversal->transfer_count);
        $this->assertSame([0, 0, 0], [$this->bal('1200'), $this->bal('4000'), $this->bal('2300')]);
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_reversal_is_never_dated_before_its_original(): void
    {
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));

        try {
            $this->accounting->reverse($this->ledger, $original, 'typo', date: '2026-03-01');
            $this->fail('reversed an event before it happened');
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('on or after its original (2026-03-10)', $e->getMessage());
        }
        $this->assertSame(1, $this->entryCount());
        $this->assertSame('2026-03-10', $this->accounting->reverse($this->ledger, $original, 'typo', date: '2026-03-10')->entry_date->toDateString());
    }

    public function test_a_raw_reversal_dated_before_its_original_is_reported(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('Raw entries need the triggers bypassed.');
        }
        config(['accounting.numbering.enabled' => true]);
        $original = $this->accounting->post($this->ledger, $this->sale('S1', 100, '2026-03-10'));
        $id = (string) \Illuminate\Support\Str::ulid();
        \Illuminate\Support\Facades\DB::table('accounting_entries')->insert(['id' => $id, 'ledger_id' => $this->ledger->getKey(), 'period_id' => $original->period_id,
            'entry_date' => '2026-03-01', 'description' => 'early', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
            'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1, 'reverses_entry_id' => $original->getKey(),
            'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => now(), 'number' => 'JE-2026-000002']);
        \Illuminate\Support\Facades\DB::table('accounting_sequences')->update(['next_value' => 3]);
        \Illuminate\Support\Facades\DB::table('accounting_transfers')->insert([
            'entry_id' => $id, 'ledger_id' => $this->ledger->getKey(), 'entry_date' => '2026-03-01', 'seq' => 1,
            'debit_account_id' => $this->ledger->account('4000')->getKey(), 'credit_account_id' => $this->ledger->account('1100')->getKey(),
            'currency' => 'USD', 'base_currency' => 'USD', 'amount' => 100, 'base_amount' => 100, 'kind' => 'normal',
        ]);

        $messages = array_map(fn ($b) => "{$b->invariant}: {$b->message}", $this->accounting->verify()->breaches);
        $this->assertSame(["reversals_mirror_originals: entry {$id} is dated before the entry it reverses"], $messages);
    }

    public function test_a_reason_that_is_not_utf8_is_an_invalid_argument(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(\InvalidArgumentException::class);
        $this->accounting->reverse($this->ledger, $entry, "bad \xC3\x28 reason");
    }

    public function test_an_entry_of_another_ledger_is_not_reversed_through_this_one(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $theirs = $this->accounting->post($other, $this->sale('S1'));

        // An id from a request, looked up without a tenant filter.
        try {
            $this->accounting->reverse($this->ledger, \Jd1378\Accounting\Models\Entry::query()->findOrFail($theirs->getKey()), 'crafted id');
            $this->fail("reversed another ledger's entry");
        } catch (CannotReverse $e) {
            $this->assertStringContainsString('is not an entry of ledger', $e->getMessage());
        }
        $this->assertSame(1, $this->entryCount());
    }

    public function test_the_database_refuses_a_reversal_of_another_ledgers_entry(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01', 'UTC');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);
        $theirs = $this->accounting->post($other, $this->sale('S1'));
        $period = app(\Jd1378\Accounting\Periods\PeriodManager::class)->ensure($this->ledger, '2026-03');

        // The reversal foreign key carries the ledger, on every driver.
        $this->expectException(\Illuminate\Database\QueryException::class);
        \Illuminate\Support\Facades\DB::table('accounting_entries')->insert([
            'id' => strtolower((string) \Illuminate\Support\Str::ulid()), 'ledger_id' => $this->ledger->getKey(), 'period_id' => $period->getKey(),
            'entry_date' => '2026-03-10', 'description' => 'forged', 'source_type' => 'raw', 'source_id' => '1', 'purpose' => 'raw',
            'fingerprint' => str_repeat('0', 64), 'transfer_count' => 1, 'reverses_entry_id' => $theirs->getKey(),
            'is_reversal' => true, 'reversed_is_reversal' => false, 'created_at' => '2026-03-15 10:00:00',
        ]);
    }
}
