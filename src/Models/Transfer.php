<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Jd1378\Accounting\Enums\TransferKind;
use Jd1378\Accounting\Models\Concerns\AppendOnly;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * One stored, balanced transfer: `amount` of `currency` (and `base_amount`
 * of the base currency) on the debit side of one account and the credit
 * side of another. Written only by the package; you write lines. Which
 * debit is paired with which credit carries no meaning: read an entry's
 * lines through accounting_transfer_sides, summed per account, party and
 * currency, never a transfer's two accounts as "from" and "to".
 *
 * @property int $id
 * @property string $entry_id
 * @property string $ledger_id
 * @property \Carbon\CarbonImmutable $entry_date
 * @property int $seq
 * @property string $debit_account_id
 * @property string|null $debit_party_type
 * @property string|null $debit_party_id
 * @property string $credit_account_id
 * @property string|null $credit_party_type
 * @property string|null $credit_party_id
 * @property string $currency
 * @property string $base_currency
 * @property int $amount >= 0, minor units of `currency`
 * @property int $base_amount >= 0, the row's effect in the base currency
 * @property TransferKind $kind
 * @property string|null $debit_memo
 * @property string|null $credit_memo
 */
class Transfer extends Model
{
    use AppendOnly;
    use UsesAccountingConnection;

    public $timestamps = false;

    protected $table = 'accounting_transfers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date:Y-m-d',
            'seq' => 'integer',
            'amount' => 'integer',
            'base_amount' => 'integer',
            'kind' => TransferKind::class,
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    public function debitAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'debit_account_id');
    }

    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'credit_account_id');
    }
}
