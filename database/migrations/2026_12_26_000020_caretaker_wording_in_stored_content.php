<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Caretaker" everywhere users read it (user 2026-12-26; "Maintainer" stays a code name only).
 * Help-center articles and academy lessons already seeded on live still say "maintainer". Re-running
 * their seeders would overwrite any admin edits, so this rewrites only the EXACT shipped phrases:
 * an article or lesson an admin has since reworded no longer matches and is left alone. Re-runnable.
 */
return new class extends Migration
{
    /** table => [column => [old => new]] */
    private const PHRASES = [
        'kb_articles' => [
            'title' => ['Add a caretaker (maintainer)' => 'Add a caretaker'],
            'body'  => [
                'Maintenance & maintainers'                 => 'Maintenance & caretakers',
                'Maintenance &amp; maintainers'             => 'Maintenance &amp; caretakers',
                '<strong>caretaker (maintainer)</strong>'   => '<strong>caretaker</strong>',
                'Maintenance → Maintainers'                 => 'Maintenance → Caretakers',
            ],
        ],
        'academy_modules' => [
            'content' => [
                'Maintenance &amp; maintainers' => 'Maintenance &amp; caretakers',
                'Maintenance & maintainers'     => 'Maintenance & caretakers',
                'assign a caretaker/maintainer' => 'assign a caretaker',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::PHRASES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column => $pairs) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }
                foreach ($pairs as $old => $new) {
                    DB::table($table)->where($column, 'like', '%' . $old . '%')
                        ->update([$column => DB::raw('REPLACE(' . $column . ', ' . DB::getPdo()->quote($old) . ', ' . DB::getPdo()->quote($new) . ')')]);
                }
            }
        }
    }

    public function down(): void
    {
        // Wording only; nothing to undo.
    }
};
