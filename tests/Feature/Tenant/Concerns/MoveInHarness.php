<?php

namespace Tests\Feature\Tenant\Concerns;

use App\Models\HouseHuntApplication;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/** Shared in-memory schema + fixtures for the application → move-in → move-out money chain. */
trait MoveInHarness
{
    protected function schema(): void
    {
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable();
            $t->string('email')->nullable(); $t->string('contact_number')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedTinyInteger('role')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('properties', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('property_units', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable();
            $t->decimal('general_rent', 14, 2)->default(0); $t->unsignedTinyInteger('rent_type')->nullable();
            $t->integer('monthly_due_day')->nullable(); $t->integer('yearly_due_day')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenants', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('unit_id')->nullable();
            $t->unsignedTinyInteger('status')->nullable(); $t->date('lease_start_date')->nullable();
            $t->decimal('general_rent', 14, 2)->nullable(); $t->decimal('security_deposit', 14, 2)->nullable();
            $t->unsignedTinyInteger('security_deposit_type')->nullable(); $t->string('pay_token')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenant_details', function ($t) {
            $t->id(); $t->unsignedBigInteger('tenant_id'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('house_hunt_applications', function ($t) {
            $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable();
            $t->string('contact_number')->nullable(); $t->unsignedTinyInteger('status')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('created_user_id')->nullable();
            $t->unsignedBigInteger('agreement_id')->nullable(); $t->timestamp('approved_at')->nullable();
            $t->timestamp('hold_expires_at')->nullable(); $t->boolean('require_payment')->default(false);
            $t->string('first_month_mode', 10)->nullable(); $t->unsignedBigInteger('move_in_invoice_id')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoices', function ($t) {
            $t->id(); $t->string('name')->nullable(); $t->string('invoice_no')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->unsignedBigInteger('invoice_recurring_setting_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->string('month')->nullable(); $t->date('billing_period')->nullable(); $t->dateTime('due_date')->nullable();
            $t->string('payment_token')->nullable(); $t->timestamp('payment_token_expires_at')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->unsignedTinyInteger('status')->default(0); $t->timestamp('paid_at')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_items', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('description')->nullable(); $t->timestamps();
        });
        Schema::create('invoice_types', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name')->nullable();
            $t->decimal('tax', 8, 2)->default(0); $t->unsignedTinyInteger('status')->nullable(); $t->unsignedTinyInteger('is_default')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_recurring_settings', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('property_unit_id')->nullable(); $t->string('invoice_prefix')->nullable();
            $t->date('start_date')->nullable(); $t->unsignedTinyInteger('recurring_type')->nullable();
            $t->integer('cycle_day')->nullable(); $t->integer('due_day_after')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->unsignedTinyInteger('status')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('invoice_recurring_setting_items', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_recurring_setting_id'); $t->unsignedBigInteger('invoice_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('description')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tenant_deposits', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('property_unit_id')->nullable();
            $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedBigInteger('invoice_item_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0); $t->string('status')->nullable();
            $t->timestamp('held_at')->nullable(); $t->timestamp('released_at')->nullable(); $t->timestamps();
        });
        Schema::create('orders', function ($t) {
            $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->unsignedTinyInteger('payment_status')->default(0);
            // What the double-payment guard reads (InvoicePaymentGuard): the prompt's reference, its gateway, its bundle.
            $t->string('payment_id')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->unsignedBigInteger('bundle_id')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('agreements', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('tenant_user_id')->nullable();
            $t->string('status')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('notifications', function ($t) {
            $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable();
            $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable();
            $t->unsignedTinyInteger('status')->default(0); $t->timestamps();
        });
    }

    /** An approved application whose DRAFT tenancy is awaiting the signature (run F state). */
    protected function awaitingSignature(bool $requirePayment = true, string $firstMonth = 'prorate', string $leaseStart = '2026-12-16', float $deposit = 100): HouseHuntApplication
    {
        $user = User::create(['first_name' => 'Amina', 'last_name' => 'K', 'email' => 'amina@example.test',
            'contact_number' => '254700000111', 'owner_user_id' => $this->owner->id, 'role' => USER_ROLE_TENANT, 'status' => 1]);
        $tenant = Tenant::create([
            'user_id' => $user->id, 'owner_user_id' => $this->owner->id, 'property_id' => 1, 'unit_id' => 7,
            'status' => TENANT_STATUS_DRAFT, 'general_rent' => 30000, 'lease_start_date' => $leaseStart,
            'security_deposit' => $deposit, 'security_deposit_type' => TYPE_PERCENTAGE, // 100% = one month's rent
        ]);

        return HouseHuntApplication::create([
            'property_unit_id' => 7, 'user_id' => $user->id, 'first_name' => 'Amina', 'last_name' => 'K',
            'email' => 'amina@example.test', 'contact_number' => '254700000111',
            'status' => HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, 'tenant_id' => $tenant->id,
            'approved_at' => now(), 'hold_expires_at' => now()->addDays(7),
            'require_payment' => $requirePayment, 'first_month_mode' => $firstMonth,
        ]);
    }

}
