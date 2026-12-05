<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-pointable short codes for printed QRs + a scan counter (twin/placard sitting, 2026-12-05).
 * A plate carries /p/{code}, never a raw property route, so we can re-point it later (e.g. an owner
 * who leaves). Scans are stored only as a per-property, per-day COUNT — nothing about who scanned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            if (! Schema::hasColumn('properties', 'public_code')) {
                $table->string('public_code', 12)->nullable()->unique();
            }
        });

        if (! Schema::hasTable('property_page_scans')) {
            Schema::create('property_page_scans', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('property_id');
                $table->date('day');
                $table->unsignedInteger('scans')->default(0);
                $table->timestamps();
                $table->unique(['property_id', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('property_page_scans');
        Schema::table('properties', function (Blueprint $table) {
            if (Schema::hasColumn('properties', 'public_code')) {
                $table->dropUnique(['public_code']);
                $table->dropColumn('public_code');
            }
        });
    }
};
