# User Discounts (Laravel Package)

Reusable Laravel package for user-level discounts with **deterministic stacking**, **usage caps**, **audits**, and **concurrency safety**. Fully covered by an automated unit test using Orchestra Testbench.

## Features
- Installable via Composer (PSR-4, versioned).
- Migrations: `discounts`, `user_discounts`, `discount_audits`.
- API: `assign`, `revoke`, `eligibleFor`, `apply`.
- Config: stacking order, max percentage cap, rounding mode.
- Events: `DiscountAssigned`, `DiscountRevoked`, `DiscountApplied`.
- Ignores expired/inactive discounts, enforces per-user usage caps.
- Deterministic, idempotent application via `idempotency_key` and DB locking.
- Concurrency safe: `apply` uses transactions and `lockForUpdate` to prevent double-increment.

## Quick Start (Package Repo)
This project is a complete **package repo**—you can run tests immediately without a full app.

```bash
composer install
composer test
```

## Use in a Laravel App
1. Add the repo via VCS or local path and require it:
```jsonc
// composer.json (of your Laravel app)
{
  "repositories": [
    { "type": "path", "url": "./packages/user-discounts" }
  ]
}
```
```bash
composer require milankakadiya/user-discounts:dev-main
```
2. Publish config and migrations (optional; package auto-loads migrations for tests):
```bash
php artisan vendor:publish --provider="UserDiscounts\UserDiscountsServiceProvider" --tag=config
php artisan vendor:publish --provider="UserDiscounts\UserDiscountsServiceProvider" --tag=migrations
php artisan migrate
```

## Config
```php
return [
    // Order in which discounts are stacked deterministically.
    // 'percentage' first then 'fixed' by default.
    'stacking_order' => ['percentage', 'fixed'],

    // Upper bound on total percentage discount applied.
    'max_percentage_cap' => 50, // percent

    // Rounding mode: 'half_up' or 'bankers'
    'rounding' => 'half_up',
];
```

## Tables
- `discounts`: master discounts (percentage OR fixed, active flag, start/end dates, per-user usage cap).
- `user_discounts`: pivot + usage counter per user; guarded by unique index and locked during apply.
- `discount_audits`: immutable audit trail; unique `idempotency_key` to ensure idempotency.

## API
```php
use UserDiscounts\Discounts;

Discounts::assign($userId, $discountId);
Discounts::revoke($userId, $discountId);
$eligible = Discounts::eligibleFor($userId, now());
$result = Discounts::apply($userId, 10000, idempotencyKey: 'order-123'); // amount in cents (int)
/*
$result = [
  'original' => 10000,
  'discounted' => 8500,
  'applied' => [
     ['id' => 1, 'type' => 'percentage', 'value' => 15, 'amount' => 1500],
     ...
  ],
  'audit_id' => 42,
  'idempotent' => false,
]
*/
```

## Idempotency & Concurrency
- Pass `idempotencyKey` string to `apply()`. If an audit exists with the same key for that user, the exact previous result is returned and usage is not incremented again.
- `apply()` uses a transaction and `lockForUpdate()` on the relevant `user_discounts` rows to prevent race conditions.

## Testing
A unit test validates usage cap and discount application logic (see `tests/DiscountsTest.php`).