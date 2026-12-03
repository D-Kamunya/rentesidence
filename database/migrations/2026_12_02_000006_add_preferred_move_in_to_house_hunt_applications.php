<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-booking: the applicant's preferred move-in date (optional, today … +90 days). It pre-fills the
 * lease start on manual approval and IS the lease start for an instant booking — so the first rent is
 * counted from the day they actually move in, not the day they applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('house_hunt_applications') && ! Schema::hasColumn('house_hunt_applications', 'preferred_move_in')) {
            Schema::table('house_hunt_applications', function (Blueprint $table) {
                $table->date('preferred_move_in')->nullable()->after('permanent_zip_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('house_hunt_applications', 'preferred_move_in')) {
            Schema::table('house_hunt_applications', fn (Blueprint $t) => $t->dropColumn('preferred_move_in'));
        }
    }
};
