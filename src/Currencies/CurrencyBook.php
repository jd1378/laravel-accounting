<?php

namespace Jd1378\Accounting\Currencies;

use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Text;

/**
 * The currencies a ledger may use. Exchange rates are not kept here: the
 * application converts with whatever source it trusts and posts both amounts.
 */
final class CurrencyBook
{
    /** @var array<string, int> by database and code: a process may serve several (tenants, tests) */
    private array $decimals = [];

    /**
     * Define a currency (idempotent): the decimals of its minor unit, the unit
     * amounts are stored in. At most 8; never changes once defined. A
     * currency nothing uses yet can be deleted (Currency::delete(), e.g. a
     * typo); once a ledger, account or transfer uses it, the delete is
     * refused. $name is kept from the first definition.
     */
    public function define(string $code, int $decimals, ?string $name = null): Currency
    {
        // Before the lookup: a case-insensitive collation would find 'USD' for 'usd'.
        Currency::assertDefinable($code, $decimals);
        if ($name !== null) {
            Text::assertStorable($name, 'A currency name', 255);
        }

        $currency = Currency::query()->firstOrCreate(['code' => $code], ['decimals' => $decimals, 'name' => $name]);
        if ($currency->decimals !== $decimals) {
            throw new InvalidArgumentException("Currency {$code} is already defined with {$currency->decimals} decimals.");
        }

        return $currency;
    }

    /** @internal called when a currency row is deleted */
    public function forget(string $code): void
    {
        unset($this->decimals[self::key($code)]);
    }

    public function decimals(string $code): int
    {
        $key = self::key($code);
        if (isset($this->decimals[$key])) {
            return $this->decimals[$key];
        }
        // Before the lookup: a case-insensitive collation (MySQL) would find 'USD' for 'usd'.
        if (! preg_match('/\A[A-Z0-9]{2,10}\z/', $code)) {
            throw new InvalidArgumentException("A currency code is 2-10 upper-case letters or digits (got {$code}).");
        }
        $decimals = Currency::query()->useWritePdo()->whereKey($code)->value('decimals')
            ?? throw new InvalidEntry("Unknown currency {$code}; define it first.");
        // Cached once committed: a definition that rolls back is forgotten.
        AccountingDb::connection()->afterCommit(fn () => $this->decimals[$key] = (int) $decimals);

        return (int) $decimals;
    }

    private static function key(string $code): string
    {
        $db = AccountingDb::connection();

        return "{$db->getName()}|{$db->getDatabaseName()}|{$code}";
    }
}
