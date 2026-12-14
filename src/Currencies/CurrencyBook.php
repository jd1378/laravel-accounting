<?php

namespace Jd1378\Accounting\Currencies;

use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Models\Currency;

/**
 * The currencies a ledger may use. Exchange rates are not kept here: the
 * application converts with whatever source it trusts and posts both amounts.
 */
final class CurrencyBook
{
    /** @var array<string, int> */
    private array $scales = [];

    /**
     * Define a currency (idempotent). The scale is the number of decimals the
     * books keep for it, at most 8, and never changes once defined.
     */
    public function define(string $code, int $scale, ?string $name = null): Currency
    {
        if (! preg_match('/^[A-Z0-9]{2,10}$/', $code)) {
            throw new InvalidArgumentException("Currency code must be 2-10 upper-case letters or digits (got {$code}).");
        }
        if ($scale < 0 || $scale > 8) {
            throw new InvalidArgumentException('Currency scale must be 0..8: 64-bit amounts must still hold billions of units.');
        }

        $currency = Currency::query()->firstOrCreate(['code' => $code], ['scale' => $scale, 'name' => $name]);
        if ($currency->scale !== $scale) {
            throw new InvalidArgumentException("Currency {$code} is already defined with scale {$currency->scale}.");
        }

        return $currency;
    }

    public function scale(string $code): int
    {
        return $this->scales[$code] ??= Currency::query()->whereKey($code)->value('scale')
            ?? throw new InvalidEntry("Unknown currency {$code}; define it first.");
    }
}
