<?php

namespace Jd1378\Accounting\Invariants\Checks;

use Jd1378\Accounting\Invariants\Breach;
use Jd1378\Accounting\Invariants\Invariant;
use Jd1378\Accounting\Models\Account;
use Jd1378\Accounting\Models\Ledger;
use Jd1378\Accounting\Support\AccountingDb;
use Jd1378\Accounting\Support\Ints;

/**
 * Lists every never_negative balance (per currency and party) that is below
 * zero. Ordinary postings cannot cause one; a reversal can (e.g. a deposit
 * reversed after the user spent it), and this is where it shows up: who
 * owes what, to be settled by a human.
 */
final class NeverNegativeBalances implements Invariant
{
    public function name(): string
    {
        return 'never_negative_balances';
    }

    public function check(Ledger $ledger): iterable
    {
        $accounts = Account::query()->where('ledger_id', $ledger->getKey())->where('never_negative', true)->get()->keyBy('id');
        if ($accounts->isEmpty()) {
            return;
        }

        $rows = AccountingDb::connection()->table('accounting_transfer_sides')
            ->whereIn('account_id', $accounts->keys()->all())
            ->groupBy('account_id', 'currency', 'party_type', 'party_id')
            ->selectRaw('account_id, currency, party_type, party_id, sum(amount) as amount')
            ->get();

        foreach ($rows as $r) {
            $account = $accounts[$r->account_id];
            $balance = $account->natural(Ints::fromDb($r->amount));
            if ($balance < 0) {
                $who = $r->party_id === null ? '' : " for {$r->party_type}:{$r->party_id}";
                yield new Breach($this->name(), $ledger->getKey(), "account {$account->code}{$who} is at {$balance} {$r->currency}", [
                    'account' => $account->code, 'currency' => $r->currency, 'party_type' => $r->party_type,
                    'party_id' => $r->party_id, 'balance' => $balance,
                ]);
            }
        }
    }
}
