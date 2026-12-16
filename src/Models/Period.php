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

    /** The package writes created_at, in UTC; as an Eloquent timestamp, toArray() would read it in the application's timezone. */
    public $timestamps = false;

    protected $table = 'accounting_periods';

    /** Open to assignment, so a write reaches the hooks below and is refused there. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date:Y-m-d',
            'ends_before' => 'immutable_date:Y-m-d',
            'status' => PeriodStatus::class,
            'soft_closed_at' => UtcDateTime::class,
            'reopened_at' => UtcDateTime::class,
            'closed_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'entry_count' => 'integer',
        ];
    }

    /**
     * Only PeriodManager writes period rows (through the query builder, under
     * the ledger lock and the close rules). An Eloquent write would skip
     * those rules where no trigger backs them (SQLite, MySQL).
     */
    protected static function booted(): void
    {
        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::$event(function (Period $period): never {
                throw new ImmutableRecord("Period {$period->key} is written by the package only: use Accounting's period methods.");
            });
        }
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

    public function softClosedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function reopenedBy(): MorphTo
    {
        return $this->morphTo();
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
