<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-booking G2 — ONE owner-level deposit policy, written into every unit (no unit/owner drift).
 *
 *  • deposit_policy        — one_month | months | percentage | fixed | none (NULL = not set yet:
 *                            unit deposits stay editable per unit, the legacy behaviour).
 *  • deposit_policy_value  — N for months, the % for percentage, the amount for fixed.
 *  • deposit_policy_set_at — when it was last saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('owners')) {
            return;
        }
        Schema::table('owners', function (Blueprint $table) {
            if (! Schema::hasColumn('owners', 'deposit_policy')) {
                $table->string('deposit_policy', 20)->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('owners', 'deposit_policy_value')) {
                $table->decimal('deposit_policy_value', 12, 2)->nullable()->after('deposit_policy');
            }
            if (! Schema::hasColumn('owners', 'deposit_policy_set_at')) {
                $table->timestamp('deposit_policy_set_at')->nullable()->after('deposit_policy_value');
            }
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            foreach (['deposit_policy_set_at', 'deposit_policy_value', 'deposit_policy'] as $col) {
                if (Schema::hasColumn('owners', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
