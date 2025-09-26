<?php

namespace UserDiscounts\Events;

use Illuminate\Foundation\Events\Dispatchable;

class DiscountApplied
{
    use Dispatchable;

    public function __construct(
        public int $userId,
        public int $originalAmount,
        public int $discountedAmount,
        public array $applied
    ) {}
}