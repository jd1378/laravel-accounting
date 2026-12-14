<?php

namespace Jd1378\Accounting\Enums;

enum PeriodStatus: string
{
    case Open = 'open';
    /** Operational postings refused; adjustments allowed; can reopen. */
    case SoftClosed = 'soft_closed';
    /** Final. */
    case Closed = 'closed';
}
