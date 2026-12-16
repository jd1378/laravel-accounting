<?php

namespace Jd1378\Accounting\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @internal */
final class ModelKey
{
    /**
     * The (morph type, key) a model is stored and looked up under. A model
     * loaded without its key column has a null key: cast to '', every such
     * model would be one and the same party.
     *
     * @return array{0: string, 1: string}
     */
    public static function of(Model $model, string $what): array
    {
        $type = $model->getMorphClass();
        $key = (string) $model->getKey();
        if ($key === '') {
            throw new InvalidArgumentException("{$what} must be a saved model, loaded with its key column (its key is empty).");
        }
        Text::assertStorable($type, "{$what}'s morph type", 100);
        Text::assertStorable($key, "{$what}'s key", 64);

        return [$type, $key];
    }
}
