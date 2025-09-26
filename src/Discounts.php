<?php

namespace UserDiscounts;

use Illuminate\Support\Facades\Facade;

class Discounts extends Facade
{
    protected static function getFacadeAccessor()
    {
        return DiscountManager::class;
    }
}