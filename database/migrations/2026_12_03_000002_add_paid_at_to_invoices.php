<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * invoices.paid_at — WHEN the money was received. Rental income tax (MRI) is charged on rent
 * RECEIVED in a month, so the month an invoice was paid matters, not the month it was billed.
 * Set going forward by the Invoice model when status becomes PAID. Backfilled for existing paid
 * invoices from their paid payment (order) time, else the invoice's own last update.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }
        if (! Schema::hasColumn('invoices', 'paid_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable()->index()->after('status');
            });
        }

        // Backfill, in chunks: a paid order's time is the best record of when money arrived.
        DB::table('invoices')->where('status', INVOICE_STATUS_PAID)->whereNull('paid_at')
            ->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $inv) {
                    $orderTime = $inv->order_id
                        ? DB::table('orders')->where('id', $inv->order_id)->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->value('updated_at')
                        : null;
                    DB::table('invoices')->where('id', $inv->id)->update(['paid_at' => $orderTime ?: ($inv->updated_at ?: $inv->created_at)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoices', 'paid_at')) {
            Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('paid_at'));
        }
    }
};
