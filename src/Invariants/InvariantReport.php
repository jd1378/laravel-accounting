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

    /** The most serious severity reported, or null when every check passed. */
    public function worst(): ?Severity
    {
        $worst = null;
        foreach ($this->breaches as $b) {
            if ($worst === null || $b->severity->rank() > $worst->rank()) {
                $worst = $b->severity;
            }
        }

        return $worst;
    }
}
