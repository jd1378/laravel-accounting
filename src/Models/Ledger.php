<?php

namespace Jd1378\Accounting\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;
use Jd1378\Accounting\Enums\PeriodStatus;
use Jd1378\Accounting\Exceptions\ImmutableRecord;
use Jd1378\Accounting\Exceptions\InvalidEntry;
use Jd1378\Accounting\Exceptions\LedgerNotFound;
use Jd1378\Accounting\Models\Concerns\UsesAccountingConnection;
use Jd1378\Accounting\Periods\CheckedCalendar;
use Jd1378\Accounting\Periods\PeriodCalendar;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Text;
use Jd1378\Accounting\Support\UtcDateTime;

/**
 * One set of books. The settings that give its rows their meaning are stored
 * on it (config only supplies the defaults for a new ledger), so two ledgers
 * can differ and a config change cannot split one ledger's history.
 *
 * @property string $id
 * @property string $name
 * @property string $base_currency the currency the books balance in (IAS 21 "functional currency")
 * @property string $timezone
 * @property CarbonImmutable $starts_on the books start: no entry is dated before it
 * @property class-string<PeriodCalendar> $calendar
 * @property int $fiscal_year_start_month
 * @property string|null $exchange_account code of the exchange account; null = entries cannot mix currencies
 */
class Ledger extends Model
{
    use HasUlids;
    use UsesAccountingConnection;

    private const SETTINGS = ['base_currency', 'timezone', 'starts_on', 'calendar', 'fiscal_year_start_month', 'exchange_account'];

    protected $table = 'accounting_ledgers';

    protected $guarded = ['id'];

    /** @var array<string, PeriodCalendar> */
    private static array $calendars = [];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date:Y-m-d',
            'fiscal_year_start_month' => 'integer',
            // datetimes(): whole seconds, as 1.0.0 stored them, in UTC since.
            'created_at' => UtcDateTime::class.':0',
            'updated_at' => UtcDateTime::class.':0',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Ledger $ledger) {
            if ($ledger->isDirty('name')) {
                Text::assertStorable((string) $ledger->name, 'A ledger name', 255);
                Text::assertNotBlank((string) $ledger->name, 'A ledger name');
            }
            if ($ledger->isDirty('exchange_account') && $ledger->exchange_account !== null) {
                Text::assertStorable((string) $ledger->exchange_account, 'An exchange account code', 32);
            }
            foreach (['owner_type' => ["A ledger owner's morph type", 100], 'owner_id' => ["A ledger owner's key", 64]] as $column => [$what, $max]) {
                if ($ledger->isDirty($column) && $ledger->{$column} !== null) {
                    Text::assertStorable((string) $ledger->{$column}, $what, $max);
                    Text::assertNotBlank((string) $ledger->{$column}, $what);
                }
            }
            if ($ledger->isDirty(['calendar', 'fiscal_year_start_month'])) {
                self::makeCalendar((string) $ledger->calendar, (int) $ledger->fiscal_year_start_month);
            }
            if ($ledger->isDirty(['calendar', 'starts_on'])) {
                $ledger->calendar()->key($ledger->starts_on); // refuses a start the calendar cannot name
            }
            if ($ledger->isDirty('timezone') && ! in_array($ledger->timezone, timezone_identifiers_list(), true)) {
                throw new InvalidArgumentException("Unknown timezone {$ledger->timezone}.");
            }
        });
        static::updating(function (Ledger $ledger) {
            if (! $ledger->isDirty(self::SETTINGS)) {
                return;
            }
            // The checks below must see an entry, period or transfer committed meanwhile.
            AccountingDb::assertReadCommitted("Changing a ledger's settings");
            // Postings share-lock the ledger: wait for one in flight, so its
            // rows are seen, and keep new ones out until this change commits.
            $ledger->lockedRow(exclusive: true);
            $ledger->assertSettingsChangeable();
        });
    }

    /**
     * Base currency and timezone give every stored amount and date its
     * meaning: fixed once an entry exists. The books start moves while no
     * period is hard-closed, never past an entry. Calendar and fiscal year
     * start are fixed once a period row (which stores their bounds) exists.
     * The exchange account is fixed once it holds a transfer.
     */
    private function assertSettingsChangeable(): void
    {
        if ($this->isDirty(['base_currency', 'timezone']) && $this->entries()->exists()) {
            throw new ImmutableRecord('A ledger with entries keeps its base currency and timezone.');
        }
        if ($this->isDirty('starts_on')) {
            if ($this->periods()->where('status', PeriodStatus::Closed->value)->exists()) {
                throw new ImmutableRecord('A ledger with a hard-closed period keeps its books start.');
            }
            if ($this->entries()->where('entry_date', '<', $this->starts_on->toDateString())->exists()) {
                throw new ImmutableRecord('The books start cannot move past an entry.');
            }
        }
        if ($this->isDirty(['calendar', 'fiscal_year_start_month']) && $this->periods()->exists()) {
            throw new ImmutableRecord('A ledger with periods keeps its calendar and fiscal year start.');
        }
        $old = $this->getOriginal('exchange_account');
        if ($this->isDirty('exchange_account') && $old !== null) {
            $account = $this->accounts()->where('code', $old)->first();
            if ($account?->isUsed()) {
                throw new ImmutableRecord("Exchange account {$old} has transfers; it stays the exchange account.");
            }
        }
        $new = $this->exchange_account;
        if ($this->isDirty('exchange_account') && $new !== null && $this->accounts()->where('code', $new)->first()?->isUsed()) {
            // Its ordinary rows would read as direct writes to the exchange account.
            throw new ImmutableRecord("Account {$new} has transfers; only an unused account becomes the exchange account.");
        }
    }

    /** A settings change runs in a transaction, so the updating hook's lock is held through the write. */
    public function save(array $options = []): bool
    {
        if ($this->exists && $this->isDirty(self::SETTINGS)) {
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

    /** The ledger's period calendar. */
    public function calendar(): PeriodCalendar
    {
        return self::makeCalendar((string) $this->calendar, (int) $this->fiscal_year_start_month);
    }

    public function baseCurrency(): Currency
    {
        return Currency::query()->findOrFail($this->base_currency);
    }

    public function account(string $code): Account
    {
        Text::assertStorable($code, 'An account code');

        return $this->accounts()->where('code', $code)->first()
            ?? throw new InvalidEntry("Unknown account {$code} in ledger {$this->getKey()}.");
    }

    /** This ledger's current row, locked until the transaction ends: shared by postings, exclusive for closes. @internal */
    public function lockedRow(bool $exclusive = false): self
    {
        return self::query()->whereKey($this->getKey())->lock($exclusive)->first()
            ?? throw new LedgerNotFound("Ledger {$this->getKey()} does not exist; it may have been purged.");
    }

    /** A calendar class takes the fiscal year start as its constructor's $fiscalYearStartMonth. */
    private static function makeCalendar(string $class, int $startMonth): PeriodCalendar
    {
        if ($startMonth < 1 || $startMonth > 12) {
            throw new InvalidArgumentException("A fiscal year starts in month 1 to 12 (got {$startMonth}).");
        }
        if (! is_subclass_of($class, PeriodCalendar::class)) {
            throw new InvalidArgumentException("Calendar {$class} does not implement ".PeriodCalendar::class.'.');
        }

        return self::$calendars["{$class}|{$startMonth}"] ??= new CheckedCalendar(app()->make($class, ['fiscalYearStartMonth' => $startMonth]));
    }
}
