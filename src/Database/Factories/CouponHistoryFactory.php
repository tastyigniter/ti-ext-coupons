<?php

declare(strict_types=1);

namespace Igniter\Coupons\Database\Factories;

use Igniter\Coupons\Models\CouponHistory;
use Igniter\Flame\Database\Factories\Factory;
use Override;

class CouponHistoryFactory extends Factory
{
    protected $model = CouponHistory::class;

    #[Override]
    public function definition(): array
    {
        return [
            'coupon_id' => fake()->randomDigitNotNull,
            'order_id' => fake()->randomDigitNotNull,
            'customer_id' => fake()->randomDigitNotNull,
            'min_total' => fake()->randomFloat(2, 1, 100),
            'amount' => fake()->randomFloat(2, 1, 100),
            'status' => fake()->boolean,
        ];
    }
}
