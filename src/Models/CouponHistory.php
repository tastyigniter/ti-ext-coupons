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
use Illuminate\Support\Carbon;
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
class CouponHistory extends Model
{
    use HasCustomer;
    use HasFactory;
    use Switchable;

    /**
     * @var string The database table name
     */
    protected $table = 'igniter_coupons_history';

    /**
     * @var string The database table primary key
     */
    protected $primaryKey = 'coupon_history_id';

    public const int RESERVATION_MINUTES = 5;

    public $timestamps = true;

    protected $guarded = [];

    protected $appends = ['customer_name', 'order_total', 'date_used'];

    protected $casts = [
        'coupon_history_id' => 'integer',
        'coupon_id' => 'integer',
        'order_id' => 'integer',
        'customer_id' => 'integer',
        'min_total' => 'float',
        'amount' => 'float',
        'status' => 'boolean',
    ];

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

            if (!$couponHistory->status
                && $coupon instanceof Coupon
                && static::hasReachedRedemptionLimit($coupon, $couponHistory->customer_id, $couponHistory->order_id)
            ) {
                Log::warning('Coupon redemption limit exceeded, coupon history left unredeemed.', [
                    'coupon_id' => $coupon->getKey(),
                    'coupon_history_id' => $couponHistory->getKey(),
                    'order_id' => $couponHistory->order_id,
                    'customer_id' => $couponHistory->customer_id,
                ]);

                $couponHistory->fireSystemEvent('igniter.coupon.redemptionLimitExceeded', [$coupon]);

                return false;
            }

            $couponHistory->update([
                'status' => 1,
                'created_at' => now(),
            ]);

            $couponHistory->fireSystemEvent('admin.order.couponRedeemed');

            return true;
        }, 3);
    }

    /**
     * Determine whether the coupon's global or per-customer redemption limit is reached,
     * ignoring history rows that belong to the given order. When $countReserved is true,
     * unredeemed rows created within the reservation window also count towards the limits.
     */
    public static function hasReachedRedemptionLimit(
        Coupon $coupon,
        ?int $customerId,
        ?int $exceptOrderId,
        bool $countReserved = false,
    ): bool {
        $query = function() use ($coupon, $exceptOrderId, $countReserved) {
            return static::query()
                ->where('coupon_id', $coupon->getKey())
                ->when($exceptOrderId, fn($query) => $query->where(function($query) use ($exceptOrderId): void {
                    $query->whereNull('order_id')->orWhere('order_id', '<>', $exceptOrderId);
                }))
                ->where(function($query) use ($countReserved): void {
                    $query->where('status', '>=', 1);
                    if ($countReserved) {
                        $query->orWhere(function($query): void {
                            $query->where(fn($query) => $query->whereNull('status')->orWhere('status', '<', 1))
                                ->where('created_at', '>=', now()->subMinutes(static::RESERVATION_MINUTES));
                        });
                    }
                });
        };

        if ($coupon->redemptions && $query()->count() >= $coupon->redemptions) {
            return true;
        }

        return $customerId && $coupon->customer_redemptions
            && $query()->where('customer_id', $customerId)->count() >= $coupon->customer_redemptions;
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

        DB::transaction(function() use ($model, $coupon): void {
            // Lock the coupon row and re-check the limits, counting orders still awaiting
            // payment, so concurrent checkouts cannot reserve more than the limit allows.
            $lockedCoupon = Coupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first() ?? $coupon;

            throw_if(
                static::hasReachedRedemptionLimit($lockedCoupon, $model->customer_id, $model->order_id, countReserved: true),
                new ApplicationException(lang('igniter.cart::default.alert_coupon_maximum_reached')),
            );

            $model->save();
        }, 3);

        return $model;
    }
}
