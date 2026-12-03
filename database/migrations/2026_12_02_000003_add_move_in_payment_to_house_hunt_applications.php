<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-booking (run G1): PAYMENT, not the signature, secures the unit.
 *
 *  • require_payment   — owner's choice at approval (default on): the tenancy activates only once the
 *                        move-in invoice (deposit + first rent) is paid.
 *  • first_month_mode  — 'prorate' | 'full' — how the first month's rent is charged on that invoice.
 *  • move_in_invoice_id — the move-in invoice raised at the payment stage; paying it activates.
 *  • paid_at           — when that invoice was paid (kept even if activation then needs the owner).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('house_hunt_applications', 'require_payment')) {
                $table->boolean('require_payment')->default(false)->after('hold_expires_at');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'first_month_mode')) {
                $table->string('first_month_mode', 10)->nullable()->after('require_payment');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'move_in_invoice_id')) {
                $table->unsignedBigInteger('move_in_invoice_id')->nullable()->index()->after('first_month_mode');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'paid_at')) {
                $table->timestamp('paid_at')->nullable()->after('move_in_invoice_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            foreach (['paid_at', 'move_in_invoice_id', 'first_month_mode', 'require_payment'] as $col) {
                if (Schema::hasColumn('house_hunt_applications', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
