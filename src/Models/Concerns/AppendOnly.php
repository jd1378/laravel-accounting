<?php

namespace Jd1378\Accounting\Models\Concerns;

use Jd1378\Accounting\Exceptions\ImmutableRecord;

/**
 * Refuses update and delete through Eloquent. The pgsql triggers refuse them
 * for every other writer too; this trait gives a clear error earlier.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(function ($model): never {
            throw new ImmutableRecord(class_basename($model).' is append-only; post a reversing entry instead.');
        });
        static::deleting(function ($model): never {
            throw new ImmutableRecord(class_basename($model).' is append-only; post a reversing entry instead.');
        });
    }
}
