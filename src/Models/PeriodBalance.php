<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Jd1378\Accounting\Models\Concerns\AppendOnly;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property string $period_id
 * @property string $account_id
 * @property int $debit_total
 * @property int $credit_total
 * @property string $currency
 * @property int $fx_net
 */
class PeriodBalance extends Model
{
    use AppendOnly;
    use UsesAccountingConnection;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'accounting_period_balances';

    protected $primaryKey = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'debit_total' => 'integer',
            'credit_total' => 'integer',
            'fx_net' => 'integer',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
