<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pause owner "What's new" announcements (decision 2026-12-02). There are no owners on board yet, so
 * every announcement would land on a brand-new owner at sign-in as "new" — confusing, not helpful.
 * Owner-only announcements are switched OFF (not deleted — an admin can re-enable any of them later
 * from the admin announcements page). Affiliate and mixed-audience announcements are untouched.
 * OwnerAnnouncementSeeder no longer creates any, so re-seeding can't switch them back on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feature_announcements')) {
            DB::table('feature_announcements')
                ->where('audience', (string) USER_ROLE_OWNER)
                ->update(['is_active' => false, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: which announcements were live before is not recorded, and switching
        // them all back on blindly would resurrect ones an admin had deliberately turned off.
    }
};
