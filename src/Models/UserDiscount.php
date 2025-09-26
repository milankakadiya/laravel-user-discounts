<?php

namespace UserDiscounts\Models;

use Illuminate\Database\Eloquent\Model;

class UserDiscount extends Model
{
    protected $table = 'user_discounts';
    protected $guarded = [];
    public $timestamps = false;
}