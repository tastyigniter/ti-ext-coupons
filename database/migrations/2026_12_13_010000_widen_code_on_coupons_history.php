<?php

declare(strict_types=1);

namespace Igniter\Coupons\Database\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coupon codes were widened to 255 characters, but the history kept 15.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('igniter_coupons_history', function(Blueprint $table): void {
            $table->string('code')->change();
        });
    }
};
