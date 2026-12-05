<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Mark unit taken / hide from listing" (twin/placard sitting, 2026-12-05). A paused owner can't add
 * a tenant, so a unit filled offline would keep showing as vacant (a false listing is worse than a
 * hidden one). The owner hides it instead. Self-expiring: a forgotten flag never hides a unit
 * forever — it relists by itself on this date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_units', function (Blueprint $table) {
            if (! Schema::hasColumn('property_units', 'listing_hidden_until')) {
                $table->timestamp('listing_hidden_until')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('property_units', function (Blueprint $table) {
            if (Schema::hasColumn('property_units', 'listing_hidden_until')) {
                $table->dropColumn('listing_hidden_until');
            }
        });
    }
};
