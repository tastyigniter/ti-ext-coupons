<?php

declare(strict_types=1);

namespace Igniter\Coupons\Models;

use Igniter\Cart\Models\Order;
use Igniter\Flame\Database\Factories\HasFactory;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\System\Models\Concerns\Switchable;
use Igniter\User\Models\Concerns\HasCustomer;
use Igniter\User\Models\Customer;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Coupons History Model Class
 *
 * @property int $coupon_history_id
 * @property int $coupon_id
 * @property int|null $order_id
 * @property int|null $customer_id
 * @property string $code
 * @property float|null $min_total
 * @property float|null $amount
 * @property Carbon $created_at
 * @property bool $status
 * @property Carbon $updated_at
 * @property-read mixed $customer_name
 * @property  Order|null $order
 * @property  Customer|null $customer
 * @mixin Model
 */
#[Appends(['customer_name', 'order_total', 'date_used'])]
#[Unguarded]
#[Table(name: 'igniter_coupons_history', key: 'coupon_history_id')]
class CouponHistory extends Model
{
    use HasCustomer;
    use HasFactory;
    use Switchable;

    public $timestamps = true;

    public $relation = [
        'belongsTo' => [
            'customer' => Customer::class,
            'order' => Order::class,
            'coupon' => Coupon::class,
        ],
    ];

    protected array $queryModifierFilters = [
        'redeemed' => ['applyRedeemed', 'default' => true],
        'customer' => 'applyCustomer',
        'order_id' => 'whereOrderId',
    ];

    protected array $queryModifierSorts = [
        'created_at desc' => true, 'created_at asc',
    ];

    /**
     * Redeem the order's coupon history after payment. If the coupon's redemption limit
     * was reached by other paid orders in the meantime (for example a payment marked by
     * staff or a gateway webhook after the order's reservation was released), the paid
     * order still records the redemption so the coupon's usage stays accurate and no
     * further redemptions are allowed; a warning is logged and
     * `igniter.coupon.redemptionLimitExceeded` is fired so the order can be reviewed.
     * Returns false when there is nothing to redeem or the limit was exceeded.
     */
    public static function redeem($orderId): bool
    {
        return DB::transaction(function() use ($orderId): bool {
            /** @var null|CouponHistory $couponHistory */
            $couponHistory = static::query()->orderBy('created_at', 'desc')->firstWhere('order_id', $orderId);
            if (is_null($couponHistory)) {
                return false;
            }

            /** @var null|Coupon $coupon */
            $coupon = Coupon::query()->whereKey($couponHistory->coupon_id)->lockForUpdate()->first();

            static::query()
                ->where('order_id', $orderId)
                ->where('coupon_history_id', '<>', $couponHistory->coupon_history_id)
                ->delete();

            $limitExceeded = !$couponHistory->status
                && $coupon instanceof Coupon
                && static::hasReachedRedemptionLimit($coupon, $couponHistory->customer_id, $couponHistory->order_id);

            $couponHistory->update([
                'status' => 1,
                'created_at' => now(),
            ]);

            if ($limitExceeded) {
                Log::warning('Coupon redemption limit exceeded by a paid order, review the order discount.', [
                    'coupon_id' => $coupon->getKey(),
                    'coupon_history_id' => $couponHistory->getKey(),
                    'order_id' => $couponHistory->order_id,
                    'customer_id' => $couponHistory->customer_id,
                ]);

                $couponHistory->fireSystemEvent('igniter.coupon.redemptionLimitExceeded', [$coupon]);

                return false;
            }

            $couponHistory->fireSystemEvent('admin.order.couponRedeemed');

            return true;
        }, 3);
    }

    /**
     * Refuse to take payment for an order whose coupon can no longer be redeemed,
     * because other paid orders reached the coupon's global or per-customer limit,
     * or because the coupon is limited per customer and the order is a guest order.
     *
     * @throws ApplicationException
     */
    public static function ensureOrderCanRedeem(Order $order): void
    {
        /** @var null|CouponHistory $couponHistory */
        $couponHistory = static::query()->orderBy('created_at', 'desc')->firstWhere('order_id', $order->getKey());
        if (is_null($couponHistory) || $couponHistory->status) {
            return;
        }

        // Once the order's own reservation has expired, checkouts still holding one come first
        $timeout = static::reservationTimeout();
        $reservationExpired = $timeout > 0 && $couponHistory->created_at->lessThan(now()->subMinutes($timeout));

        DB::transaction(function() use ($couponHistory, $reservationExpired): void {
            $coupon = Coupon::query()->whereKey($couponHistory->coupon_id)->lockForUpdate()->first();

            throw_if(
                $coupon instanceof Coupon && !$couponHistory->customer_id && $coupon->requiresCustomerForRedemption(),
                new ApplicationException(lang('igniter.coupons::default.alert_coupon_customer_limit_login_required')),
            );

            throw_if(
                $coupon instanceof Coupon
                && static::hasReachedRedemptionLimit($coupon, $couponHistory->customer_id, $couponHistory->order_id, countReserved: $reservationExpired),
                new ApplicationException(lang('igniter.cart::default.alert_coupon_maximum_reached')),
            );
        }, 3);
    }

    /**
     * Assign unowned coupon history to the customer who owns its order. Orders are only
     * assigned to a customer once they prove ownership of the order email, so matching
     * on the order's owner, never on the email, keeps guest history from being taken over.
     */
    public static function claimForCustomer(Customer $customer): int
    {
        if (!$customer->getKey()) {
            return 0;
        }

        return static::query()
            ->whereIn('order_id', Order::query()->select('order_id')->where('customer_id', $customer->getKey()))
            ->where(fn($query) => $query->whereNull('customer_id')->orWhere('customer_id', 0))
            ->update(['customer_id' => $customer->getKey()]);
    }

    /**
     * Delete the order's unredeemed coupon history, when the coupon was removed from the order.
     */
    public static function releaseForOrder(Order $order): void
    {
        static::query()
            ->where('order_id', $order->getKey())
            ->where(fn($query) => $query->whereNull('status')->orWhere('status', '<', 1))
            ->delete();
    }

    /**
     * Determine whether the coupon's global or per-customer redemption limit is reached,
     * ignoring history rows that belong to the given order. When $countReserved is true,
     * unredeemed rows of orders that are still awaiting payment also count towards the
     * limits, unless the order is canceled or the reservation timeout has passed.
     *
     * Call this while holding a lock on the coupon row. The history rows are read with a
     * locking read, so the counts include rows committed by concurrent checkouts even
     * when the surrounding transaction already holds an older consistent snapshot.
     */
    public static function hasReachedRedemptionLimit(
        Coupon $coupon,
        ?int $customerId,
        ?int $exceptOrderId,
        bool $countReserved = false,
    ): bool {
        $query = fn() => static::query()
            ->where('coupon_id', $coupon->getKey())
            ->when($exceptOrderId, fn($query) => $query->where(function($query) use ($exceptOrderId): void {
                $query->whereNull('order_id')->orWhere('order_id', '<>', $exceptOrderId);
            }))
            ->sharedLock();

        $checksCustomer = $customerId && $coupon->customer_redemptions;
        if (!$coupon->redemptions && !$checksCustomer) {
            return false;
        }

        // Customer ids of the unredeemed history of orders still awaiting payment.
        $reserved = $countReserved
            ? static::reservedCustomerIds(
                $query()->where(fn($query) => $query->whereNull('status')->orWhere('status', '<', 1))
                    ->get(['coupon_history_id', 'order_id', 'customer_id', 'created_at']),
            )
            : collect();

        if ($coupon->redemptions
            && $query()->where('status', '>=', 1)->count() + $reserved->count() >= $coupon->redemptions
        ) {
            return true;
        }

        return $checksCustomer
            && $query()->where('status', '>=', 1)->where('customer_id', $customerId)->count()
            + $reserved->filter(fn($reservedCustomerId): bool => $reservedCustomerId === $customerId)->count()
            >= $coupon->customer_redemptions;
    }

    /**
     * The customer ids of unredeemed history that still reserves the coupon, one per
     * order. History of a canceled order, or older than the reservation timeout, no
     * longer reserves the coupon.
     *
     * @param iterable<int, CouponHistory> $histories
     * @return Collection<int, int|null>
     */
    protected static function reservedCustomerIds(iterable $histories): Collection
    {
        $timeout = static::reservationTimeout();
        $histories = collect($histories)
            ->when($timeout > 0, fn(Collection $histories): Collection => $histories->filter(
                fn(CouponHistory $history): bool => $history->created_at->greaterThanOrEqualTo(now()->subMinutes($timeout)),
            ))
            // A checkout saved more than once reserves the coupon once
            ->unique(fn(CouponHistory $history): string => $history->order_id ? 'order:'.$history->order_id : 'history:'.$history->getKey());

        $orderIds = $histories->pluck('order_id')->filter()->unique()->values();
        $canceledStatusId = setting('canceled_order_status');

        $canceledOrderIds = $orderIds->isNotEmpty() && $canceledStatusId
            ? Order::query()
                ->whereIn('order_id', $orderIds->all())
                ->where('status_id', $canceledStatusId)
                ->pluck('order_id')
                ->map(fn($orderId): int => (int)$orderId)
                ->all()
            : [];

        return $histories
            ->reject(fn(CouponHistory $history): bool => in_array($history->order_id, $canceledOrderIds, true))
            ->map(fn(CouponHistory $history): ?int => $history->customer_id)
            ->values();
    }

    /**
     * Minutes an unpaid checkout holds its coupon use. Once expired, the use is
     * available to other checkouts and the order is refused at payment if the
     * coupon has reached its limit by then. 0 holds it until the order is canceled.
     */
    public static function reservationTimeout(): int
    {
        return max(0, (int)config('igniter-coupons.reservationTimeout', 5));
    }

    public function getCustomerNameAttribute($value): ?string
    {
        return ($this->customer && $this->customer->exists) ? $this->customer->full_name : $value;
    }

    public function getOrderTotalAttribute($value): ?float
    {
        return $this->order?->order_total;
    }

    public function getDateUsedAttribute($value): string
    {
        return day_elapsed($this->created_at);
    }

    public function scopeApplyRedeemed($query)
    {
        return $query->where('status', '>=', 1);
    }

    public function touchStatus(): bool
    {
        $this->status = $this->status < 1;

        return $this->save();
    }

    /**
     * @param object $couponTotal
     * @param Order $order
     */
    public static function createHistory($couponTotal, $order, ?string $couponCode = null): ?self
    {
        if ((string)$couponCode === '') {
            $couponCode = $couponTotal->code;
            if ($couponCode === 'coupon' && str_contains((string)$couponTotal->title, '[')) {
                $couponCode = str_after(str_before($couponTotal->title, ']'), '[');
            }
        }

        /** @var null|Coupon $coupon */
        $coupon = Coupon::firstWhere('code', $couponCode);
        if (is_null($coupon)) {
            return null;
        }

        $model = new static;
        $model->order_id = $order->getKey();
        $model->customer_id = $order->customer ? $order->customer->getKey() : null;
        $model->coupon_id = $coupon->coupon_id;
        $model->code = $coupon->code;
        $model->amount = $couponTotal->value;
        $model->min_total = $coupon->min_total;

        if ($model->fireSystemEvent('couponHistory.beforeAddHistory', [$couponTotal, $order->customer, $coupon]) === false) {
            return null;
        }

        DB::transaction(function() use ($model, $coupon, $order): void {
            // Lock the coupon row and re-check the limits, counting orders still awaiting
            // payment, so concurrent or later checkouts cannot reserve more than the limit allows.
            $lockedCoupon = Coupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first() ?? $coupon;

            // Count the customer's claimed guest orders towards the per-customer limit.
            if ($order->customer instanceof Customer) {
                static::claimForCustomer($order->customer);
            }

            // A guest order cannot be counted against a per-customer limit
            throw_if(
                !$model->customer_id && $lockedCoupon->requiresCustomerForRedemption(),
                new ApplicationException(lang('igniter.coupons::default.alert_coupon_customer_limit_login_required')),
            );

            throw_if(
                static::hasReachedRedemptionLimit($lockedCoupon, $model->customer_id, $model->order_id, countReserved: true),
                new ApplicationException(lang('igniter.cart::default.alert_coupon_maximum_reached')),
            );

            // The order's earlier checkout attempts no longer reserve the coupon
            static::releaseForOrder($order);

            $model->save();
        }, 3);

        return $model;
    }

    protected function casts(): array
    {
        return [
            'coupon_history_id' => 'integer',
            'coupon_id' => 'integer',
            'order_id' => 'integer',
            'customer_id' => 'integer',
            'min_total' => 'float',
            'amount' => 'float',
            'status' => 'boolean',
        ];
    }
}
