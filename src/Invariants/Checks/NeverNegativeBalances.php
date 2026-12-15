<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Enums\AccountType;
use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Severity;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * Lists every never_negative balance (per currency and party) that is below
 * zero today, in the ledger's timezone, or on any later date with rows (a
 * future-dated deposit does not hide a shortfall). Ordinary postings cannot
 * cause one; a reversal can (e.g. a deposit reversed after the user spent
 * it), and this is where it shows up: who owes what, to be settled by a
 * human. A balance that was negative only in the past and is settled now is
 * not listed. Filtered in the database, so a ledger with many parties is
 * never loaded whole.
 */
final class NeverNegativeBalances implements Invariant
{
    public function name(): string
    {
        return 'never_negative_balances';
    }

    public function check(Ledger $ledger): iterable
    {
        $db = AccountingDb::connection();
        $today = $ledger->today()->toDateString();

        // Natural units (up = positive), with every row up to today in today's bucket.
        $debitNormal = array_values(array_map(fn (AccountType $t) => $t->value, array_filter(AccountType::cases(), fn (AccountType $t) => $t->isDebitNormal())));
        $rows = $db->table('accounting_transfer_sides as s')
            ->join('accounting_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.ledger_id', $ledger->getKey())
            ->where('a.ledger_id', $ledger->getKey())
            ->where('a.never_negative', true)
            ->selectRaw('s.account_id, a.code, s.currency, s.party_type, s.party_id, '
                .'case when s.entry_date < ? then ? else s.entry_date end as d, '
                .'s.amount * (case when a.type in ('.implode(', ', array_fill(0, count($debitNormal), '?')).') then 1 else -1 end) * (case when a.contra then -1 else 1 end) as units',
                [$today, $today, ...$debitNormal]);
        $running = $db->query()->fromSub($rows, 'r')
            ->groupBy('account_id', 'code', 'currency', 'party_type', 'party_id', 'd')
            ->selectRaw('account_id, code, currency, party_type, party_id, '
                .'sum(sum(units)) over (partition by account_id, currency, party_type, party_id order by d) as balance');
        $negative = $db->query()->fromSub($running, 'b')
            ->groupBy('account_id', 'code', 'currency', 'party_type', 'party_id')
            ->havingRaw('min(balance) < 0')
            ->selectRaw('code, currency, party_type, party_id, min(balance) as lowest')
            ->orderBy('code')->orderBy('currency')->orderBy('party_type')->orderBy('party_id')
            ->limit(Breach::LIST_LIMIT + 1)
            ->get();

        foreach ($negative->take(Breach::LIST_LIMIT) as $r) {
            $lowest = Ints::fromDb($r->lowest);
            $who = $r->party_id === null ? '' : " for {$r->party_type}:{$r->party_id}";
            yield new Breach($this->name(), $ledger->getKey(), "account {$r->code}{$who} is at {$lowest} {$r->currency}", [
                'account' => $r->code, 'currency' => $r->currency, 'party_type' => $r->party_type,
                'party_id' => $r->party_id, 'balance' => $lowest,
            ], Severity::Attention);
        }
        if ($negative->count() > Breach::LIST_LIMIT) {
            yield Breach::truncated($this->name(), $ledger->getKey(), 'negative never_negative balances', Severity::Attention);
        }
    }
}
