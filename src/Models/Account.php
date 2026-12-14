<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;

/**
 * @property string $id
 * @property string $ledger_id
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property string|null $parent_id
 * @property bool $is_postable
 * @property bool $requires_party
 * @property \Carbon\CarbonImmutable|null $archived_at
 */
class Account extends Model
{
    use HasUlids;
    use UsesAccountingConnection;

    protected $table = 'accounting_accounts';

    protected $guarded = ['id'];

    protected $attributes = [
        'is_postable' => true,
        'requires_party' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'is_postable' => 'boolean',
            'requires_party' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Account $account) {
            if ($account->isDirty(['ledger_id', 'code', 'type'])) {
                throw new ImmutableRecord("Account {$account->getOriginal('code')}: ledger, code and type never change; open a new account.");
            }
            if ($account->isDirty(['is_postable', 'requires_party']) && $account->lines()->exists()) {
                throw new ImmutableRecord("Account {$account->code} has lines; its posting rules are fixed.");
            }
        });
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(Line::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
