<?php

namespace Jd1378\Accounting\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $table = 'test_customers';

    protected $guarded = [];

    public $timestamps = false;
}
