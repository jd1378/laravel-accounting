<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property string $code
 * @property int $scale
 * @property string|null $name
 */
class Currency extends Model
{
    use UsesAccountingConnection;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'accounting_currencies';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['scale' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (Currency $c) {
            if ($c->isDirty(['code', 'scale'])) {
                throw new ImmutableRecord("Currency {$c->getOriginal('code')}: code and scale never change.");
            }
        });
    }
}
