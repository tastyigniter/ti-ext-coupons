<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Coupon reservation timeout
    |--------------------------------------------------------------------------
    |
    | A coupon with a redemption limit is reserved when the checkout is saved.
    | Reservations of orders still unpaid after this many minutes no longer
    | count towards the limit, and such an order is refused at payment if the
    | coupon reached its limit in the meantime. Set to 0 to hold reservations
    | until the order is canceled.
    |
    */

    'reservationTimeout' => 5,
];
