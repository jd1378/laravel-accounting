<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property string $code
 * @property int $decimals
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
        return ['decimals' => 'integer'];
    }

    /** Every writer gets these checks; the database has them as CHECKs on PostgreSQL only. */
    public static function assertDefinable(string $code, mixed $decimals): void
    {
        if (! preg_match('/\A[A-Z0-9]{2,10}\z/', $code)) {
            throw new InvalidArgumentException("Currency code must be 2-10 upper-case letters or digits (got {$code}).");
        }
        if (filter_var($decimals, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 8]]) === false) {
            throw new InvalidArgumentException('Currency decimals must be 0..8: 64-bit amounts must still hold billions of units.');
        }
    }

    protected static function booted(): void
    {
        static::creating(fn (Currency $c) => self::assertDefinable((string) ($c->getAttributes()['code'] ?? ''), $c->getAttributes()['decimals'] ?? null));
        static::updating(function (Currency $c) {
            if ($c->isDirty(['code', 'decimals'])) {
                throw new ImmutableRecord("Currency {$c->getOriginal('code')}: code and decimals never change.");
            }
        });
        static::deleted(fn (Currency $c) => app(\Jd1378\Accounting\Currencies\CurrencyBook::class)->forget($c->code));
    }
}
