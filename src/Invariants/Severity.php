<?php

namespace Jd1378\Accounting\Invariants;

/** What a breach means for whoever reads it, and the exit code of accounting:verify. */
enum Severity: string
{
    /** Rows that break a rule or changed after a close: a bypass, a bug or tampering. */
    case Integrity = 'integrity';

    /** A check that could not run (or nothing to check): the books are not known to be sound. */
    case Unchecked = 'unchecked';

    /** A state the package allows that someone must act on, such as an overdraft left by a reversal. */
    case Attention = 'attention';

    public function exitCode(): int
    {
        return match ($this) {
            self::Integrity => 1,
            self::Unchecked => 3,   // 2 is Symfony's "invalid usage"
            self::Attention => 4,
        };
    }

    /** The worst first: an integrity breach outranks a check that could not run, which outranks an attention item. */
    public function rank(): int
    {
        return match ($this) {
            self::Integrity => 3,
            self::Unchecked => 2,
            self::Attention => 1,
        };
    }
}
