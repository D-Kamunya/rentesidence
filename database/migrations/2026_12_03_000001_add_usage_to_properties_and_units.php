<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a property is USED for — it decides its tax treatment (Kenya): residential rent → Monthly
 * Rental Income (MRI) report; commercial rent → eTIMS invoicing (later).
 *
 *  • properties.usage     — residential | commercial | mixed (default residential; existing rows too).
 *  • property_units.usage — NULL = follow the property; residential | commercial to override
 *                           (a mixed building: shops downstairs, flats upstairs).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('properties') && ! Schema::hasColumn('properties', 'usage')) {
            Schema::table('properties', function (Blueprint $table) {
                $table->string('usage', 12)->default('residential')->after('property_type');
            });
        }
        if (Schema::hasTable('property_units') && ! Schema::hasColumn('property_units', 'usage')) {
            Schema::table('property_units', function (Blueprint $table) {
                $table->string('usage', 12)->nullable()->after('property_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('property_units', 'usage')) {
            Schema::table('property_units', fn (Blueprint $t) => $t->dropColumn('usage'));
        }
        if (Schema::hasColumn('properties', 'usage')) {
            Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('usage'));
        }
    }
};
