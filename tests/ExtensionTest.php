<?php

declare(strict_types=1);

namespace Igniter\Coupons\Tests;

use Igniter\Cart\Cart;
use Igniter\Cart\Facades\Cart as CartFacade;
use Igniter\Cart\Models\Order;
use Igniter\Coupons\CartConditions\Coupon;
use Igniter\Coupons\Extension;
use Igniter\Coupons\Models\Actions\RedeemsCoupon;
use Igniter\Coupons\Models\Coupon as CouponModel;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Coupons\Models\Observers\CouponObserver;
use Igniter\Coupons\Models\Observers\OrderObserver;
use Igniter\Coupons\Models\Scopes\CouponScope;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Facades\Location;
use Igniter\Local\Models\Location as LocationModel;
use Igniter\User\Models\Customer;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use stdClass;

it('registers model observers correctly', function(): void {
    $extension = new class(app()) extends Extension
    {
        public function testObservers()
        {
            return $this->observers;
        }
    };

    expect($extension->testObservers())->toBe([
        CouponModel::class => CouponObserver::class,
        Order::class => OrderObserver::class,
    ]);
});

it('adds model scopes correctly', function(): void {
    expect((new CouponModel)->getGlobalScopes())->toHaveKey(CouponScope::class);
});

it('adds RedeemsCoupon trait to order model', function(): void {
    $order = new Order;

    expect($order->implement)->toContain(RedeemsCoupon::class)
        ->and($order->relation['hasMany']['coupon_history'])->toBe([CouponHistory::class]);
});

it('applies coupon condition on add cart item', function(): void {
    CouponModel::factory()->create([
        'code' => 'test-coupon',
        'name' => 'coupon',
        'auto_apply' => 1,
        'validity' => 'forever',
    ]);
    Location::shouldReceive('getId')->andReturn(1);
    Location::shouldReceive('current')->andReturn(new LocationModel(['id' => 1]));
    Location::shouldReceive('orderDateTime')->andReturn(now());
    Location::shouldReceive('orderType')->andReturn(LocationModel::COLLECTION);

    event('cart.added', [resolve(Cart::class)]);

    expect(resolve('cart')->conditions())->toHaveCount(1)
        ->and(resolve('cart')->conditions()->first()->getMetaData('code'))->toBe('test-coupon');
});

it('extends paypal express fields', function(): void {
    $fields = [
        'purchase_units' => [
            0 => [
                'amount' => [
                    'currency_code' => 'USD',
                    'value' => '100.00',
                ],
            ],
        ],
    ];
    $order = Order::factory()->create();
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon (test-coupon)',
        'value' => 10,
    ]);

    event('payregister.paypalexpress.extendFields', [new stdClass, &$fields, $order, []]);

    expect($fields['purchase_units'][0]['amount']['breakdown']['discount'])->toHaveCount(2)
        ->and($fields['purchase_units'][0]['amount']['breakdown']['discount']['value'])->toBe('10.00');
});

it('logs coupon history after order save', function(): void {
    $order = Order::factory()->create();

    $coupon = CouponModel::factory()->create([
        'code' => 'test-coupon',
        'name' => 'coupon',
    ]);

    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon [test-coupon]',
        'value' => 10,
    ]);

    event('igniter.checkout.afterSaveOrder', [$order]);

    expect($order->coupon_history()->count())->toBe(1);
});

it('redeems coupon after payment processed', function(): void {
    Mail::fake();
    Queue::fake();

    $order = Order::factory()->create();
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon (test-coupon)',
        'value' => 10,
    ]);
    $history = CouponHistory::create([
        'order_id' => $order->getKey(),
        'status' => 0,
    ]);

    event('admin.order.paymentProcessed', [$order]);

    expect($history->fresh()->status)->toBeTrue();
});

it('redeems coupon when history is logged and payment processed on the same order instance', function(): void {
    Mail::fake();
    Queue::fake();

    $customer = Customer::factory()->create();
    $coupon = CouponModel::factory()->create([
        'code' => 'test-coupon',
        'customer_redemptions' => 1,
    ]);
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon [test-coupon]',
        'value' => -10,
        'priority' => 200,
    ]);

    // Checkout saves the order then processes payment on the same instance,
    // so both listeners read the same cached totals relation.
    event('igniter.checkout.afterSaveOrder', [$order]);
    event('admin.order.paymentProcessed', [$order]);

    expect($order->getOrderTotals()->pluck('code')->all())->toContain('coupon')
        ->and($order->coupon_history()->first()->status)->toBeTrue()
        ->and($coupon->fresh()->customerHasMaxRedemption($customer))->toBeTrue();
});

it('keeps paypal discount breakdown after coupon history is logged', function(): void {
    $fields = ['purchase_units' => [['amount' => ['currency_code' => 'USD', 'value' => '90.00']]]];
    CouponModel::factory()->create(['code' => 'test-coupon']);
    $order = Order::factory()->create();
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon [test-coupon]',
        'value' => 10,
    ]);

    event('igniter.checkout.afterSaveOrder', [$order]);
    event('payregister.paypalexpress.extendFields', [new stdClass, &$fields, $order, []]);

    expect($fields['purchase_units'][0]['amount']['breakdown']['discount']['value'])->toBe('10.00');
});

it('logs coupon history using the cart coupon condition code', function(): void {
    $coupon = CouponModel::factory()->create(['code' => 'test-coupon']);
    $condition = new Coupon([
        'name' => 'coupon',
        'label' => 'Gutschein',
        'metaData' => ['code' => $coupon->code],
    ]);
    $condition->setMetaData('code', $coupon->code);
    CartFacade::shouldReceive('getCondition')->with('coupon')->andReturn($condition);

    $order = Order::factory()->create();
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Gutschein',
        'value' => 10,
    ]);

    event('igniter.checkout.afterSaveOrder', [$order]);

    expect($order->coupon_history()->first()->coupon_id)->toBe($coupon->getKey());
});

it('releases the coupon reservation when the order is saved again without a coupon', function(): void {
    $coupon = CouponModel::factory()->create(['code' => 'test-coupon', 'redemptions' => 1]);
    $order = Order::factory()->create();
    $order->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon [test-coupon]',
        'value' => -10,
    ]);

    event('igniter.checkout.afterSaveOrder', [$order]);
    expect($order->coupon_history()->count())->toBe(1);

    $order->totals()->where('code', 'coupon')->delete();
    $order->unsetRelation('totals');
    event('igniter.checkout.afterSaveOrder', [$order]);

    $otherOrder = Order::factory()->create();
    $otherOrder->totals()->create([
        'code' => 'coupon',
        'title' => 'Coupon [test-coupon]',
        'value' => -10,
    ]);
    event('igniter.checkout.afterSaveOrder', [$otherOrder]);

    expect($order->coupon_history()->count())->toBe(0)
        ->and($otherOrder->coupon_history()->where('coupon_id', $coupon->getKey())->count())->toBe(1);
});

it('refuses payment before the gateway when the coupon limit was reached by other paid orders', function(): void {
    $coupon = CouponModel::factory()->create(['code' => 'test-coupon', 'redemptions' => 1]);
    CouponHistory::create([
        'coupon_id' => $coupon->getKey(),
        'order_id' => Order::factory()->create()->getKey(),
        'code' => $coupon->code,
        'status' => 1,
    ]);
    $order = Order::factory()->create();
    CouponHistory::create([
        'coupon_id' => $coupon->getKey(),
        'order_id' => $order->getKey(),
        'code' => $coupon->code,
        'status' => 0,
    ]);

    expect(fn() => event('igniter.checkout.beforePayment', [$order, []]))
        ->toThrow(ApplicationException::class, lang('igniter.cart::default.alert_coupon_maximum_reached'));
});

it('does not assign guest coupon history to a new customer by email alone', function(): void {
    $order = Order::factory()->create(['customer_id' => null]);
    $history = CouponHistory::create([
        'order_id' => $order->getKey(),
        'customer_id' => 0,
    ]);

    Customer::factory()->create(['email' => $order->email]);

    expect($history->fresh()->customer_id)->toBe(0);
});

it('assigns guest coupon history to the customer once they own the order', function(): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => null, 'email' => $customer->email]);
    $otherOrder = Order::factory()->create(['customer_id' => null, 'email' => $customer->email]);
    $history = CouponHistory::create(['order_id' => $order->getKey(), 'customer_id' => 0]);
    $otherHistory = CouponHistory::create(['order_id' => $otherOrder->getKey(), 'customer_id' => null]);

    // The guest order is claimed only after the customer proves ownership of the email.
    Order::query()->whereKey($order->getKey())->update(['customer_id' => $customer->getKey()]);
    event('igniter.user.customerPasswordReset', [$customer, false]);

    expect($history->fresh()->customer_id)->toBe($customer->getKey())
        ->and($otherHistory->fresh()->customer_id)->toBeNull();
});

it('assigns claimed guest coupon history when the customer logs in', function(): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $history = CouponHistory::create(['order_id' => $order->getKey(), 'customer_id' => 0]);

    event(new Login('igniter-customer', $customer, false));

    expect($history->fresh()->customer_id)->toBe($customer->getKey());
});

it('counts claimed guest coupon history towards the per-customer limit', function(): void {
    $customer = Customer::factory()->create();
    $coupon = CouponModel::factory()->create(['code' => 'test-coupon', 'customer_redemptions' => 1]);
    $guestOrder = Order::factory()->create(['customer_id' => $customer->getKey()]);
    CouponHistory::create([
        'coupon_id' => $coupon->getKey(),
        'order_id' => $guestOrder->getKey(),
        'customer_id' => 0,
        'code' => $coupon->code,
        'status' => 1,
    ]);
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);
    $couponTotal = (object)['code' => 'coupon', 'title' => 'Coupon', 'value' => -10.0];

    expect(fn(): ?CouponHistory => CouponHistory::createHistory($couponTotal, $order, $coupon->code))
        ->toThrow(ApplicationException::class);
});

it('registers api resources correctly', function(): void {
    $extension = new Extension(app());

    $resources = $extension->registerApiResources();

    expect($resources)->toBeArray()
        ->and($resources)->toHaveKey('coupons')
        ->and($resources['coupons'])->toBeArray()
        ->and($resources['coupons'])->toHaveKeys(['controller', 'name', 'description', 'actions']);
});

it('registers cart conditions correctly', function(): void {
    $extension = new Extension(app());

    $conditions = $extension->registerCartConditions();

    expect($conditions)->toBeArray()
        ->and($conditions)->toHaveKey(Coupon::class)
        ->and($conditions[Coupon::class])->toBeArray()
        ->and($conditions[Coupon::class])->toHaveKeys(['name', 'label', 'description']);
});

it('registers permissions correctly', function(): void {
    $extension = new Extension(app());

    $permissions = $extension->registerPermissions();

    expect($permissions)->toBeArray()
        ->and($permissions)->toHaveKey('Admin.Coupons')
        ->and($permissions['Admin.Coupons'])->toBeArray()
        ->and($permissions['Admin.Coupons'])->toHaveKeys(['label', 'group']);
});

it('registers navigation correctly', function(): void {
    $extension = new Extension(app());

    $navigation = $extension->registerNavigation();

    expect($navigation)->toBeArray()
        ->and($navigation)->toHaveKey('marketing')
        ->and($navigation['marketing'])->toBeArray()
        ->and($navigation['marketing'])->toHaveKey('child')
        ->and($navigation['marketing']['child'])->toHaveKey('coupons')
        ->and($navigation['marketing']['child']['coupons'])->toBeArray()
        ->and($navigation['marketing']['child']['coupons'])->toHaveKeys(['priority', 'class', 'href', 'title', 'permission']);
});
