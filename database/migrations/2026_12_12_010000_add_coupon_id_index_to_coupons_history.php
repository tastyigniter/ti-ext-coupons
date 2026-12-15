<?php

declare(strict_types=1);

namespace Igniter\Coupons\Database\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redemption limits are checked with a locking read on the coupon's history rows.
 * Without an index on coupon_id that read scans, and locks, the whole table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('igniter_coupons_history', ['coupon_id'])) {
            return;
        }

        Schema::table('igniter_coupons_history', function(Blueprint $table): void {
            $table->index('coupon_id');
        });
    }
};
