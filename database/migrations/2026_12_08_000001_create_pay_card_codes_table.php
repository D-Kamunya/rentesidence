<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The inside PROPERTY pay card (tangibilization Part 2, 2026-12-07). A printed card / plate carries
 * /r/{code}, never a property id, so a code can be RE-POINTED (a collected plate goes to another
 * property) or switched off (property_id null → neutral "not active" page).
 *  - form:    print (owner self-print) · laminated (our cheap paid version) · plate (premium, earned)
 *  - paid_by: owner (theirs, stays with them) · centresidence (ours, collected + re-pointed if they leave)
 * Scans are a bare counter — nothing about who scanned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pay_card_codes')) {
            return;
        }
        Schema::create('pay_card_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 12)->unique();
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->string('form', 16)->default('print');
            $table->string('paid_by', 16)->default('owner');
            $table->unsignedInteger('scans')->default(0);
            $table->timestamp('last_scanned_at')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pay_card_codes');
    }
};
