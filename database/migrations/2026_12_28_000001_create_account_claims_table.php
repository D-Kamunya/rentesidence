<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claim with consent (ledger 2026-12-28).
 *
 * An existing tenant account is linked to a landlord only with proof that its holder agrees: they were
 * logged in as it, or they tapped "Yes, this is me" on a link sent to the email and phone STORED on that
 * account (never to details someone typed). Each request is one row here.
 *
 *  - kind 'house_hunt': a guest applied with an email or phone that belongs to an account. The application
 *    waits; once confirmed it carries that account (house_hunt_applications.user_id + account_confirmed_at).
 *  - kind 'owner_add': a landlord typed the details of someone who already has an account (a Tenant Helper,
 *    or another landlord's moved-out tenant). The landlord finishes the whole wizard first (unit, rent,
 *    documents, first invoice); all of it is HELD here (`payload`, property_id/unit_id), never on the
 *    account. When the holder accepts, the tenancy is made ACTIVE in that unit and the first invoice is
 *    raised; if the unit was let meanwhile, it lands as a DRAFT for the landlord to finish.
 *    unit_id is a SOFT hold: other assignments warn the landlord, and going ahead withdraws the request.
 *  - status 'accepted' with no message sent: a link proved by logging in (recordLink), kept so the account
 *    stays the holder's own: the landlord can't change its name, email or phone, and deleting or discarding
 *    the tenancy never deletes the account.
 *
 * Only a sha256 of the token is stored; the plain token lives only in the message.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_claims')) {
            Schema::create('account_claims', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('owner_user_id');
                $t->string('kind', 20);
                $t->unsignedBigInteger('house_hunt_application_id')->nullable();
                $t->unsignedBigInteger('tenant_id')->nullable();
                $t->unsignedBigInteger('property_id')->nullable();
                $t->unsignedBigInteger('unit_id')->nullable();
                $t->json('payload')->nullable();
                $t->string('token_hash', 64)->unique();
                $t->string('status', 12)->default('pending');
                $t->timestamp('sent_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamp('responded_at')->nullable();
                $t->timestamps();

                $t->index(['user_id', 'status']);
                $t->index(['owner_user_id', 'status']);
                $t->index('house_hunt_application_id');
                $t->index(['unit_id', 'status']);
            });
        }

        if (Schema::hasTable('house_hunt_applications') && ! Schema::hasColumn('house_hunt_applications', 'account_confirmed_at')) {
            Schema::table('house_hunt_applications', function (Blueprint $t) {
                $t->timestamp('account_confirmed_at')->nullable()->after('user_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('house_hunt_applications', 'account_confirmed_at')) {
            Schema::table('house_hunt_applications', function (Blueprint $t) {
                $t->dropColumn('account_confirmed_at');
            });
        }
        Schema::dropIfExists('account_claims');
    }
};
