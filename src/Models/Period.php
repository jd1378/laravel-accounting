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
use Jd1378\Accounting\Support\AccountingDb;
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

    private const IDENTITY = ['ledger_id', 'key', 'fiscal_year', 'starts_on', 'ends_before'];

    protected static function booted(): void
    {
        // Checked against the stored row, locked: this model may have been
        // loaded before another process closed the period.
        static::updating(function (Period $period) {
            $live = $period->live();
            if ($live->status === PeriodStatus::Closed) {
                throw new ImmutableRecord("Period {$live->key} is closed and final.");
            }
            // Periods tile time: moved bounds would put a closed month's dates in an open period.
            if ($period->isDirty(self::IDENTITY)) {
                throw new ImmutableRecord("Period {$live->key}: its ledger, key, fiscal year and bounds never change.");
            }
        });
        static::deleting(function (Period $period) {
            // Only an open period may go (it holds nothing a close relied on),
            // and not one whose soft close and reopen are on record.
            $live = $period->live();
            if ($live->status !== PeriodStatus::Open) {
                throw new ImmutableRecord("Period {$live->key} is {$live->status->value}; only an open period can be deleted.");
            }
            if ($live->soft_closed_at !== null || $live->reopened_at !== null) {
                throw new ImmutableRecord("Period {$live->key} was soft-closed and reopened; it keeps that record and cannot be deleted.");
            }
        });
    }

    /** In a transaction, so the hooks' row lock is held through the write. */
    public function save(array $options = []): bool
    {
        return $this->exists ? AccountingDb::connection()->transaction(fn () => parent::save($options)) : parent::save($options);
    }

    public function delete(): ?bool
    {
        return AccountingDb::connection()->transaction(fn () => parent::delete());
    }

    private function live(): self
    {
        return static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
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
