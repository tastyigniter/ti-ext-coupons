<?php

declare(strict_types=1);

namespace Igniter\Coupons;

use Igniter\Cart\Classes\CartManager;
use Igniter\Cart\Facades\Cart;
use Igniter\Cart\Models\Order;
use Igniter\Coupons\ApiResources\Coupons;
use Igniter\Coupons\Models\Actions\RedeemsCoupon;
use Igniter\Coupons\Models\Coupon;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Coupons\Models\Observers\CouponObserver;
use Igniter\Coupons\Models\Observers\OrderObserver;
use Igniter\Coupons\Models\Scopes\CouponScope;
use Igniter\Local\Facades\Location;
use Igniter\System\Classes\BaseExtension;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Override;

class Extension extends BaseExtension
{
    protected $observers = [
        Coupon::class => CouponObserver::class,
        Order::class => OrderObserver::class,
    ];

    protected array $scopes = [
        Coupon::class => CouponScope::class,
    ];

    #[Override]
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/coupons.php', 'igniter-coupons');
    }

    #[Override]
    public function boot(): void
    {
        Order::extend(function($model): void {
            $model->relation['hasMany']['coupon_history'] = [CouponHistory::class];
            $model->implement[] = RedeemsCoupon::class;
        });

        Event::listen('cart.added', function(): void {
            Coupon::query()
                ->whereIsEnabled()
                ->isAutoApplicable() // @phpstan-ignore method.notFound
                ->whereHasOrDoesntHaveLocation(Location::getId())
                ->each(function(Coupon $coupon): void {
                    $user = Auth::getUser();
                    $locationId = Location::getId();
                    $orderType = Location::orderType();
                    $orderDateTime = Location::orderDateTime();

                    if ($coupon->isValid($orderType, $orderDateTime, Cart::content(), $user, $locationId)) {
                        resolve(CartManager::class)->applyCouponCondition($coupon->code);
                    }
                });
        });

        Event::listen('payregister.paypalexpress.extendFields', function($payment, array &$fields, $order, $data): void {
            if ($coupon = $order->getOrderTotals()->firstWhere('code', 'coupon')) {
                $fields['purchase_units'][0]['amount']['breakdown']['discount'] = [
                    'currency_code' => $fields['purchase_units'][0]['amount']['currency_code'],
                    'value' => number_format($coupon->value, 2, '.', ''),
                ];
            }
        });

        Event::listen('igniter.checkout.afterSaveOrder', function($order): void {
            if ($couponTotal = $order->getOrderTotals()->firstWhere('code', 'coupon')) {
                $couponCode = Cart::getCondition('coupon')?->getMetaData('code');
                $order->logCouponHistory($couponTotal, is_string($couponCode) ? $couponCode : null);
            } else {
                // The coupon was removed before the order was saved again, release its reservation.
                CouponHistory::releaseForOrder($order);
            }
        });

        // Refuse payment, before the gateway is called, for an order whose coupon
        // reached its redemption limit through other paid orders.
        Event::listen('igniter.checkout.beforePayment', function($order): void {
            CouponHistory::ensureOrderCanRedeem($order);
        });

        Event::listen('admin.order.paymentProcessed', function($order): void {
            $order->redeemCoupon();
        });

        // Guest coupon history follows its order to the customer only once the customer
        // owns the order, after proving ownership of the email (see Customer::saveCustomerGuestOrder()),
        // never by email match alone when an (unverified) account is created.
        Event::listen('igniter.user.customerPasswordReset', function($customer): void {
            if ($customer instanceof Customer) {
                CouponHistory::claimForCustomer($customer);
            }
        });

        Event::listen(Login::class, function(Login $event): void {
            if ($event->user instanceof Customer) {
                CouponHistory::claimForCustomer($event->user);
            }
        });

        Relation::morphMap([
            'coupon_history' => CouponHistory::class,
            'coupons' => Coupon::class,
        ]);
    }

    public function registerApiResources(): array
    {
        return [
            'coupons' => [
                'controller' => Coupons::class,
                'name' => 'Coupons',
                'description' => 'An API resource for coupons',
                'actions' => [
                    'index:all', 'show:all', 'store:admin:admin', 'update:admin:admin', 'destroy:admin:admin',
                ],
                'permissions' => ['Admin.Coupons'],
            ],
        ];
    }

    public function registerCartConditions(): array
    {
        return [
            CartConditions\Coupon::class => [
                'name' => 'coupon',
                'label' => 'lang:igniter.coupons::default.text_coupon',
                'description' => 'lang:igniter.coupons::default.help_coupon_condition',
            ],
        ];
    }

    #[Override]
    public function registerPermissions(): array
    {
        return [
            'Admin.Coupons' => [
                'label' => 'igniter.coupons::default.permissions',
                'group' => 'igniter.cart::default.text_permission_order_group',
            ],
        ];
    }

    #[Override]
    public function registerNavigation(): array
    {
        return [
            'marketing' => [
                'child' => [
                    'coupons' => [
                        'priority' => 10,
                        'class' => 'coupons',
                        'href' => admin_url('igniter/coupons/coupons'),
                        'title' => lang('igniter.coupons::default.side_menu'),
                        'permission' => 'Admin.Coupons',
                    ],
                ],
            ],
        ];
    }
}
