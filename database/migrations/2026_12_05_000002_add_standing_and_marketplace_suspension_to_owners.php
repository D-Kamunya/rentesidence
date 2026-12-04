<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lapsed-plan grace → pause, and the admin marketplace suspension.
 *
 * owners.standing           active | grace | paused. A SNAPSHOT for list queries (House Hunt,
 *                           storefronts) that can't compute standing per row. Gates always compute it
 *                           live (OwnerStandingService); the daily `owner:standing` job and every
 *                           renewal refresh this column.
 * owners.standing_cycle     the plan end date the stamps below belong to. A new lapse (new end date)
 *                           starts a fresh cycle, so each message goes out exactly once per lapse.
 * owners.lapse_*_notified_at  when the grace-start / mid-grace / paused messages were sent.
 * owners.marketplace_suspended_*  the current admin suspension (null = not suspended). The full
 *                           history lives in marketplace_suspensions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            if (! Schema::hasColumn('owners', 'standing')) {
                $table->string('standing', 10)->default('active')->index();
                $table->dateTime('standing_cycle')->nullable();
                $table->dateTime('lapse_grace_notified_at')->nullable();
                $table->dateTime('lapse_midgrace_notified_at')->nullable();
                $table->dateTime('lapse_paused_notified_at')->nullable();
            }
            if (! Schema::hasColumn('owners', 'marketplace_suspended_at')) {
                $table->dateTime('marketplace_suspended_at')->nullable();
                $table->string('marketplace_suspended_reason', 500)->nullable();
                $table->unsignedBigInteger('marketplace_suspended_by')->nullable();
            }
        });

        if (! Schema::hasTable('marketplace_suspensions')) {
            Schema::create('marketplace_suspensions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('owner_user_id')->index();
                $table->string('action', 12); // suspended | lifted
                $table->string('reason', 500)->nullable();
                $table->unsignedBigInteger('admin_user_id')->nullable();
                $table->timestamps();
            });
        }

        // Admin-editable grace length (self-healing default; getOption falls back to 5 too).
        if (Schema::hasTable('settings') && ! DB::table('settings')->where('option_key', 'owner_lapse_grace_days')->exists()) {
            DB::table('settings')->insert(['option_key' => 'owner_lapse_grace_days', 'option_value' => '5', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_suspensions');
        Schema::table('owners', function (Blueprint $table) {
            foreach (['standing', 'standing_cycle', 'lapse_grace_notified_at', 'lapse_midgrace_notified_at', 'lapse_paused_notified_at',
                      'marketplace_suspended_at', 'marketplace_suspended_reason', 'marketplace_suspended_by'] as $c) {
                if (Schema::hasColumn('owners', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
