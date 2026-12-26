<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace money sweep (2026-12-26).
 *  - product_orders.payer_phone: the number the M-Pesa prompt went to (its PIN approved the payment), so a
 *    refund goes back to the number that paid, not whatever is on the buyer's account.
 *  - product_order_items.commission_rate / affiliate_rate: the rates frozen when the payment arrived, so the
 *    payout at release follows the terms of the sale, not the owner's plan (or the product's category, or an
 *    admin's category rate) on the day the buyer confirmed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_orders') && ! Schema::hasColumn('product_orders', 'payer_phone')) {
            Schema::table('product_orders', function (Blueprint $t) {
                $t->string('payer_phone', 32)->nullable()->after('user_id');
            });
        }
        if (Schema::hasTable('product_order_items')) {
            Schema::table('product_order_items', function (Blueprint $t) {
                if (! Schema::hasColumn('product_order_items', 'commission_rate')) {
                    $t->decimal('commission_rate', 6, 3)->nullable(); // our % of the line
                }
                if (! Schema::hasColumn('product_order_items', 'affiliate_rate')) {
                    $t->decimal('affiliate_rate', 6, 3)->nullable();  // the affiliate's % of our commission on the line
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_orders', 'payer_phone')) {
            Schema::table('product_orders', fn (Blueprint $t) => $t->dropColumn('payer_phone'));
        }
        foreach (['commission_rate', 'affiliate_rate'] as $c) {
            if (Schema::hasColumn('product_order_items', $c)) {
                Schema::table('product_order_items', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
