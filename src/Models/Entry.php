<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Jd1378\Accounting\Models\Concerns\AppendOnly;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * Write through Accounting::post(), never directly.
 *
 * @property string $id
 * @property string $ledger_id
 * @property string $period_id
 * @property string|null $number
 * @property \Carbon\CarbonImmutable $entry_date
 * @property string $description
 * @property string $source_type
 * @property string $source_id
 * @property string $purpose with the source, the idempotency key ('issue', 'payment'...)
 * @property string $fingerprint
 * @property int $transfer_count
 * @property bool $is_reversal
 * @property string|null $reverses_entry_id
 */
class Entry extends Model
{
    use AppendOnly;
    use HasUlids;
    use UsesAccountingConnection;

    public const UPDATED_AT = null;

    protected $table = 'accounting_entries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date',
            'created_at' => UtcDateTime::class,
            'transfer_count' => 'integer',
            'is_reversal' => 'boolean',
            'reversed_is_reversal' => 'boolean',
            'is_adjustment' => 'boolean',
            'meta' => 'array',
        ];
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(Transfer::class)->orderBy('seq');
    }

    /** The entry this one reverses (null for an original). */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** The entry that reverses this one, if any. */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    public function isReversal(): bool
    {
        return $this->reverses_entry_id !== null;
    }
}
