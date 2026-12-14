<?php

namespace Jd1378\Accounting\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $table = 'test_invoices';

    protected $guarded = [];

    public $timestamps = false;
}
