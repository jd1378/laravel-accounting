<?php

namespace Jd1378\Accounting\Exceptions;

/**
 * An ordinary posting would take a never_negative balance below zero. The
 * figure is the lowest running balance from the posting's date on (natural
 * units, with the posting): what is available to withdraw on that date is
 * the posting's amount plus $lowest, not balance(), which counts
 * future-dated rows too.
 */
class InsufficientBalance extends AccountingException
{
    public function __construct(
        string $message,
        public readonly string $accountCode = '',
        public readonly string $currency = '',
        public readonly ?string $partyType = null,
        public readonly ?string $partyId = null,
        public readonly int $lowest = 0,
        public readonly string $date = '',
    ) {
        parent::__construct($message);
    }
}
