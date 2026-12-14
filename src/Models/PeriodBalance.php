<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Jd1378\Accounting\Models\Concerns\AppendOnly;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property string $period_id
 * @property string $account_id
 * @property string $currency
 * @property string $party_key '' or "type:id"
 * @property int $net_amount net in `currency`
 * @property int $base_debit base-currency debit turnover
 * @property int $base_credit base-currency credit turnover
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
            'net_amount' => 'integer',
            'base_debit' => 'integer',
            'base_credit' => 'integer',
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
