<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the owner puts on the property's public page (twin-page spec, 2026-12-05): a features
 * checklist (+ free "other"), house rules, and who house-hunters may contact. public_contact:
 * owner (default) | caretaker | none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            if (! Schema::hasColumn('properties', 'features')) {
                $table->text('features')->nullable();
            }
            if (! Schema::hasColumn('properties', 'features_other')) {
                $table->string('features_other', 300)->nullable();
            }
            if (! Schema::hasColumn('properties', 'house_rules')) {
                $table->text('house_rules')->nullable();
            }
            if (! Schema::hasColumn('properties', 'public_contact')) {
                $table->string('public_contact', 12)->default('owner');
            }
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            foreach (['public_contact', 'house_rules', 'features_other', 'features'] as $col) {
                if (Schema::hasColumn('properties', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
