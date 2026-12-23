<?php

namespace Jd1378\Accounting\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Jd1378\Accounting\Allocation;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Posting\EntryDraft;
use Jd1378\Accounting\Tests\Fixtures\Customer;
use Jd1378\Accounting\Tests\TestCase;

/** Values PHP or a driver would change on the way to the database without an error. */
class InputTest extends TestCase
{
    public function test_a_nul_byte_is_refused_wherever_text_is_stored_or_looked_up(): void
    {
        $entry = $this->accounting->post($this->ledger, $this->sale('S1'));
        $party = fn () => (new class extends Customer
        {
            protected $keyType = 'string';

            public $incrementing = false;

            public function getMorphClass(): string
            {
                return 'customer'; // an anonymous class name has a NUL byte itself
            }
        })->newFromBuilder(['id' => "7\0x"]);
        $typed = new class extends Customer
        {
            public function getMorphClass(): string
            {
                return "customer\0x";
            }
        };
        $typed = $typed->newFromBuilder(['id' => 7]);
        $holds = $this->accounting->holds($this->ledger);
        $draft = fn (string $id = 's', string $purpose = 'p', string $text = 't') => EntryDraft::forRef('test', $id, $purpose, '2026-03-10', $text);

        foreach ([
            'source id' => fn () => $draft("a\0b"),
            'purpose' => fn () => $draft(purpose: "a\0b"),
            'description' => fn () => $draft(text: "a\0b"),
            'memo' => fn () => $draft()->increase('1100', 1, memo: "a\0b"),
            'account' => fn () => $draft()->increase("1100\0", 1),
            'party' => fn () => $draft()->increase('1200', 1, $party()),
            'actor' => fn () => $draft()->by($party()),
            'closing actor' => fn () => $this->accounting->softClosePeriod($this->ledger, '2026-01', $party()),
            'reversal reason' => fn () => $this->accounting->reverse($this->ledger, $entry, "bad\0reason"),
            'series' => fn () => DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, "INV\0x", '2026')),
            'scope' => fn () => DB::transaction(fn () => $this->accounting->nextNumber($this->ledger, 'INV', "2026\0x")),
            'balance party' => fn () => $this->accounting->balance($this->ledger->account('1200'), null, $party()),
            'hold status' => fn () => $this->accounting->holds($this->ledger)->status($party()),
            'account lookup' => fn () => $this->ledger->account("1100\0x"),
            'account name' => fn () => $this->ledger->account('1100')->update(['name' => "a\0b"]),
            'new account' => fn () => Account::query()->create(['ledger_id' => $this->ledger->getKey(), 'code' => "9\0", 'name' => 'x', 'type' => 'asset']),
            'ledger name' => fn () => $this->accounting->createLedger("a\0b", 'USD', '2026-01-01', 'UTC'),
            'ledger owner key' => fn () => $this->ledger->fresh()->update(['owner_type' => 'customer', 'owner_id' => "7\0x"]),
            'ledger owner type' => fn () => $this->ledger->fresh()->owner()->associate($typed)->save(),
            'held document key' => fn () => $holds->status($party()),
            'held document type' => fn () => $holds->status($typed),
            'ended document type' => fn () => $holds->release($typed),
            'currency name' => fn () => $this->accounting->defineCurrency('GBP', 2, "a\0b"),
            'currency name changed' => fn () => \Jd1378\Accounting\Models\Currency::query()->findOrFail('EUR')->update(['name' => "a\0b"]),
            'numbering series' => function () {
                config(['accounting.numbering.enabled' => true, 'accounting.numbering.series' => "J\0E"]);
                $books = $this->accounting->createLedger('Numbered', 'USD', '2026-01-01', 'UTC');
                $this->accounting->seedChart($books, [['code' => '1100', 'name' => 'Cash', 'type' => 'asset'], ['code' => '4000', 'name' => 'Sales', 'type' => 'revenue']]);
                $this->accounting->post($books, $this->sale('N1'));
            },
        ] as $what => $call) {
            $this->assertRefusedAs('NUL byte', $call, $what);
        }
        $this->assertSame(1, $this->entryCount());
    }

    public function test_an_amount_that_is_not_an_int_is_refused_not_cast(): void
    {
        $draft = fn () => EntryDraft::forRef('test', 's', 'p', '2026-03-10', 't');
        $holds = $this->accounting->holds($this->ledger);

        foreach ([
            'increase' => fn () => $draft()->increase('1100', 19.99),
            'decrease' => fn () => $draft()->decrease('1100', 19.99),
            'a whole float' => fn () => $draft()->increase('1100', 1999.0),
            'a numeric string' => fn () => $draft()->increase('1100', '1999'),
            'true' => fn () => $draft()->increase('1100', true),
            'null' => fn () => $draft()->increase('1100', null),
            'a true baseAmount' => fn () => $draft()->increase('1100', 100, currency: 'EUR', baseAmount: true),
            'baseAmount' => fn () => $draft()->increase('1100', 100, currency: 'EUR', baseAmount: 109.5),
            'gain' => fn () => $draft()->exchangeGain('EUR', 1.5),
            'loss' => fn () => $draft()->exchangeLoss('EUR', 1.5),
            'hold' => fn () => $holds->place($this->customer, '1100', '1100', 1.5),
            'settlement' => fn () => $holds->settle($this->customer, '1100', paidBaseAmount: 1.5),
            'allocation' => fn () => Allocation::split(10.5, [1, 1]),
        ] as $what => $call) {
            $this->assertRefusedAs($what === 'hold' ? 'liability' : 'integer in minor units', $call, $what);
        }
        $this->accounting->post($this->ledger, $draft()->increase('1100', 1999)->increase('4000', 1999));
        $this->assertSame(1999, $this->bal('1100'));
    }

    public function test_a_party_loaded_without_its_key_is_refused(): void
    {
        // Cast to '', every such customer would be one and the same party.
        $keyless = Customer::query()->select('name')->firstOrFail();
        $this->assertRefusedAs('key column', fn () => EntryDraft::forRef('t', '1', 'p', '2026-03-10', 't')->increase('1200', 1, $keyless), 'party');
        $this->assertRefusedAs('key column', fn () => EntryDraft::forRef('t', '1', 'p', '2026-03-10', 't')->by($keyless), 'actor');
        $this->assertRefusedAs('key column', fn () => $this->accounting->balance($this->ledger->account('1200'), null, $keyless), 'balance');
        $this->assertRefusedAs('key column', fn () => $this->accounting->createLedger('x', 'USD', '2026-01-01', 'UTC', $keyless), 'owner');
    }

    public function test_malformed_keys_and_chart_rows_are_named_not_raw_errors(): void
    {
        foreach ([
            'soft close' => fn () => $this->accounting->softClosePeriod($this->ledger, "\xC3\x28"),
            'hard close' => fn () => $this->accounting->hardClosePeriod($this->ledger, "\xC3\x28"),
            'year end' => fn () => $this->accounting->postYearEndClose($this->ledger, "\xC3\x28", '3900'),
        ] as $what => $call) {
            $this->assertRefusedAs('Not a', $call, $what);
        }
        foreach ([['name' => 'x', 'type' => 'asset'], ['code' => '1', 'type' => 'asset'], ['code' => '1', 'name' => 'x'], 'abc'] as $row) {
            $this->assertRefusedAs('Chart row 0 needs', fn () => $this->accounting->seedChart($this->ledger, [$row]), json_encode($row));
        }
        $this->assertRefusedAs('decimals', fn () => $this->accounting->defineCurrency('GBP', true), 'bool decimals');

        foreach ([
            'account code' => fn () => $this->accounting->seedChart($this->ledger, [['code' => '', 'name' => 'x', 'type' => 'asset']]),
            'account name' => fn () => $this->accounting->seedChart($this->ledger, [['code' => '9', 'name' => '  ', 'type' => 'asset']]),
            'renamed account' => fn () => $this->ledger->account('1100')->update(['name' => '']),
            'ledger name' => fn () => $this->accounting->createLedger(' ', 'USD', '2026-01-01', 'UTC'),
        ] as $what => $call) {
            $this->assertRefusedAs('cannot be empty', $call, $what);
        }
        $this->assertRefusedAs('cannot be empty', fn () => $this->ledger->fresh()->update(['owner_type' => 'customer', 'owner_id' => '']), 'ledger owner');
        // createLedger() checks it too, but a ledger can change it later.
        $this->assertRefusedAs('at most 32 characters', fn () => $this->ledger->update(['exchange_account' => str_repeat('9', 33)]), 'exchange account');
        $this->assertSame(0, \Jd1378\Accounting\Models\Ledger::query()->where('name', '!=', 'Test books')->count());
    }

    public function test_every_index_name_fits_mysql(): void
    {
        if (self::usingPgsql()) {
            $this->markTestSkipped('PostgreSQL cuts a long name, so it would not show.');
        }
        foreach (DB::select("select name from sqlite_master where type = 'index' and tbl_name like 'accounting_%'") as $index) {
            $this->assertLessThanOrEqual(63, strlen($index->name), $index->name);
        }
        $this->assertTrue(Schema::hasIndex('accounting_period_balances', 'accounting_period_balances_account_idx'));
    }

    private function assertRefusedAs(string $message, Closure $call, string $what): void
    {
        try {
            $call();
        } catch (InvalidArgumentException|\Jd1378\Accounting\Exceptions\InvalidEntry $e) {
            $this->assertStringContainsString($message, $e->getMessage(), $what);

            return;
        }
        $this->fail("{$what} was accepted.");
    }
}
