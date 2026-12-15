<?php

namespace Jd1378\Accounting\Exceptions;

use RuntimeException;

/**
 * Base class of every refusal of an entry or operation. Malformed arguments
 * (InvalidArgumentException), configuration errors such as the wrong
 * isolation level (LogicException) and sums past 64 bits on read
 * (OverflowException) are not refusals and do not extend it.
 */
class AccountingException extends RuntimeException
{
}
