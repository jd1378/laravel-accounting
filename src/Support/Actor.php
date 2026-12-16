<?php

namespace Jd1378\Accounting\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @internal */
final class Actor
{
    /** A saved model whose morph type and key fit the actor columns (100 and 64 characters), or null. */
    public static function assertStorable(?Model $actor): void
    {
        if ($actor === null) {
            return;
        }
        if (! $actor->exists) {
            throw new InvalidArgumentException('An actor must be a saved model.');
        }
        ModelKey::of($actor, 'An actor');
    }
}
