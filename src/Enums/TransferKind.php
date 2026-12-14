<?php

namespace Jd1378\Accounting\Enums;

/** Why a transfer row exists. Only `Normal` comes from lines you write. */
enum TransferKind: string
{
    case Normal = 'normal';
    /** Generated: nets a currency exchange through the exchange account. */
    case Exchange = 'exchange';
    /** Generated: conversion rounding absorbed by the exchange account. */
    case Rounding = 'rounding';
    /** From exchangeGain() / exchangeLoss(). */
    case ExchangeResult = 'exchange_result';
    case Revaluation = 'revaluation';
    /** The year-end close. */
    case Closing = 'closing';
}
