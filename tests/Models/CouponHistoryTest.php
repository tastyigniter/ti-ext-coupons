<?php

declare(strict_types=1);

namespace Igniter\Cart\Tests\Models;

use Igniter\Cart\Models\Order;
use Igniter\Coupons\Models\Coupon;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Flame\Database\Factories\HasFactory;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\System\Models\Concerns\Switchable;
use Igniter\User\Models\Concerns\HasCustomer;
use Igniter\User\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

it('redeem returns false when coupon history is not found', function(): void {
    expect(CouponHistory::redeem(123))->toBeFalse();
});

it('redeems coupon history successfully', function(): void {
    $order = Order::factory()->create();
    $coupon = Coupon::factory()->create(['code' => 'TESTCODE']);
    $couponHistory = CouponHistory::factory()->create([
        'order_id' => $order->getKey(),
        'coupon_id' => $coupon->getKey(),
        'code' => $coupon->code,
        'amount' => 10.0,
        'min_total' => 0.0,
    ]);

    expect(CouponHistory::redeem($order->order_id))->toBeTrue()
        ->and($couponHistory->fresh()->status)->toBeTrue();
});

it('gets customer name attribute correctly', function(): void {
    $customer = Customer::factory()->create(['first_name' => 'Jane', 'last_name' => 'Doe']);
    $couponHistory = CouponHistory::factory()->create([
        'customer_id' => $customer->getKey(),
    ]);

    expect($couponHistory->customer_name)->toBe('Jane Doe');
});

it('returns null if customer does not exist', function(): void {
    $couponHistory = CouponHistory::factory()->create(['customer_id' => 0]);

    expect($couponHistory->customer_name)->toBeNull();
});

it('applies redeemed scope', function(): void {
    $query = CouponHistory::query()->applyRedeemed();

    expect($query->toRawSql())->toContain('where `status` >= 1');
});

it('touches status correctly', function(): void {
    $couponHistory = CouponHistory::factory()->create(['status' => 0]);

    $couponHistory->touchStatus();

    expect($couponHistory->status)->toBeTrue();

    $couponHistory->touchStatus();
    expect($couponHistory->status)->toBeFalse();
});

it('creates coupon history correctly', function(): void {
    $order = Order::factory()->create();
    $coupon = Coupon::factory()->create(['code' => 'TESTCODE']);
    $couponTotal = (object)['code' => 'TESTCODE', 'title' => '[TESTCODE] Test Coupon', 'value' => 10.0];

    $couponHistory = CouponHistory::createHistory($couponTotal, $order);

    expect($couponHistory)->not->toBeFalse()
        ->and($couponHistory->order_id)->toBe($order->getKey())
        ->and($couponHistory->customer_id)->toBeNull()
        ->and($couponHistory->coupon_id)->toBe($coupon->getKey())
        ->and($couponHistory->code)->toBe($coupon->code)
        ->and($couponHistory->amount)->toBe($couponTotal->value)
        ->and($couponHistory->min_total)->toBe($coupon->min_total);
});

it('does not create coupon history if coupon does not exist', function(): void {
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'TESTCODE', 'title' => '[TESTCODE] Test Coupon', 'value' => 10];

    $couponHistory = CouponHistory::createHistory($couponTotal, $order);

    expect($couponHistory)->toBeNull();
});

it('does not create coupon history if beforeAddHistory event fails', function(): void {
    $order = Order::factory()->create();
    $expectedCoupon = Coupon::factory()->create(['code' => 'TESTCODE']);
    $couponTotal = (object)[
        'code' => 'TESTCODE',
        'title' => '[TESTCODE] Test Coupon',
        'value' => 10.0,
    ];
    Event::listen('couponHistory.beforeAddHistory', fn($couponHistory, $couponTotal, $customer, $coupon): bool => $expectedCoupon->getKey() !== $coupon->getKey());

    $couponHistory = CouponHistory::createHistory($couponTotal, $order);

    expect($couponHistory)->toBeNull();
});

it('applies filters to query builder', function(): void {
    $query = CouponHistory::query()->applyFilters([
        'redeemed' => 1,
        'customer' => 1,
        'order_id' => 2,
        'sort' => 'created_at asc',
    ]);

    expect($query->toRawSql())
        ->toContain('`status` >= 1')
        ->toContain('and `igniter_coupons_history`.`customer_id` = 1')
        ->toContain('and `order_id` = 2');
});

it('configures coupon history model correctly', function(): void {
    $couponHistory = new CouponHistory;

    expect(class_uses_recursive($couponHistory))
        ->toContain(HasCustomer::class)
        ->toContain(HasFactory::class)
        ->toContain(Switchable::class)
        ->and($couponHistory->getTable())->toBe('igniter_coupons_history')
        ->and($couponHistory->getKeyName())->toBe('coupon_history_id')
        ->and($couponHistory->timestamps)->toBeTrue()
        ->and($couponHistory->getGuarded())->toBe([])
        ->and($couponHistory->getAppends())->toContain('customer_name')
        ->and($couponHistory->getCasts())->toBe([
            'coupon_history_id' => 'integer',
            'coupon_id' => 'integer',
            'order_id' => 'integer',
            'customer_id' => 'integer',
            'min_total' => 'float',
            'amount' => 'float',
            'status' => 'boolean',
        ])
        ->and($couponHistory->relation['belongsTo'])->toBe([
            'customer' => Customer::class,
            'order' => Order::class,
            'coupon' => Coupon::class,
        ]);
});

it('does not change the coupon total code when creating coupon history', function(): void {
    $order = Order::factory()->create();
    $coupon = Coupon::factory()->create(['code' => 'TESTCODE']);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon [TESTCODE]', 'value' => 10.0];

    $couponHistory = CouponHistory::createHistory($couponTotal, $order);

    expect($couponHistory->coupon_id)->toBe($coupon->getKey())
        ->and($couponTotal->code)->toBe('coupon');
});

it('creates coupon history using the given coupon code over the total title', function(): void {
    $order = Order::factory()->create();
    Coupon::factory()->create(['code' => 'OTHERCODE']);
    $coupon = Coupon::factory()->create(['code' => 'TESTCODE']);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon [OTHERCODE]', 'value' => 10.0];

    $couponHistory = CouponHistory::createHistory($couponTotal, $order, 'TESTCODE');

    expect($couponHistory->coupon_id)->toBe($coupon->getKey())
        ->and($couponHistory->code)->toBe('TESTCODE');
});

function createPendingCouponHistory(Coupon $coupon, ?Customer $customer = null, array $attributes = []): CouponHistory
{
    $order = Order::factory()->create(['customer_id' => $customer?->getKey()]);

    return CouponHistory::factory()->create(array_merge([
        'order_id' => $order->getKey(),
        'customer_id' => $customer?->getKey(),
        'coupon_id' => $coupon->getKey(),
        'code' => $coupon->code,
        'status' => 0,
    ], $attributes));
}

it('redeems only up to the coupon redemption limit when orders raced past the cart check', function(): void {
    Event::fake(['igniter.coupon.redemptionLimitExceeded']);
    Log::spy();
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $histories = collect(range(1, 5))->map(fn(): CouponHistory => createPendingCouponHistory($coupon));

    $results = $histories->map(fn(CouponHistory $history): bool => CouponHistory::redeem($history->order_id));

    expect($results->all())->toBe([true, false, false, false, false])
        ->and($coupon->countRedemptions())->toBe(1)
        ->and($histories->last()->fresh()->status)->toBeFalse();
    Event::assertDispatchedTimes('igniter.coupon.redemptionLimitExceeded', 4);
    Log::shouldHaveReceived('warning')->times(4);
});

it('redeems only up to the per-customer redemption limit', function(): void {
    Log::spy();
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $first = createPendingCouponHistory($coupon, $customer);
    $second = createPendingCouponHistory($coupon, $customer);
    $other = createPendingCouponHistory($coupon, $otherCustomer);

    expect(CouponHistory::redeem($first->order_id))->toBeTrue()
        ->and(CouponHistory::redeem($second->order_id))->toBeFalse()
        ->and(CouponHistory::redeem($other->order_id))->toBeTrue()
        ->and($second->fresh()->status)->toBeFalse()
        ->and($coupon->countCustomerRedemptions($customer->getKey()))->toBe(1);
});

it('does not count other unredeemed orders when redeeming after payment', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon);
    $history = createPendingCouponHistory($coupon);

    expect(CouponHistory::redeem($history->order_id))->toBeTrue()
        ->and($history->fresh()->status)->toBeTrue();
});

it('keeps an already redeemed coupon history redeemed', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon, null, ['status' => 1]);

    expect(CouponHistory::redeem($history->order_id))->toBeTrue()
        ->and($history->fresh()->status)->toBeTrue();
});

it('locks the coupon row when redeeming coupon history', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);

    DB::enableQueryLog();
    CouponHistory::redeem($history->order_id);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->contains(fn(string $query): bool => str_contains($query, 'igniter_coupons`')
        && str_contains($query, 'for update')))->toBeTrue();
});

it('refuses to create coupon history when the redemption limit is already redeemed', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['status' => 1]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?\Igniter\Coupons\Models\CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'))
        ->and(CouponHistory::where('order_id', $order->getKey())->exists())->toBeFalse();
});

it('reserves the coupon for orders awaiting payment when creating coupon history', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $orders = Order::factory()->count(3)->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    $results = $orders->map(fn(Order $order): bool => rescue(
        fn(): bool => CouponHistory::createHistory($couponTotal, $order, $coupon->code) instanceof CouponHistory,
        false,
        false,
    ));

    expect($results->all())->toBe([true, false, false])
        ->and(CouponHistory::where('coupon_id', $coupon->getKey())->count())->toBe(1);
});

it('releases a coupon reservation after the reservation window', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, [
        'created_at' => now()->subMinutes(CouponHistory::RESERVATION_MINUTES + 1),
    ]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(CouponHistory::createHistory($couponTotal, $order, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('does not count the same order reservation when the order is saved again', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(CouponHistory::createHistory($couponTotal, $history->order, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('reserves the per-customer redemption limit when creating coupon history', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $customer = Customer::factory()->create();
    createPendingCouponHistory($coupon, $customer);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    $sameCustomerOrder = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $otherCustomerOrder = Order::factory()->create(['customer_id' => Customer::factory()->create()->getKey()]);

    expect(fn(): ?\Igniter\Coupons\Models\CouponHistory => CouponHistory::createHistory($couponTotal, $sameCustomerOrder, $coupon->code))
        ->toThrow(ApplicationException::class)
        ->and(CouponHistory::createHistory($couponTotal, $otherCustomerOrder, $coupon->code))
        ->toBeInstanceOf(CouponHistory::class);
});

it('locks the coupon row when creating coupon history', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    DB::enableQueryLog();
    CouponHistory::createHistory($couponTotal, $order, $coupon->code);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->contains(fn(string $query): bool => str_contains($query, 'igniter_coupons`')
        && str_contains($query, 'for update')))->toBeTrue();
});
