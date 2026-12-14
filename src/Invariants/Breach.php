<?php

namespace Jd1378\Accounting\Invariants;

final class Breach
{
    /** @param  array<string, mixed>  $context */
    public function __construct(
        public readonly string $invariant,
        public readonly string $ledgerId,
        public readonly string $message,
        public readonly array $context = [],
    ) {
    }
}
