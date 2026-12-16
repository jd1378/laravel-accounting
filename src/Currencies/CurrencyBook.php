<?php

namespace Jd1378\Accounting\Currencies;

use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Support\Text;

/**
 * The currencies a ledger may use. Exchange rates are not kept here: the
 * application converts with whatever source it trusts and posts both amounts.
 */
final class CurrencyBook
{
    /**
     * Define a currency (idempotent): the decimals of its minor unit, the unit
     * amounts are stored in. At most 8; never changes once defined. A
     * currency nothing uses yet can be deleted (Currency::delete(), e.g. a
     * typo); once a ledger, account or transfer uses it, the delete is
     * refused. $name is kept from the first definition.
     */
    public function define(string $code, mixed $decimals, ?string $name = null): Currency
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

    /**
     * The decimals of a defined currency; refuses an unknown one. Not cached:
     * a worker would keep accepting a currency another process deleted, or
     * one of another tenant's database, for one primary-key read per posting.
     */
    public function decimals(string $code): int
    {
        // Before the lookup: a case-insensitive collation (MySQL) would find 'USD' for 'usd'.
        if (! preg_match('/\A[A-Z0-9]{2,10}\z/', $code)) {
            throw new InvalidArgumentException("A currency code is 2-10 upper-case letters or digits (got {$code}).");
        }

        return (int) (Currency::query()->useWritePdo()->whereKey($code)->value('decimals')
            ?? throw new InvalidEntry("Unknown currency {$code}; define it first."));
    }
}
