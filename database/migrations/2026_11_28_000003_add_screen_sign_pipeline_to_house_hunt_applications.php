<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run F of the vacancy sitting — wires SCREENING + AGREEMENT e-sign into apply→convert.
 *
 *  • screening_lookup_id / screened_at — the owner's (metered) screening of this applicant,
 *    cached so re-viewing the card never re-charges.
 *  • tenant_id      — the DRAFT tenancy created at approval (activated when the agreement is signed).
 *  • created_user_id — set ONLY when approval minted a brand-new account, so a Drop can remove
 *    that account without ever touching a pre-existing person (e.g. a Tenant Helper who applied).
 *  • agreement_id   — the agreement auto-sent at approval; the sign hook finds the application by it.
 *  • approved_at / hold_expires_at — the unit is "Reserved" (no new applications) while the hold
 *    is live; a lapsed hold simply relists the unit — computed, no cron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('house_hunt_applications', 'screening_lookup_id')) {
                $table->unsignedBigInteger('screening_lookup_id')->nullable()->after('status');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'screened_at')) {
                $table->timestamp('screened_at')->nullable()->after('screening_lookup_id');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'tenant_id')) {
                $table->unsignedBigInteger('tenant_id')->nullable()->after('screened_at');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'created_user_id')) {
                $table->unsignedBigInteger('created_user_id')->nullable()->after('tenant_id');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'agreement_id')) {
                $table->unsignedBigInteger('agreement_id')->nullable()->index()->after('created_user_id');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('agreement_id');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'hold_expires_at')) {
                $table->timestamp('hold_expires_at')->nullable()->after('approved_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            foreach (['hold_expires_at', 'approved_at', 'agreement_id', 'created_user_id', 'tenant_id', 'screened_at', 'screening_lookup_id'] as $col) {
                if (Schema::hasColumn('house_hunt_applications', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
