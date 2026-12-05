<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Applications keep coming in while an owner is paused (twin/placard sitting, 2026-12-05).
 *  • source — where the applicant applied: 'storefront' (the gate QR / shared vacancy link) or
 *    'house_hunt'. INTERNAL ONLY (placard economics); never shown to the owner per applicant.
 *  • similar_homes_opt_in — the applicant ticked "tell me about similar homes if this one doesn't
 *    work out". Marketing consent; service emails about their own application don't need it.
 *  • similar_homes_sent_at — the one-off "still waiting? here are similar homes" email went out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('house_hunt_applications', 'source')) {
                $table->string('source', 20)->nullable()->after('status');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'similar_homes_opt_in')) {
                $table->boolean('similar_homes_opt_in')->default(false)->after('source');
            }
            if (! Schema::hasColumn('house_hunt_applications', 'similar_homes_sent_at')) {
                $table->timestamp('similar_homes_sent_at')->nullable()->after('similar_homes_opt_in');
            }
        });
    }

    public function down(): void
    {
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            foreach (['similar_homes_sent_at', 'similar_homes_opt_in', 'source'] as $col) {
                if (Schema::hasColumn('house_hunt_applications', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
