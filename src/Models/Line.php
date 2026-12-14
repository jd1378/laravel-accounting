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
 * @property int $amount signed functional minor units: debit > 0, credit < 0
 * @property string $currency
 * @property int $amount_fx signed minor units of `currency`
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
            'amount_fx' => 'integer',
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

    public function debit(): int
    {
        return max($this->amount, 0);
    }

    public function credit(): int
    {
        return max(-$this->amount, 0);
    }
}
