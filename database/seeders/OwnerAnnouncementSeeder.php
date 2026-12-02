<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Owner "What's new" announcements — PAUSED (decision 2026-12-02).
 *
 * With no owners on board yet, every announcement would greet a brand-new owner at sign-in as "new",
 * which confuses more than it helps. Existing owner announcements were switched off by migration
 * 2026_12_02_000007_pause_owner_feature_announcements. Resume when there are owners who'd notice a
 * change — add announcements back here (updateOrCreate by title, linking the KB article).
 *
 * Kept as an empty seeder because DatabaseSeeder still calls it.
 */
class OwnerAnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        // Intentionally empty while owner announcements are paused.
    }
}
