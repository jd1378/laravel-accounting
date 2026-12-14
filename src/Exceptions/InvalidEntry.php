<?php

namespace Jd1378\Accounting\Exceptions;

/** The draft breaks a posting rule (unbalanced, unknown account, bad amount...). */
class InvalidEntry extends AccountingException
{
}
