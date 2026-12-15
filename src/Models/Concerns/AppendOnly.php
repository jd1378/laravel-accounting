<?php

namespace Jd1378\Accounting\Models\Concerns;

use Jd1378\Accounting\Exceptions\ImmutableRecord;

/**
 * Rows only the package writes (through the query builder, after its own
 * checks). Eloquent reads them but never creates, updates or deletes one: a
 * row made from mass-assigned attributes would skip every posting rule the
 * database does not enforce. The pgsql triggers refuse updates and deletes
 * for every other writer too; this trait gives a clear error earlier.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::creating(function ($model): never {
            throw new ImmutableRecord(class_basename($model).' rows are written by the package only (Accounting::post(), reverse(), hardClosePeriod()...).');
        });
        static::updating(function ($model): never {
            throw new ImmutableRecord(class_basename($model).' rows are append-only; correct the books with a reversing entry.');
        });
        static::deleting(function ($model): never {
            throw new ImmutableRecord(class_basename($model).' rows are append-only; correct the books with a reversing entry.');
        });
    }
}
