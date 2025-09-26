<?php

namespace UserDiscounts\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountAudit extends Model
{
    protected $table = 'discount_audits';
    protected $guarded = [];

    protected $casts = [
        'applied' => 'array',
    ];
}