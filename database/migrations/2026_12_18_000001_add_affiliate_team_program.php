<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affiliate team program (sitting converged 2026-11-15, economics locked 2026-11-27).
 *
 *  - affiliates.recruited_by_affiliate_id: who brought this affiliate on (ONE level — the
 *    recruiter's own recruiter is never consulted). Set only when a brand-new account is
 *    created from a team link; never back-filled onto an existing/restored affiliate.
 *  - affiliate_applications.recruited_by_affiliate_id: carried from the team link until the
 *    application becomes an account (admin approve or invite auto-provision).
 *  - affiliate_commissions.parent_commission_id / recruit_affiliate_id: an override row points at
 *    the recruit's commission it was earned on, so it can reverse with it and be traced.
 *
 * Settings are planted only-if-absent; the program ships SWITCHED OFF (TEAM_PROGRAM_ENABLED=0)
 * until the one-page counsel sign-off lands — flip it in Admin → Settings → Affiliate Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliates', function (Blueprint $table) {
            if (! Schema::hasColumn('affiliates', 'recruited_by_affiliate_id')) {
                $table->unsignedBigInteger('recruited_by_affiliate_id')->nullable()->after('referral_code')->index();
                $table->timestamp('recruited_at')->nullable()->after('recruited_by_affiliate_id');
            }
        });

        Schema::table('affiliate_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('affiliate_applications', 'recruited_by_affiliate_id')) {
                $table->unsignedBigInteger('recruited_by_affiliate_id')->nullable()->after('source');
            }
        });

        Schema::table('affiliate_commissions', function (Blueprint $table) {
            if (! Schema::hasColumn('affiliate_commissions', 'parent_commission_id')) {
                $table->unsignedBigInteger('parent_commission_id')->nullable()->after('external_ref')->index();
                $table->unsignedBigInteger('recruit_affiliate_id')->nullable()->after('parent_commission_id')->index();
            }
        });

        foreach ([
            'TEAM_PROGRAM_ENABLED'   => 0,  // OFF until counsel sign-off
            'TEAM_OVERRIDE_RATE'     => 5,  // % of the recruit's commission, paid by us on top
            'TEAM_MIN_PAYING_OWNERS' => 1,  // paying owners a team lead must have to build/earn
            'TEAM_ACTIVE_DAYS'       => 60, // how recent rent/usage revenue must be to count as "paying"
        ] as $key => $value) {
            if (getOption($key, null) === null && ! \App\Models\Setting::where('option_key', $key)->exists()) {
                setOption($key, (string) $value);
            }
        }
    }

    public function down(): void
    {
        Schema::table('affiliate_commissions', function (Blueprint $table) {
            if (Schema::hasColumn('affiliate_commissions', 'parent_commission_id')) {
                $table->dropIndex(['parent_commission_id']);
                $table->dropIndex(['recruit_affiliate_id']);
                $table->dropColumn(['parent_commission_id', 'recruit_affiliate_id']);
            }
        });
        Schema::table('affiliate_applications', function (Blueprint $table) {
            if (Schema::hasColumn('affiliate_applications', 'recruited_by_affiliate_id')) {
                $table->dropColumn('recruited_by_affiliate_id');
            }
        });
        Schema::table('affiliates', function (Blueprint $table) {
            if (Schema::hasColumn('affiliates', 'recruited_by_affiliate_id')) {
                $table->dropIndex(['recruited_by_affiliate_id']);
                $table->dropColumn(['recruited_by_affiliate_id', 'recruited_at']);
            }
        });
    }
};
