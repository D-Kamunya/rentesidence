<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketplace recheck, pass 1 (2026-12-26).
 *  - product_order_items.unit_price: the price the buyer was charged per line, so a later price change
 *    can't move the commission or the receipt. Old lines stay null (they fall back to the product price).
 *  - products.deleted_at: deleting a product hides it from the shop but keeps it on past orders. A hard
 *    delete used to cascade into product_order_items, so a paid order lost its lines: the owner could no
 *    longer see it and its held money could never be paid out.
 *  - product_orders.refund_seller_agreed_at: the owner agreed to a refund (the admin still decides).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_order_items', 'unit_price')) {
            Schema::table('product_order_items', function (Blueprint $table) {
                $table->decimal('unit_price', 14, 2)->nullable()->after('quantity');
            });
        }
        if (! Schema::hasColumn('products', 'deleted_at')) {
            Schema::table('products', function (Blueprint $table) {
                $table->softDeletes();
            });
        }
        if (! Schema::hasColumn('product_orders', 'refund_seller_agreed_at')) {
            Schema::table('product_orders', function (Blueprint $table) {
                $table->timestamp('refund_seller_agreed_at')->nullable()->after('refund_status');
            });
        }
    }

    public function down(): void
    {
        foreach (['product_order_items' => 'unit_price', 'products' => 'deleted_at', 'product_orders' => 'refund_seller_agreed_at'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
