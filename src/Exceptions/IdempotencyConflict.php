<?php

namespace Jd1378\Accounting\Exceptions;

/**
 * The same (source, role) was posted before with different lines. That is not
 * a retry but a bug in the caller, so it is refused rather than answered with
 * the old entry as if it had been written.
 */
class IdempotencyConflict extends AccountingException
{
}
