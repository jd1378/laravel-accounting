<?php

namespace Jd1378\Accounting\Invariants;

final class Breach
{
    /** A check lists at most this many breaches of one kind, then says it stopped. */
    public const LIST_LIMIT = 1000;

    /** The marker a check yields after LIST_LIMIT breaches, so a capped list is never read as the total. */
    public static function truncated(string $invariant, string $ledgerId, string $what, Severity $severity = Severity::Integrity): self
    {
        return new self($invariant, $ledgerId, 'more than '.self::LIST_LIMIT." {$what}; only the first ".self::LIST_LIMIT.' are listed', ['truncated' => true], $severity);
    }

    /** @param  array<string, mixed>  $context */
    public function __construct(
        public readonly string $invariant,
        public readonly string $ledgerId,
        public readonly string $message,
        public readonly array $context = [],
        public readonly Severity $severity = Severity::Integrity,
    ) {
    }
}
