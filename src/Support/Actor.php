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
        if (mb_strlen($actor->getMorphClass()) > 100) {
            throw new InvalidArgumentException("An actor's morph type has at most 100 characters.");
        }
        if (mb_strlen((string) $actor->getKey()) > 64) {
            throw new InvalidArgumentException("An actor's key has at most 64 characters.");
        }
    }
}
