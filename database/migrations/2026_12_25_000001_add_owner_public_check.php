<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-up protection (user, 2026-12-25).
 *
 *  - owners.signup_source: 'self' for an owner who signed up on the website; null for every owner an
 *    admin, an affiliate or an invite created (those were vetted by a person already).
 *  - owners.public_verified_at / public_verified_by: when an admin checked a self-signed owner, so their
 *    homes may appear publicly (House Hunt, storefront, applications, alerts). Null = waiting.
 *  - tenant_imports.invites_held: the import's invites held for that reason (so its progress still completes).
 *  - users.credentials_held_at: a tenant login held back because their landlord signed up on the
 *    website and hasn't confirmed their email yet. Sent automatically once they confirm or are checked.
 *
 * NOTHING CHANGES FOR ANYONE ALREADY HERE: every existing owner is marked checked, so no home disappears.
 * Settings are planted only if absent: the check is ON; logins sent before email confirmation = 5.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            if (! Schema::hasColumn('owners', 'signup_source')) {
                $table->string('signup_source', 20)->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('owners', 'public_verified_at')) {
                $table->timestamp('public_verified_at')->nullable()->after('signup_source')->index();
                $table->unsignedBigInteger('public_verified_by')->nullable()->after('public_verified_at');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'credentials_held_at')) {
                $table->timestamp('credentials_held_at')->nullable();
            }
        });

        // A tenant import's held invites count toward its progress, shown apart from sent / failed.
        if (Schema::hasTable('tenant_imports')) {
            Schema::table('tenant_imports', function (Blueprint $table) {
                if (! Schema::hasColumn('tenant_imports', 'invites_held')) {
                    $table->unsignedInteger('invites_held')->default(0)->after('invites_failed');
                }
            });
        }

        // Everyone already on the system keeps exactly what they have today.
        DB::table('owners')->whereNull('public_verified_at')->update(['public_verified_at' => now()]);

        foreach (['owner_public_check' => 1, 'owner_public_check_warn_hours' => 4, 'owner_public_check_alert_hours' => 24, 'unconfirmed_owner_login_sends' => 5] as $key => $value) {
            if (getOption($key, null) === null && ! \App\Models\Setting::where('option_key', $key)->exists()) {
                setOption($key, (string) $value);
            }
        }
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            foreach (['public_verified_by', 'public_verified_at', 'signup_source'] as $col) {
                if (Schema::hasColumn('owners', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'credentials_held_at')) {
                $table->dropColumn('credentials_held_at');
            }
        });
        if (Schema::hasTable('tenant_imports') && Schema::hasColumn('tenant_imports', 'invites_held')) {
            Schema::table('tenant_imports', fn (Blueprint $table) => $table->dropColumn('invites_held'));
        }
    }
};
