<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Jd1378\Accounting\Models\Concerns\AppendOnly;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property int $id
 * @property string $entry_id
 * @property string $ledger_id
 * @property \Carbon\CarbonImmutable $entry_date
 * @property int $line_no
 * @property string $account_id
 * @property string $currency
 * @property int $amount signed minor units of `currency`: debit > 0, credit < 0
 * @property int $base_amount signed: this line's effect in the ledger's base currency
 *                              (worth of `amount` when posted, or an adjustment when amount is 0)
 */
class Line extends Model
{
    use AppendOnly;
    use UsesAccountingConnection;

    public $timestamps = false;

    protected $table = 'accounting_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date',
            'line_no' => 'integer',
            'amount' => 'integer',
            'base_amount' => 'integer',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    /** Base-currency debit (0 for a credit line). */
    public function baseDebit(): int
    {
        return max($this->base_amount, 0);
    }

    /** Base-currency credit (0 for a debit line). */
    public function baseCredit(): int
    {
        return max(-$this->base_amount, 0);
    }
}
