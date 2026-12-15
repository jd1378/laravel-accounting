<?php

namespace Jd1378\Accounting\Exceptions;

/**
 * The same (source, purpose) was posted before with different lines (as
 * written: direction, account, currency, amounts, party, exchange results,
 * adjusting flag; not the date, texts, meta or actor). That is not a retry but
 * a bug in the caller, so it is refused rather than answered with the old
 * entry as if it had been written.
 */
class IdempotencyConflict extends AccountingException
{
}
