<?php

namespace Jd1378\Accounting\Models\Concerns;

trait UsesAccountingConnection
{
    public function getConnectionName(): ?string
    {
        return config('accounting.connection') ?? parent::getConnectionName();
    }
}
