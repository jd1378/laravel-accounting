<?php

namespace Jd1378\Accounting\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A recorded time stored as UTC wall time in a column without a timezone,
 * on every driver (the PostgreSQL triggers stamp these columns in UTC too).
 * Read back as that instant in the application's timezone, whatever
 * app.timezone is.
 *
 * @internal
 *
 * @implements CastsAttributes<CarbonImmutable, DateTimeInterface|string>
 */
final class UtcDateTime implements CastsAttributes
{
    /** @param  string  $precision  the column's fractional digits: '0' (Eloquent's own timestamps) or '6' */
    public function __construct(private readonly string $precision = '6')
    {
    }

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->setTimezone(date_default_timezone_get());
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        // A string comes from Eloquent's own timestamp handling, formatted in
        // the application's timezone.
        $time = $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value);

        // Cut to the column: PostgreSQL would round, SQLite would keep the digits.
        return $time->utc()->format($this->precision === '0' ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u');
    }

    /** Now, as these columns store it (microseconds, like the PostgreSQL triggers' clock). */
    public static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
