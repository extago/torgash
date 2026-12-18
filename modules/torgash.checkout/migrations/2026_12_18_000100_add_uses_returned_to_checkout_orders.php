<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Has this order given its coupon's and promotions' uses back (OrderUses)?
 * Orders cancelled before this say "no", which is true: theirs stayed counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_checkout_orders', function (Blueprint $table) {
            $table->boolean('uses_returned')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('m_checkout_orders', function (Blueprint $table) {
            $table->dropColumn('uses_returned');
        });
    }
};
