<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * @property string $id
 * @property string $ledger_id
 * @property string $key
 * @property string $fiscal_year
 * @property \Carbon\CarbonImmutable $starts_on inclusive
 * @property \Carbon\CarbonImmutable $ends_before exclusive: the next period's first day
 * @property PeriodStatus $status
 * @property int|null $entry_count
 * @property string|null $checksum
 */
class Period extends Model
{
    use HasUlids;
    use UsesAccountingConnection;

    public const UPDATED_AT = null;

    protected $table = 'accounting_periods';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_before' => 'immutable_date',
            'status' => PeriodStatus::class,
            'soft_closed_at' => UtcDateTime::class,
            'reopened_at' => UtcDateTime::class,
            'closed_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'entry_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Period $period) {
            if ($period->getOriginal('status') === PeriodStatus::Closed) {
                throw new ImmutableRecord("Period {$period->key} is closed and final.");
            }
        });
        static::deleting(function (Period $period) {
            // Only an open period may go (it holds nothing a close relied on),
            // and not one whose soft close and reopen are on record.
            if ($period->getOriginal('status') !== PeriodStatus::Open) {
                throw new ImmutableRecord("Period {$period->key} is {$period->getOriginal('status')->value}; only an open period can be deleted.");
            }
            if ($period->getOriginal('soft_closed_at') !== null || $period->getOriginal('reopened_at') !== null) {
                throw new ImmutableRecord("Period {$period->key} was soft-closed and reopened; it keeps that record and cannot be deleted.");
            }
        });
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(PeriodBalance::class);
    }

    public function closedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isClosed(): bool
    {
        return $this->status === PeriodStatus::Closed;
    }

    public function isSoftClosed(): bool
    {
        return $this->status === PeriodStatus::SoftClosed;
    }
}
