<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Jd1378\Accounting\Enums\AccountType;
use InvalidArgumentException;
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
 * @property string|null $fixed_currency only lines in this currency
 * @property bool $revaluable re-measured by revalue()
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
        'revaluable' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'is_postable' => 'boolean',
            'requires_party' => 'boolean',
            'revaluable' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Account $account) {
            if ($account->parent_id !== null && ($account->isDirty('parent_id') || ! $account->exists)) {
                $account->assertValidParent();
            }
        });

        static::updating(function (Account $account) {
            if ($account->isDirty(['ledger_id', 'code', 'type'])) {
                throw new ImmutableRecord("Account {$account->getOriginal('code')}: ledger, code and type never change; open a new account.");
            }
            if ($account->isDirty(['is_postable', 'requires_party', 'fixed_currency']) && $account->lines()->exists()) {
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

    /** The parent is a group account of the same ledger and type, and not a descendant. */
    private function assertValidParent(): void
    {
        $parent = self::query()->find($this->parent_id);
        if ($parent === null || $parent->ledger_id !== $this->ledger_id) {
            throw new InvalidArgumentException('An account\'s parent must be an account of the same ledger.');
        }
        if ($parent->is_postable) {
            throw new InvalidArgumentException("Parent {$parent->code} must be a group account (is_postable = false).");
        }
        if ($parent->type !== $this->type) {
            throw new InvalidArgumentException("Parent {$parent->code} is {$parent->type->value}; a child must have the same type.");
        }
        for ($seen = 0, $node = $parent; $node !== null; $node = $node->parent_id ? self::query()->find($node->parent_id) : null) {
            if (($this->exists && $node->getKey() === $this->getKey()) || ++$seen > 64) {
                throw new InvalidArgumentException('Account parents may not form a cycle.');
            }
        }
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
