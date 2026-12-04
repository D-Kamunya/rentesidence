<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-Pesa accounts say what they're FOR, so checkout picks the account and the tenant never has to.
 *  - label           short name the owner gives the account (tenants see it on "Paying to").
 *  - applies_to_all  true  = "All properties" (the default; every existing account becomes this,
 *                            so nothing changes for an owner with one account);
 *                    false = only the properties linked in mpesa_account_property.
 * Resolution rule (MpesaAccountResolver): an account scoped to a property beats the All-properties one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('mpesa_accounts', 'label')) {
                $table->string('label', 40)->nullable()->after('account_type');
            }
            if (! Schema::hasColumn('mpesa_accounts', 'applies_to_all')) {
                $table->boolean('applies_to_all')->default(true)->after('label');
            }
        });

        if (! Schema::hasTable('mpesa_account_property')) {
            Schema::create('mpesa_account_property', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('mpesa_account_id')->index();
                $table->unsignedBigInteger('property_id')->index();
                $table->unsignedBigInteger('owner_user_id')->index();
                $table->timestamps();
                $table->unique(['mpesa_account_id', 'property_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_account_property');
        Schema::table('mpesa_accounts', function (Blueprint $table) {
            if (Schema::hasColumn('mpesa_accounts', 'applies_to_all')) {
                $table->dropColumn('applies_to_all');
            }
            if (Schema::hasColumn('mpesa_accounts', 'label')) {
                $table->dropColumn('label');
            }
        });
    }
};
