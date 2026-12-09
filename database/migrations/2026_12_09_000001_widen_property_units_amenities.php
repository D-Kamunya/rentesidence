<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit amenities became a tap checklist (2026-12-09): fourteen ticked labels plus the owner's own
 * words can pass 191 characters, so the comma list gets a text column. Same data, wider box.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_units', function (Blueprint $table) {
            $table->text('amenities')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('property_units', function (Blueprint $table) {
            $table->string('amenities', 191)->nullable()->change();
        });
    }
};
