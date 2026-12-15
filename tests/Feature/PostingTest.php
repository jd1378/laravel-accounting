<?php

namespace Jd1378\Accounting\Tests\Feature;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\PeriodClosed;
use Jd1378\Accounting\Models\Entry;
use Jd1378\Accounting\Models\Transfer;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\TestCase;

enum InvoicePurpose: string
{
    case Issue = 'issue';
}

class PostingTest extends TestCase
{
    public function test_a_sale_with_tax_is_stored_as_balanced_transfers(): void
    {
        $draft = EntryDraft::forRef('test_invoice', 'INV-1', InvoicePurpose::Issue, '2026-03-10', 'Invoice INV-1')
            ->increase('1200', 11_000, $this->customer)
            ->increase('4000', 10_000)
            ->increase('2300', 1_000);

        $entry = $this->accounting->post($this->ledger, $draft);

        $this->assertSame('JE-2026-000001', $entry->number);
        $this->assertSame('issue', $entry->purpose);
        $this->assertSame('2026-03', $entry->period->key);
        $this->assertSame(2, $entry->transfer_count);
        $rows = $entry->transfers->map(fn (Transfer $t) => [$t->debitAccount->code, $t->creditAccount->code, $t->amount])->all();
        $this->assertEqualsCanonicalizing([['1200', '4000', 10_000], ['1200', '2300', 1_000]], $rows);

        $this->assertSame(11_000, $this->bal('1200'));
        $this->assertSame(11_000, $this->bal('1200', null, $this->customer));
        $this->assertSame(10_000, $this->bal('4000'));
        $this->assertTrue($this->accounting->trialBalance($this->ledger)->isBalanced());
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_group_account_balance_is_refused_not_a_silent_zero(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1', 500));
        $group = $this->ledger->account('1000');

        foreach ([
            'balance' => fn () => $this->accounting->balance($group),
            'baseBalance' => fn () => $this->accounting->baseBalance($group),
            'statement' => fn () => $this->accounting->statement($group, '2026-03-01', '2026-03-31'),
        ] as $what => $read) {
            try {
                $read();
                $this->fail("{$what} of a group account answered");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('group account', $e->getMessage(), $what);
            }
        }
    }

    public function test_preview_shows_debits_and_credits_without_writing(): void
    {
        $preview = $this->accounting->preview($this->ledger, $this->expense('E1', 300));

        $this->assertSame(['Dr 5000 300 USD (base 300)', 'Cr 1100 300 USD (base 300)'], $preview->journal());
        $this->assertCount(1, $preview->transfers);
        $this->assertSame(0, $this->entryCount());
    }

    public function test_an_unbalanced_entry_is_refused_with_its_journal(): void
    {
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
                ->increase('1100', 100)->increase('4000', 99));
            $this->fail('posted an unbalanced entry');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('Dr 1100 100 USD', $e->getMessage());
        }
    }

    public function test_a_full_swap_is_caught_when_one_side_is_wrong(): void
    {
        // "A sale decreases cash" + "increases sales": does not balance.
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->decrease('1100', 100)->increase('4000', 100));
    }

    public function test_a_single_line_entry_is_refused(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')->increase('1100', 100));
    }

    public function test_unknown_and_group_accounts_are_refused(): void
    {
        foreach (['9999', '1000'] as $code) {
            try {
                $this->accounting->post($this->ledger, EntryDraft::forRef('x', $code, 'r', '2026-03-10', 'bad')
                    ->increase($code, 100)->increase('4000', 100));
                $this->fail("posted to {$code}");
            } catch (InvalidEntry $e) {
                $this->assertMatchesRegularExpression('/Unknown account|group account/', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_party_rules(): void
    {
        // Required: a receivable needs a party.
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
                ->increase('1200', 100)->increase('4000', 100));
            $this->fail('receivable without party');
        } catch (InvalidEntry $e) {
            $this->assertStringContainsString('needs a party', $e->getMessage());
        }
        // None: a stray party on sales is refused.
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('takes no party');
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '2', 'r', '2026-03-10', 'bad')
            ->increase('1100', 100)->increase('4000', 100, $this->customer));
    }

    public function test_an_account_cannot_go_up_and_down_in_one_entry(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
            ->increase('1100', 100)->decrease('1100', 40)->increase('4000', 60));
    }

    public function test_an_archived_account_is_refused(): void
    {
        $this->ledger->account('5000')->update(['archived_at' => now()]);

        $this->expectException(InvalidEntry::class);
        $this->accounting->post($this->ledger, $this->expense('E1', 100));
    }

    public function test_guards_on_amounts_and_dates(): void
    {
        config(['accounting.posting.max_line_amount' => 1_000]);
        try {
            $this->accounting->post($this->ledger, $this->sale('S1', 1_001));
            $this->fail('over the cap');
        } catch (InvalidEntry) {
        }
        try {
            $this->accounting->post($this->ledger, $this->sale('S2', 100, '2026-05-01'));
            $this->fail('too far ahead');
        } catch (InvalidEntry) {
        }
        $this->ledger->update(['starts_on' => '2026-03-01']);
        $this->expectException(PeriodClosed::class);
        $this->accounting->post($this->ledger->fresh(), $this->sale('S3', 100, '2026-02-28'));
    }

    public function test_sqlite_posts_only_with_foreign_keys_enforced(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('SQLite only.');
        }
        // Off, the composite keys would let a transfer name another ledger's account or period.
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            $this->accounting->post($this->ledger, $this->sale('S1'));
            $this->fail('posted with foreign keys off');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('foreign_key_constraints', $e->getMessage());
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        $this->assertSame(0, $this->entryCount());
    }

    public function test_a_party_type_with_a_colon_is_refused(): void
    {
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap(['crm:customer' => \Jd1378\Accounting\Tests\Fixtures\Customer::class]);
        try {
            $this->expectException(InvalidArgumentException::class);
            EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'x')->increase('1200', 5, $this->customer);
        } finally {
            \Illuminate\Database\Eloquent\Relations\Relation::morphMap([], false);
        }
    }

    public function test_amounts_are_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')->increase('1100', -5);
    }

    public function test_a_failed_post_leaves_nothing_behind(): void
    {
        try {
            $this->accounting->post($this->ledger, EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')
                ->increase('1100', 100)->increase('9999', 100));
        } catch (InvalidEntry) {
        }

        $this->assertSame(0, $this->entryCount());
        $this->accounting->post($this->ledger, $this->sale('S1'));
        $this->assertSame('JE-2026-000001', Entry::query()->value('number'));
    }

    public function test_ledgers_are_isolated(): void
    {
        $other = $this->accounting->createLedger('Other', 'USD', '2026-01-01');
        $this->accounting->seedChart($other, [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
        ]);

        $this->accounting->post($this->ledger, $this->sale('S1', 500));
        $this->accounting->post($other, $this->sale('S1', 700));

        $this->assertSame(500, $this->bal('1100'));
        $this->assertSame(700, $this->accounting->baseBalance($other->account('1100')));
        $this->assertSame(2, $this->entryCount());
    }

    public function test_a_ledger_with_entries_keeps_its_identity(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->expectException(ImmutableRecord::class);
        $this->ledger->update(['timezone' => 'Asia/Tehran']);
    }

    public function test_account_parent_rules(): void
    {
        foreach ([
            ['code' => '1300', 'name' => 'x', 'type' => 'asset', 'parent' => '1100'],      // postable parent
            ['code' => '2900', 'name' => 'x', 'type' => 'liability', 'parent' => '1000'],  // other type
        ] as $row) {
            try {
                $this->accounting->seedChart($this->ledger, [$row]);
                $this->fail('bad parent accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/must be a group account|same type/', $e->getMessage());
            }
        }
        $this->assertNull($this->ledger->accounts()->where('code', '1300')->first());
    }

    public function test_a_contra_account_increases_on_the_opposite_side(): void
    {
        $this->accounting->seedChart($this->ledger, [
            ['code' => '4100', 'name' => 'Sales returns', 'type' => 'revenue', 'contra' => true],
        ]);
        $this->accounting->post($this->ledger, $this->sale('S1', 1_000));
        $this->accounting->post($this->ledger, EntryDraft::forRef('ret', '1', 'refund', '2026-03-11', 'Return')
            ->increase('4100', 200)->decrease('1100', 200));

        $this->assertSame(200, $this->bal('4100'));
        $this->assertSame(800, $this->bal('1100'));
        $this->assertSame(800, $this->accounting->incomeStatement($this->ledger, '2026-03-01', '2026-03-31')->netIncome());
    }

    public function test_prepare_periods_creates_rows_ahead(): void
    {
        $this->accounting->preparePeriods($this->ledger, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-06-30'));

        $this->assertSame(['2026-03', '2026-04', '2026-05', '2026-06'],
            $this->ledger->periods()->orderBy('starts_on')->pluck('key')->all());
    }

    public function test_balance_dates_must_be_strict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->accounting->balance($this->ledger->account('1100'), '2026-3-5');
    }

    public function test_entry_rows_are_written_once(): void
    {
        $this->accounting->post($this->ledger, $this->sale('S1'));

        $this->assertSame(1, DB::table('accounting_transfers')->count());
    }

    public function test_a_parent_with_children_stays_a_group(): void
    {
        $this->expectException(ImmutableRecord::class);
        $this->ledger->account('1000')->update(['is_postable' => true]);
    }

    public function test_only_assets_and_liabilities_are_revaluable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->accounting->seedChart($this->ledger, [['code' => '4500', 'name' => 'x', 'type' => 'revenue', 'revaluable' => true]]);
    }

    public function test_a_ledger_needs_a_saved_owner_and_a_real_start_date(): void
    {
        foreach ([
            fn () => $this->accounting->createLedger('x', 'USD', '2026-01-01', owner: new \Jd1378\Accounting\Tests\Fixtures\Customer(['name' => 'x'])),
            fn () => $this->accounting->createLedger('x', 'USD', startsOn: '2026-02-30'),
            fn () => $this->accounting->createLedger('x', 'USD', startsOn: '2026-12-14T23:00:00-05:00'),
        ] as $create) {
            try {
                $create();
                $this->fail('bad ledger accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unknown_currency_is_refused_on_read(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->accounting->balance($this->ledger->account('1100'), currency: 'usd');
    }

    public function test_year_zero_is_not_a_date(): void
    {
        $this->expectException(InvalidArgumentException::class);
        EntryDraft::forRef('x', '1', 'r', '0000-01-01', 'x');
    }

    public function test_preview_refuses_what_post_refuses_in_the_draft(): void
    {
        foreach ([
            EntryDraft::forRef('x', '1', 'r', '2026-03-10', 'bad')->increase('1100', 100)->increase('4000', 90),
            EntryDraft::forRef('x', '2', 'r', '2026-09-10', 'too far ahead')->increase('1100', 100)->increase('4000', 100),
            EntryDraft::forRef('x', '3', 'r', '2026-03-10', 'bad')->increase('1200', 100)->increase('4000', 100),
        ] as $draft) {
            foreach (['preview', 'post'] as $call) {
                try {
                    $this->accounting->{$call}($this->ledger, $draft);
                    $this->fail("{$call} accepted {$draft->description}");
                } catch (InvalidEntry) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_setup_arguments_are_refused_as_invalid_arguments(): void
    {
        foreach ([
            'duplicate code' => fn () => $this->accounting->seedChart($this->ledger, [
                ['code' => '1300', 'name' => 'Bank', 'type' => 'asset'], ['code' => '1300', 'name' => 'Cash', 'type' => 'liability'],
            ]),
            'unknown type' => fn () => $this->accounting->seedChart($this->ledger, [['code' => '1301', 'name' => 'x', 'type' => 'Asset']]),
            'unknown parties' => fn () => $this->accounting->seedChart($this->ledger, [['code' => '1302', 'name' => 'x', 'type' => 'asset', 'parties' => 'Required']]),
            'long code' => fn () => $this->accounting->seedChart($this->ledger, [['code' => str_repeat('9', 33), 'name' => 'x', 'type' => 'asset']]),
            'long scope' => fn () => DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', str_repeat('9', 40))),
            'unsaved ledger purge' => fn () => $this->accounting->purgeLedger(new \Jd1378\Accounting\Models\Ledger(['name' => 'x'])),
        ] as $what => $call) {
            try {
                $call();
                $this->fail("accepted: {$what}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull(\Jd1378\Accounting\Models\Account::query()->where('code', '1300')->first());
    }

    public function test_a_deep_chart_is_not_reported_as_a_cycle(): void
    {
        $parent = '1000';
        for ($i = 1; $i <= 64; $i++) {
            $this->accounting->seedChart($this->ledger, [['code' => "G{$i}", 'name' => 'g', 'type' => 'asset', 'postable' => false, 'parent' => $parent]]);
            $parent = "G{$i}";
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 64 levels deep');
        $this->accounting->seedChart($this->ledger, [['code' => 'G65', 'name' => 'g', 'type' => 'asset', 'postable' => false, 'parent' => $parent]]);
    }

    public function test_a_purge_erases_every_kind_of_row_and_a_recreated_ledger_starts_clean(): void
    {
        config(['accounting.exchange.account' => '7900']);
        $chart = [
            ['code' => '1100', 'name' => 'Cash', 'type' => 'asset'],
            ['code' => '1150', 'name' => 'USDT wallet', 'type' => 'asset', 'fixed_currency' => 'USDT', 'revaluable' => true],
            ['code' => '2150', 'name' => 'User balances', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required', 'never_negative' => true],
            ['code' => '2160', 'name' => 'Pending', 'type' => 'liability', 'fixed_currency' => 'USDT', 'parties' => 'required'],
            ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue'],
            ['code' => '7900', 'name' => 'Exchange', 'type' => 'revenue'],
        ];
        $ledger = $this->accounting->createLedger('Tenant', 'USD', '2026-01-01');
        $this->accounting->seedChart($ledger, $chart);
        $this->accounting->post($ledger, $this->sale('S1', 100, '2026-01-10'));
        $this->accounting->hardClosePeriod($ledger, '2026-01');
        $this->accounting->post($ledger, EntryDraft::forRef('dep', '1', 'deposit', '2026-03-10', 'Deposit')
            ->increase('1150', 100, currency: 'USDT', baseAmount: 100)->increase('2150', 100, $this->customer, 'USDT', 100));
        $withdrawal = \Jd1378\Accounting\Tests\Fixtures\Invoice::query()->create(['number' => 'WD-1']);
        $this->accounting->holds($ledger)->place($withdrawal, '2150', '2160', 40, $this->customer, 'USDT', 40);
        $this->accounting->revalue($ledger, '2026-03-14', fn ($a, $c, int $units) => $units * 2);
        DB::transaction(fn () => $this->accounting->nextNumber($ledger, 'INV', '2026'));
        $this->accounting->reverse($this->accounting->post($ledger, $this->sale('S2', 5)), 'duplicate');
        $accounts = DB::table('accounting_accounts')->where('ledger_id', $ledger->getKey())->pluck('id');
        $periods = DB::table('accounting_periods')->where('ledger_id', $ledger->getKey())->pluck('id');
        $this->assertSame(1, DB::table('accounting_balance_locks')->whereIn('account_id', $accounts)->count());

        $this->accounting->purgeLedger($ledger);

        foreach (['accounting_entries', 'accounting_transfers', 'accounting_periods', 'accounting_accounts', 'accounting_sequences', 'accounting_ledgers'] as $table) {
            $this->assertSame(0, DB::table($table)->where($table === 'accounting_ledgers' ? 'id' : 'ledger_id', $ledger->getKey())->count(), $table);
        }
        $this->assertSame(0, DB::table('accounting_balance_locks')->whereIn('account_id', $accounts)->count());
        $this->assertSame(0, DB::table('accounting_period_balances')->whereIn('period_id', $periods)->count());

        $again = $this->accounting->createLedger('Tenant', 'USD', '2026-01-01');
        $this->accounting->seedChart($again, $chart);
        $this->assertSame(0, $this->accounting->baseBalance($again->account('1100')));
        $this->assertSame(1, DB::transaction(fn () => $this->accounting->nextNumber($again, 'INV', '2026')));
        $this->assertTrue($this->accounting->verify()->ok());
    }

    public function test_a_ledger_purged_already_is_refused(): void
    {
        $stale = \Jd1378\Accounting\Models\Ledger::query()->findOrFail($this->ledger->getKey());
        $this->accounting->purgeLedger($this->ledger);

        foreach (['the same model' => $this->ledger, 'another copy' => $stale] as $what => $ledger) {
            try {
                $this->accounting->purgeLedger($ledger);
                $this->fail("a second purge of {$what} passed silently");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unknown_fixed_currency_in_a_chart_is_an_invalid_entry(): void
    {
        $this->expectException(InvalidEntry::class);
        $this->expectExceptionMessage('Unknown currency XYZ');
        $this->accounting->seedChart($this->ledger, [['code' => '1101', 'name' => 'Bank', 'type' => 'asset', 'fixed_currency' => 'XYZ']]);
    }

    public function test_meta_that_cannot_be_stored_as_json_is_refused_by_the_draft(): void
    {
        foreach (['invalid UTF-8' => ['note' => "\xC3\x28"], 'NAN' => ['x' => NAN]] as $what => $meta) {
            try {
                $this->sale('S1')->meta($meta);
                $this->fail("meta with {$what} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot be stored as JSON', $e->getMessage());
            }
        }
    }

    public function test_an_account_is_never_deleted(): void
    {
        $this->expectException(ImmutableRecord::class);
        $this->expectExceptionMessage('archive it instead');
        $this->ledger->account('2300')->delete();
    }

    public function test_a_moved_subtree_counts_toward_the_depth_limit(): void
    {
        $parent = '1000';
        for ($i = 1; $i <= 59; $i++) {
            $this->accounting->seedChart($this->ledger, [['code' => "G{$i}", 'name' => 'g', 'type' => 'asset', 'postable' => false, 'parent' => $parent]]);
            $parent = "G{$i}";
        }
        $this->accounting->seedChart($this->ledger, [['code' => 'X0', 'name' => 'x', 'type' => 'asset', 'postable' => false]]);
        for ($i = 1, $below = 'X0'; $i <= 10; $i++, $below = 'X'.($i - 1)) {
            $this->accounting->seedChart($this->ledger, [['code' => "X{$i}", 'name' => 'x', 'type' => 'asset', 'postable' => false, 'parent' => $below]]);
        }

        // Under G59, X0 would have 60 ancestors and X10 70.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 64 levels deep');
        $this->ledger->account('X0')->update(['parent_id' => $this->ledger->account('G59')->getKey()]);
    }

    public function test_migrations_refuse_a_table_prefix(): void
    {
        config(['database.connections.prefixed' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'acc_']]);
        config(['accounting.connection' => 'prefixed']);
        $migration = require __DIR__.'/../../database/migrations/2026_12_14_000001_create_accounting_tables.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('do not support a table prefix');
        $migration->up();
    }
}
