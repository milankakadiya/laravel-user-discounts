<?php

declare(strict_types=1);

namespace UserDiscounts\Tests;

use Orchestra\Testbench\TestCase;
use UserDiscounts\UserDiscountsServiceProvider;
use UserDiscounts\Models\{Discount, UserDiscount, DiscountAudit};
use UserDiscounts\Discounts;

class DiscountsTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [UserDiscountsServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        // Package config
        $app['config']->set('user_discounts.max_percentage_cap', 30);
        $app['config']->set('user_discounts.stacking_order', ['percentage', 'fixed']);
        $app['config']->set('user_discounts.rounding', 'half_up');

        $driver = env('DB_CONNECTION', 'sqlite');
        $app['config']->set('database.default', $driver);

        if ($driver === 'mysql') {
            $app['config']->set('database.connections.mysql', [
                'driver' => 'mysql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', '3306'),
                'database' => env('DB_DATABASE', 'laravel'),
                'username' => env('DB_USERNAME', 'root'),
                'password' => env('DB_PASSWORD', ''),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
            ]);
        } else {
            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite',
                'database' => env('DB_DATABASE', ':memory:'),
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }
    }


    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--database' => config('database.default')])->run();
    }

    public function test_discount_application_and_usage_cap(): void
    {
        $p = Discount::create([
            'name' => 'P10',
            'type' => 'percentage',
            'value' => 10,
            'active' => true,
        ]);
        $f = Discount::create([
            'name' => 'F5',
            'type' => 'fixed',
            'value' => 5.00,
            'active' => true,
            'per_user_usage_cap' => 1
        ]);

        Discounts::assign(1, $p->id);
        Discounts::assign(1, $f->id);

        $eligible = Discounts::eligibleFor(1);
        $this->assertCount(2, $eligible);

        $res = Discounts::apply(1, 10000, 'order-1');
        $this->assertSame(10000, $res['original']);
        $this->assertSame(8500, $res['discounted']);
        $this->assertCount(2, $res['applied']);

        $eligible2 = Discounts::eligibleFor(1);
        $this->assertCount(1, $eligible2);
        $this->assertSame('percentage', $eligible2[0]->type);

        $res2 = Discounts::apply(1, 10000, 'order-1');
        $this->assertTrue($res2['idempotent']);
        $this->assertSame($res['discounted'], $res2['discounted']);
        $this->assertEquals(1, UserDiscount::where('user_id',1)->where('discount_id',$f->id)->first()->usage_count);

        $res3 = Discounts::apply(1, 10000, 'order-2');
        $this->assertSame(9000, $res3['discounted']);
        $this->assertCount(1, $res3['applied']);
    }

    public function test_expired_and_inactive_are_ignored(): void
    {
        $inactive = Discount::create([
            'name' => 'Inactive',
            'type' => 'percentage',
            'value' => 50,
            'active' => false,
        ]);

        $expired = Discount::create([
            'name' => 'Expired',
            'type' => 'fixed',
            'value' => 10.00,
            'active' => true,
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->subDay(),
        ]);

        Discounts::assign(1, $inactive->id);
        Discounts::assign(1, $expired->id);

        $eligible = Discounts::eligibleFor(1);
        $this->assertSame(0, count($eligible));
    }
}
