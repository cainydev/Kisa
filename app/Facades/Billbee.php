<?php

namespace App\Facades;

use BillbeeDe\BillbeeAPI\Billbee as BillbeeClient;
use Illuminate\Support\Facades\Facade;

class Billbee extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BillbeeClient::class;
    }
}
