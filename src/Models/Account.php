<?php

namespace Jd1378\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Enums\PartyRule;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Exceptions\LedgerNotFound;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;
use Jd1378\Accounting\Posting\Poster;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Text;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * @property string $id
 * @property string $ledger_id
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property string|null $parent_id
 * @property bool $is_postable
 * @property bool $contra increases on the opposite side of its type
 * @property PartyRule $parties
 * @property string|null $fixed_currency only rows in this currency
 * @property bool $revaluable re-measured by revalue()
 * @property bool $never_negative ordinary postings may not take it below zero
 * @property \Carbon\CarbonImmutable|null $archived_at
 */
class Account extends Model
{
    use HasUlids;
    use UsesAccountingConnection;

    protected $table = 'accounting_accounts';

    protected $guarded = ['id'];

    private const RULES = ['is_postable', 'parties', 'fixed_currency', 'contra', 'never_negative'];

    protected $attributes = [
        'is_postable' => true,
        'contra' => false,
        'parties' => 'none',
        'revaluable' => false,
        'never_negative' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'is_postable' => 'boolean',
            'contra' => 'boolean',
            'parties' => PartyRule::class,
            'revaluable' => 'boolean',
            'never_negative' => 'boolean',
            'archived_at' => UtcDateTime::class,
            'meta' => 'array',
            // datetimes(): whole seconds, as 1.0.0 stored them, in UTC since.
            'created_at' => UtcDateTime::class.':0',
            'updated_at' => UtcDateTime::class.':0',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Account $account) {
            foreach (['code' => 32, 'name' => 255] as $column => $max) {
                if ($account->isDirty($column)) {
                    Text::assertStorable((string) $account->{$column}, "An account {$column}", $max);
                    Text::assertNotBlank((string) $account->{$column}, "An account {$column}");
                }
            }
            if ($account->parent_id !== null && ($account->isDirty('parent_id') || ! $account->exists)) {
                $account->assertValidParent();
            }
            if ($account->revaluable && ! in_array($account->type, [AccountType::Asset, AccountType::Liability], true)) {
                // Re-measuring revenue, expenses or equity would bring a closed year's result back.
                throw new InvalidArgumentException("Account {$account->code}: only asset and liability accounts are revaluable.");
            }
        });

        static::updating(function (Account $account) {
            if ($account->isDirty(['ledger_id', 'code', 'type'])) {
                throw new ImmutableRecord("Account {$account->getOriginal('code')}: ledger, code and type never change; open a new account.");
            }
            $rules = $account->isDirty(self::RULES);
            if ($rules) {
                // isUsed() and children() must see a first posting or child committed meanwhile.
                AccountingDb::assertReadCommitted("Changing account {$account->code}'s posting rules");
                // Postings share-lock their accounts: wait for one in flight, so
                // its transfers are seen, and keep new ones out until this commits.
                static::query()->whereKey($account->getKey())->lockForUpdate()->first()
                    ?? throw new LedgerNotFound("Account {$account->code} does not exist; its ledger may have been purged.");
            }
            // Turning never_negative on only guards postings from now on.
            $enabling = $account->isDirty('never_negative') && $account->never_negative;
            if ($enabling && $account->ledger()->where('exchange_account', $account->code)->exists()) {
                // The exchange account goes both ways; a frozen flag there would stop every exchange for good.
                throw new ImmutableRecord("Account {$account->code} is its ledger's exchange account, which is never never_negative.");
            }
            if ($enabling && $account->holdsRetainedEarnings()) {
                // A loss takes it below zero, so the year-end close refuses such
                // an account: with the flag frozen, its years could never close again.
                throw new ImmutableRecord("Account {$account->code} takes the year-end close, which a loss brings below zero; it is never never_negative.");
            }
            if ($rules && ($account->isDirty(array_diff(self::RULES, ['never_negative'])) || ! $enabling) && $account->isUsed()) {
                throw new ImmutableRecord("Account {$account->code} has transfers; its posting rules are fixed (only never_negative can still be turned on).");
            }
            if ($account->isDirty('is_postable') && $account->is_postable && $account->children()->exists()) {
                throw new ImmutableRecord("Account {$account->code} has child accounts; a parent stays a group account.");
            }
        });

        // An id names one account for good; purgeLedger() erases whole ledgers.
        static::deleting(function (Account $account) {
            throw new ImmutableRecord("Account {$account->code} is never deleted; archive it instead (archived_at).");
        });
    }

    /** A rule or parent change runs in a transaction, so the hooks' locks are held through the write. */
    public function save(array $options = []): bool
    {
        if (($this->exists && $this->isDirty(self::RULES)) || ($this->parent_id !== null && $this->isDirty('parent_id'))) {
            return AccountingDb::connection()->transaction(fn () => parent::save($options));
        }

        return parent::save($options);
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

    /** Whether a fiscal year was closed into this account. */
    private function holdsRetainedEarnings(): bool
    {
        return Entry::query()->where('ledger_id', $this->ledger_id)->where('source_type', Poster::FISCAL_YEAR_SOURCE)->get(['id', 'meta'])
            ->contains(fn (Entry $e) => ($e->meta['retained_earnings'] ?? null) === $this->code);
    }

    /** Whether any transfer touches this account. */
    public function isUsed(): bool
    {
        return Transfer::query()
            ->where(fn ($q) => $q->where('debit_account_id', $this->getKey())->orWhere('credit_account_id', $this->getKey()))
            ->exists();
    }

    /** True when "increase" posts a debit to this account. */
    public function increasesOnDebit(): bool
    {
        return $this->type->increasesOnDebit($this->contra);
    }

    /** A debit-positive signed sum as this account's natural balance. */
    public function natural(int $signedSum): int
    {
        return $this->type->naturalBalance($signedSum, $this->contra);
    }

    /**
     * The parent is a group account of the same ledger and type, not a
     * descendant, and the tree stays at most 64 deep. Ancestors are
     * share-locked (as the PostgreSQL guard does): a concurrent move or
     * postable flip of one waits for this change, or this one for it.
     */
    private function assertValidParent(): void
    {
        $parent = self::query()->sharedLock()->find($this->parent_id);
        if ($parent === null || $parent->ledger_id !== $this->ledger_id) {
            throw new InvalidArgumentException('An account\'s parent must be an account of the same ledger.');
        }
        if ($parent->is_postable) {
            throw new InvalidArgumentException("Parent {$parent->code} must be a group account (is_postable = false).");
        }
        if ($parent->type !== $this->type) {
            throw new InvalidArgumentException("Parent {$parent->code} is {$parent->type->value}; a child must have the same type.");
        }
        for ($seen = 0, $node = $parent; $node !== null; $node = $node->parent_id ? self::query()->sharedLock()->find($node->parent_id) : null) {
            if ($this->exists && $node->getKey() === $this->getKey()) {
                throw new InvalidArgumentException('Account parents may not form a cycle.');
            }
            if (++$seen > 64) {
                throw new InvalidArgumentException('Account parents nest at most 64 levels deep.');
            }
        }
        // A moved account brings its subtree along: its deepest descendant counts too.
        for ($level = $this->exists ? [$this->getKey()] : []; $level !== []; $seen++) {
            $level = self::query()->whereIn('parent_id', $level)->pluck('id')->all();
            if ($level !== [] && $seen + 1 > 64) {
                throw new InvalidArgumentException('Account parents nest at most 64 levels deep.');
            }
        }
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
