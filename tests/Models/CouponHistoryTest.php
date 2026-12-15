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

it('keeps a coupon code longer than 15 characters', function(): void {
    $code = str_repeat('LONGCOUPONCODE', 5);
    $coupon = Coupon::factory()->create(['code' => $code]);
    $couponHistory = CouponHistory::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'code' => $coupon->code,
    ]);

    expect($couponHistory->fresh()->code)->toBe($code);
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

    // Payment was already taken, so the over-limit redemptions are recorded and flagged.
    expect($results->all())->toBe([true, false, false, false, false])
        ->and($coupon->countRedemptions())->toBe(5)
        ->and($histories->last()->fresh()->status)->toBeTrue();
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
        ->and($second->fresh()->status)->toBeTrue()
        ->and($coupon->countCustomerRedemptions($customer->getKey()))->toBe(2);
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

it('keeps the coupon reserved for an unpaid order within the reservation timeout', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['created_at' => now()->subMinutes(4)]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'))
        ->and(CouponHistory::where('order_id', $order->getKey())->exists())->toBeFalse();
});

it('releases the coupon reserved for an unpaid order after the reservation timeout', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['created_at' => now()->subMinutes(6)]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(CouponHistory::createHistory($couponTotal, $order, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('keeps the coupon reserved however long ago when the reservation timeout is 0', function(): void {
    config(['igniter-coupons.reservationTimeout' => 0]);
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['created_at' => now()->subDays(2)]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class);
});

it('reads the reservation timeout from config', function(): void {
    expect(CouponHistory::reservationTimeout())->toBe(5);

    config(['igniter-coupons.reservationTimeout' => -3]);
    expect(CouponHistory::reservationTimeout())->toBe(0);
});

it('keeps the per-customer reservation for an unpaid order within the reservation timeout', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $customer = Customer::factory()->create();
    createPendingCouponHistory($coupon, $customer, ['created_at' => now()->subMinutes(3)]);
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class);

    $this->travel(10)->minutes();

    expect(CouponHistory::createHistory($couponTotal, $order, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('reserves the coupon once for a checkout saved more than once', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 2]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];
    $first = Order::factory()->create();
    $second = Order::factory()->create();

    CouponHistory::createHistory($couponTotal, $first, $coupon->code);
    CouponHistory::createHistory($couponTotal, $first, $coupon->code);
    CouponHistory::createHistory($couponTotal, $first, $coupon->code);

    expect(CouponHistory::where('order_id', $first->getKey())->count())->toBe(1)
        ->and(CouponHistory::createHistory($couponTotal, $second, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('counts reservations once per order when an order has several unredeemed rows', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 2]);
    $first = Order::factory()->create();
    createPendingCouponHistory($coupon, null, ['order_id' => $first->getKey()]);
    createPendingCouponHistory($coupon, null, ['order_id' => $first->getKey()]);

    expect(CouponHistory::hasReachedRedemptionLimit($coupon, null, null, countReserved: true))->toBeFalse();
});

it('releases the coupon reservation of a canceled order', function(): void {
    $canceledStatusId = setting('canceled_order_status');
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);
    $history->order->newQuery()->whereKey($history->order_id)->update(['status_id' => $canceledStatusId]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect($canceledStatusId)->not->toBeEmpty()
        ->and(CouponHistory::createHistory($couponTotal, $order, $coupon->code))->toBeInstanceOf(CouponHistory::class);
});

it('still counts a redeemed coupon history of a canceled order', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon, null, ['status' => 1]);
    $history->order->newQuery()->whereKey($history->order_id)->update(['status_id' => setting('canceled_order_status')]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class);
});

it('allows only one of two checkouts minutes apart to be paid with a single-use coupon', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];
    $first = Order::factory()->create();
    $second = Order::factory()->create();

    CouponHistory::createHistory($couponTotal, $first, $coupon->code);
    $this->travel(3)->minutes();

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $second, $coupon->code))
        ->toThrow(ApplicationException::class)
        ->and(CouponHistory::redeem($first->getKey()))->toBeTrue()
        ->and(CouponHistory::redeem($second->getKey()))->toBeFalse()
        ->and($coupon->countRedemptions())->toBe(1);
});

it('gives an expired reservation to a later checkout and refuses the expired order at payment', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];
    $first = Order::factory()->create();
    $second = Order::factory()->create();

    CouponHistory::createHistory($couponTotal, $first, $coupon->code);
    $this->travel(30)->minutes();

    // The later checkout holds a live reservation, so the expired order gives way to it
    expect(CouponHistory::createHistory($couponTotal, $second, $coupon->code))->toBeInstanceOf(CouponHistory::class)
        ->and(fn() => CouponHistory::ensureOrderCanRedeem($first))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'));

    // The later checkout is not affected and pays with the coupon
    CouponHistory::ensureOrderCanRedeem($second);

    expect(CouponHistory::redeem($second->getKey()))->toBeTrue()
        ->and(fn() => CouponHistory::ensureOrderCanRedeem($first))->toThrow(ApplicationException::class)
        ->and($coupon->countRedemptions())->toBe(1);
});

it('lets an expired reservation pay when no other checkout holds the coupon', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];
    $order = Order::factory()->create();

    CouponHistory::createHistory($couponTotal, $order, $coupon->code);
    $this->travel(30)->minutes();

    CouponHistory::ensureOrderCanRedeem($order);

    expect(CouponHistory::redeem($order->getKey()))->toBeTrue()
        ->and($coupon->countRedemptions())->toBe(1);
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

it('reads coupon history with a locking read when checking the redemption limit', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1, 'customer_redemptions' => 1]);

    DB::enableQueryLog();
    CouponHistory::hasReachedRedemptionLimit($coupon, 1, null, countReserved: true);
    $queries = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn(string $query): bool => str_contains($query, 'igniter_coupons_history'));
    DB::disableQueryLog();

    expect($queries)->not->toBeEmpty()
        ->and($queries->every(fn(string $query): bool => str_contains($query, 'lock in share mode')))->toBeTrue();
});

it('counts coupon history committed by a concurrent checkout after the transaction snapshot', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $order = Order::factory()->create();
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    // Take the consistent snapshot of this (test) transaction before the other checkout commits.
    expect(CouponHistory::where('coupon_id', $coupon->getKey())->count())->toBe(0);

    config(['database.connections.concurrent' => config('database.connections.'.DB::getDefaultConnection())]);
    $concurrent = DB::connection('concurrent');
    $historyId = $concurrent->table('igniter_coupons_history')->insertGetId([
        'coupon_id' => $coupon->getKey(),
        'order_id' => 0,
        'customer_id' => 0,
        'code' => $coupon->code,
        'amount' => -10,
        'min_total' => 0,
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    // Roll back this test's transaction first, releasing its locks, then remove the committed row.
    $this->beforeApplicationDestroyed(function() use ($concurrent, $historyId): void {
        DB::connection()->rollBack(0);
        $concurrent->table('igniter_coupons_history')->where('coupon_history_id', $historyId)->delete();
        $concurrent->disconnect();
    });

    expect(CouponHistory::where('coupon_id', $coupon->getKey())->count())->toBe(0)
        ->and(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'));
});

it('refuses payment when the coupon redemption limit is reached by other paid orders', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['status' => 1]);
    $history = createPendingCouponHistory($coupon);

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'));
});

it('refuses payment when the per-customer redemption limit is reached by other paid orders', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $customer = Customer::factory()->create();
    createPendingCouponHistory($coupon, $customer, ['status' => 1]);
    $history = createPendingCouponHistory($coupon, $customer);

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))->toThrow(ApplicationException::class);
});

it('refuses payment for a guest order with a coupon limited per customer', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))
        ->toThrow(ApplicationException::class, lang('igniter.coupons::default.alert_coupon_customer_limit_login_required'));
});

it('allows payment for a customer order within a per-customer coupon limit', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $history = createPendingCouponHistory($coupon, Customer::factory()->create());

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))->not->toThrow(ApplicationException::class);
});

it('allows payment for a guest order with a coupon without a per-customer limit', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 2]);
    $history = createPendingCouponHistory($coupon);

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))->not->toThrow(ApplicationException::class);
});

it('refuses to record a coupon limited per customer on a guest order', function(): void {
    $coupon = Coupon::factory()->create(['customer_redemptions' => 1]);
    $order = Order::factory()->create(['customer_id' => null]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class, lang('igniter.coupons::default.alert_coupon_customer_limit_login_required'))
        ->and(CouponHistory::where('order_id', $order->getKey())->exists())->toBeFalse();
});

it('allows payment for an order within the coupon redemption limit', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);
    $redeemed = createPendingCouponHistory(Coupon::factory()->create(['redemptions' => 1]), null, ['status' => 1]);

    expect(fn() => CouponHistory::ensureOrderCanRedeem($history->order))->not->toThrow(ApplicationException::class)
        ->and(fn() => CouponHistory::ensureOrderCanRedeem($redeemed->order))->not->toThrow(ApplicationException::class)
        ->and(fn() => CouponHistory::ensureOrderCanRedeem(Order::factory()->create()))->not->toThrow(ApplicationException::class);
});

it('releases the unredeemed coupon history of an order', function(): void {
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    $history = createPendingCouponHistory($coupon);
    $redeemed = createPendingCouponHistory($coupon, null, ['status' => 1]);

    CouponHistory::releaseForOrder($history->order);
    CouponHistory::releaseForOrder($redeemed->order);

    expect($history->fresh())->toBeNull()
        ->and($redeemed->fresh())->not->toBeNull();
});

it('records and flags a redemption over the limit when payment was already taken', function(): void {
    Event::fake(['igniter.coupon.redemptionLimitExceeded']);
    Log::spy();
    $coupon = Coupon::factory()->create(['redemptions' => 1]);
    createPendingCouponHistory($coupon, null, ['status' => 1]);
    $history = createPendingCouponHistory($coupon);

    expect(CouponHistory::redeem($history->order_id))->toBeFalse()
        ->and($history->fresh()->status)->toBeTrue()
        ->and($coupon->countRedemptions())->toBe(2);
    Event::assertDispatched('igniter.coupon.redemptionLimitExceeded');
    Log::shouldHaveReceived('warning')->once();
});

it('claims unowned coupon history only for orders the customer owns', function(): void {
    $coupon = Coupon::factory()->create();
    $customer = Customer::factory()->create();
    $ownOrder = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $owned = CouponHistory::factory()->create([
        'order_id' => $ownOrder->getKey(),
        'customer_id' => null,
        'coupon_id' => $coupon->getKey(),
        'code' => $coupon->code,
    ]);
    $guest = createPendingCouponHistory($coupon);

    expect(CouponHistory::claimForCustomer($customer))->toBe(1)
        ->and($owned->fresh()->customer_id)->toBe($customer->getKey())
        ->and($guest->fresh()->customer_id)->toBeNull();
});

it('claims no coupon history for an unsaved customer', function(): void {
    $history = createPendingCouponHistory(Coupon::factory()->create());

    expect(CouponHistory::claimForCustomer(new Customer))->toBe(0)
        ->and($history->fresh()->customer_id)->toBeNull();
});
