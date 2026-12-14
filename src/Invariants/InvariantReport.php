<?php

namespace Jd1378\Accounting\Invariants;

final class InvariantReport
{
    /** @param  list<Breach>  $breaches */
    public function __construct(public readonly array $breaches)
    {
    }

    public function ok(): bool
    {
        return $this->breaches === [];
    }
}
