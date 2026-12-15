<?php

namespace Jd1378\Accounting\Currencies;

use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Currency;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * The currencies a ledger may use. Exchange rates are not kept here: the
 * application converts with whatever source it trusts and posts both amounts.
 */
final class CurrencyBook
{
    /** @var array<string, int> */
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
        if (! preg_match('/\A[A-Z0-9]{2,10}\z/', $code)) {
            throw new InvalidArgumentException("Currency code must be 2-10 upper-case letters or digits (got {$code}).");
        }
        if ($decimals < 0 || $decimals > 8) {
            throw new InvalidArgumentException('Currency decimals must be 0..8: 64-bit amounts must still hold billions of units.');
        }
        if ($name !== null && ! mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('A currency name is not valid UTF-8.');
        }
        if ($name !== null && mb_strlen($name) > 255) {
            throw new InvalidArgumentException('A currency name has at most 255 characters.');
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
        unset($this->decimals[$code]);
    }

    public function decimals(string $code): int
    {
        if (isset($this->decimals[$code])) {
            return $this->decimals[$code];
        }
        $decimals = Currency::query()->whereKey($code)->value('decimals')
            ?? throw new InvalidEntry("Unknown currency {$code}; define it first.");
        // Cached once committed: a definition that rolls back is forgotten.
        AccountingDb::connection()->afterCommit(fn () => $this->decimals[$code] = (int) $decimals);

        return (int) $decimals;
    }
}
