<?php

namespace Jd1378\Accounting\Enums;

use Jd1378\Accounting\Support\Ints;

enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Revenue = 'revenue';
    case Expense = 'expense';

    /**
     * The one place direction is decided. Exhaustive on purpose: a new case
     * is an UnhandledMatchError here, never a silent default.
     */
    public function isDebitNormal(): bool
    {
        return match ($this) {
            self::Asset, self::Expense => true,
            self::Liability, self::Equity, self::Revenue => false,
        };
    }

    /**
     * Balance-sheet accounts carry their balance across fiscal years;
     * income-statement accounts are closed into equity at year end.
     */
    public function isPermanent(): bool
    {
        return match ($this) {
            self::Asset, self::Liability, self::Equity => true,
            self::Revenue, self::Expense => false,
        };
    }

    /**
     * Whether "increase" posts to the debit side for this type, taking a
     * contra flag into account (a contra account increases on the opposite
     * side of its type).
     */
    public function increasesOnDebit(bool $contra = false): bool
    {
        return $this->isDebitNormal() !== $contra;
    }

    /**
     * A signed ledger sum (debit positive) as the balance a reader expects:
     * positive when the account holds what it normally holds (for a contra
     * account, the opposite of its type).
     */
    public function naturalBalance(int $signedSum, bool $contra = false): int
    {
        return $this->increasesOnDebit($contra) ? $signedSum : Ints::neg($signedSum);
    }
}
