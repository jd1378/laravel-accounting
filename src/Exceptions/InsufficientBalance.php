<?php

namespace Jd1378\Accounting\Exceptions;

/** An ordinary posting would take a never_negative balance below zero. */
class InsufficientBalance extends AccountingException
{
}
