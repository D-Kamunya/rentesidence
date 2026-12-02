<?php

namespace Database\Seeders;

use App\Models\DemoPrepSection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Default DEMO-PREP guide (admin → Marketing → Demo Prep) — the sections that coach
 * affiliates through running a demo (checklist, walkthrough order, talking points,
 * objections, closing). Unseeded = a fresh deploy has no guidance for the demo phase.
 *
 * Sections are content → seeded here (self-healing, authoritative-once via
 * `demo_prep_seed_v1`; first run retires the pre-seed test rows). The old shared demo-account
 * credentials (demo_settings) were retired — the guided demo (/demo) is tokenless.
 */
class DemoPrepSeeder extends Seeder
{
    public function run(): void
    {
        // Free-first copy refresh runs INDEPENDENTLY of the authoritative-once sentinel so an
        // already-seeded install picks it up. Edit-safe: only rewrites a section still carrying the
        // pre-free-first trial copy (an admin-edited section no longer matches and is left alone).
        $this->patchDemoPrepFreeFirst();

        if (getOption('demo_prep_seed_v1')) {
            return;
        }

        $sections = require database_path('seeders/data/demo_prep_sections.php');
        $titles   = array_column($sections, 'title');

        DB::transaction(function () use ($sections, $titles) {
            foreach ($sections as $s) {
                DemoPrepSection::updateOrCreate(
                    ['title' => $s['title']],
                    ['content' => $s['content'], 'sort_order' => $s['sort_order'], 'is_active' => true]
                );
            }

            // Retire pre-seed test sections (their good siblings are seeded above).
            // Sentinel-guarded, so admin-created sections on later deploys are safe.
            DemoPrepSection::whereNotIn('title', $titles)->delete();
        });

        setOption('demo_prep_seed_v1', '1');
    }

    /**
     * Free-first: the demo close is now "set them up on Free" (trial optional), and the objection
     * responses no longer lean on "the trial period". Refreshes the two affected sections to the
     * canonical copy — but only where the live content still contains the pre-free-first signature
     * phrase, so an admin who has rewritten a section keeps their version. Idempotent + self-guarded.
     */
    private function patchDemoPrepFreeFirst(): void
    {
        if (getOption('demo_prep_free_first_v1')) {
            return;
        }

        $sections = collect(require database_path('seeders/data/demo_prep_sections.php'))->keyBy('title');

        // title => an old phrase that only the pre-free-first copy contains
        $signatures = [
            'How to Close the Demo'          => 'getting you a trial account',
            'Common Objections & Responses'  => 'The trial period is specifically',
        ];

        foreach ($signatures as $title => $oldPhrase) {
            $section = DemoPrepSection::where('title', $title)->first();
            if ($section && str_contains((string) $section->content, $oldPhrase) && isset($sections[$title])) {
                $section->content = $sections[$title]['content'];
                $section->save();
            }
        }

        setOption('demo_prep_free_first_v1', '1');
    }
}
