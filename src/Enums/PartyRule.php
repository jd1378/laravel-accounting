<?php

namespace Jd1378\Accounting\Enums;

/**
 * Whether rows on an account name a party: the customer, user or supplier a
 * row belongs to. "User USDT balances" is one account; the party says which
 * user's share a row is.
 */
enum PartyRule: string
{
    /** A party is refused (most accounts): a stray party is a mistake. */
    case None = 'none';
    /** A party may be given, e.g. revenue you want to report per customer. */
    case Optional = 'optional';
    /** Every row needs a party: receivables, payables, user balances. */
    case Required = 'required';
}
