<?php

namespace Jd1378\Accounting\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;
use Jd1378\Accounting\Support\AccountingDb;

/**
 * @property string $id
 * @property string $name
 * @property string $base_currency the currency the books balance in (IAS 21 "functional currency")
 * @property string $timezone
 * @property CarbonImmutable $starts_on the books start: no entry is dated before it
 */
class Ledger extends Model
{
    use HasUlids;
    use UsesAccountingConnection;

    protected $table = 'accounting_ledgers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
        ];
    }

    protected static function booted(): void
    {
        // Currency and timezone give every stored amount and date its meaning;
        // moving the books start would strand history. Fixed once posted to.
        static::updating(function (Ledger $ledger) {
            if (! $ledger->isDirty(['base_currency', 'timezone', 'starts_on'])) {
                return;
            }
            // entries() must see a first entry committed meanwhile.
            AccountingDb::assertReadCommitted("Changing a ledger's base currency, timezone or start date");
            // Postings share-lock the ledger: wait for one in flight, so its
            // entry is seen, and keep new ones out until this change commits.
            static::query()->whereKey($ledger->getKey())->lockForUpdate()->first();
            if ($ledger->entries()->exists()) {
                throw new ImmutableRecord('A ledger with entries keeps its base currency, timezone and start date.');
            }
        });
    }

    /** An identity change runs in a transaction, so the updating hook's lock is held through the write. */
    public function save(array $options = []): bool
    {
        if ($this->exists && $this->isDirty(['base_currency', 'timezone', 'starts_on'])) {
            return AccountingDb::connection()->transaction(fn () => parent::save($options));
        }

        return parent::save($options);
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(Period::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    /** Today in the ledger's own timezone: the default accounting date. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfDay();
    }

    public function baseCurrency(): Currency
    {
        return Currency::query()->findOrFail($this->base_currency);
    }

    public function account(string $code): Account
    {
        return $this->accounts()->where('code', $code)->firstOrFail();
    }
}
