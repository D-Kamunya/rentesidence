<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-booking G2 — instant book.
 *
 *  • properties.instant_book            — per-property switch (OFF by default). Only turnable on when
 *                                         the owner's readiness checklist passes; re-checked on every
 *                                         booking, falling back to manual approval if anything broke.
 *  • owners.instant_book_screening      — auto-screen instant bookings from the owner's credits; an
 *                                         adverse result falls back to manual review. Off by default.
 *  • owners.instant_book_first_month    — 'prorate' | 'full' for the first rent on the move-in invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('properties') && ! Schema::hasColumn('properties', 'instant_book')) {
            Schema::table('properties', function (Blueprint $table) {
                $table->boolean('instant_book')->default(false);
            });
        }
        if (Schema::hasTable('owners')) {
            Schema::table('owners', function (Blueprint $table) {
                if (! Schema::hasColumn('owners', 'instant_book_screening')) {
                    $table->boolean('instant_book_screening')->default(false);
                }
                if (! Schema::hasColumn('owners', 'instant_book_first_month')) {
                    $table->string('instant_book_first_month', 10)->default('prorate');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('properties', 'instant_book')) {
            Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('instant_book'));
        }
        Schema::table('owners', function (Blueprint $table) {
            foreach (['instant_book_first_month', 'instant_book_screening'] as $col) {
                if (Schema::hasColumn('owners', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
