<?php

namespace Jd1378\Accounting\Exceptions;

/** The ledger's row is gone: it was purged, possibly while this call waited for its lock. */
class LedgerNotFound extends AccountingException
{
}
