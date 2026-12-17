<?php

declare(strict_types=1);

namespace Igniter\Coupons\Database\Factories;

use Igniter\Coupons\Models\Coupon;
use Igniter\Flame\Database\Factories\Factory;
use Override;

class CouponFactory extends Factory
{
    protected $model = Coupon::class;

    #[Override]
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'code' => fake()->unique()->regexify('[A-Z0-9]{10}'),
            'type' => 'P',
            'discount' => fake()->randomFloat(2, 1, 100),
            'status' => 1,
            'validity' => 'forever',
        ];
    }
}
