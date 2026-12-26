<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Payout follow-ups (ledger 2026-12-26).
 *
 * 1. product_orders.paid_at: when the money arrived (set once, at the null → HELD transition in
 *    CommissionService::holdOnPayment). The affiliate's recurring window is measured to this moment, not to
 *    the release days later: a sale made inside the window keeps its commission even if the buyer confirms
 *    after the window closes. Orders paid before this column existed fall back to created_at (an STK
 *    checkout is paid within minutes of being created).
 *
 * 2. Orders still HELD at deploy were paid before rates were frozen per line (migration 000030). Freeze them
 *    NOW at the current rates. The rate on the day they were paid was never recorded, so it can't be
 *    recovered; today's rate is what release would use anyway, and freezing it stops any later plan or
 *    category change from moving these sales. Live had no held orders when this was written (the shop has
 *    only had test orders), so this is expected to touch nothing there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_orders') && ! Schema::hasColumn('product_orders', 'paid_at')) {
            Schema::table('product_orders', function (Blueprint $t) {
                $t->timestamp('paid_at')->nullable()->after('settlement_status');
            });
        }

        if (! Schema::hasTable('product_order_items') || ! Schema::hasColumn('product_order_items', 'commission_rate')) {
            return;
        }
        try {
            $held = DB::table('product_orders')->where('settlement_status', 'held')->whereNull('deleted_at')
                ->whereExists(fn ($q) => $q->from('product_order_items')->whereColumn('product_order_items.product_order_id', 'product_orders.id')->whereNull('product_order_items.commission_rate'))
                ->pluck('id');
            $commissions = app(\App\Services\CommissionService::class);
            foreach (\App\Models\ProductOrder::whereIn('id', $held)->get() as $order) {
                $commissions->freezeRates($order);
            }
            if ($held->isNotEmpty()) {
                Log::notice('Held marketplace orders frozen at deploy-time rates', ['order_ids' => $held->all()]);
            }
        } catch (\Throwable $e) {
            // Never fail a deploy over this: an unfrozen held order still releases at the live rate.
            Log::error('Freezing held marketplace orders failed', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_orders', 'paid_at')) {
            Schema::table('product_orders', fn (Blueprint $t) => $t->dropColumn('paid_at'));
        }
    }
};
