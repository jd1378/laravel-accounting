<?php

namespace Jd1378\Accounting\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/** @internal */
final class AccountingDb
{
    public static function connection(): ConnectionInterface
    {
        return DB::connection(config('accounting.connection'));
    }
}
