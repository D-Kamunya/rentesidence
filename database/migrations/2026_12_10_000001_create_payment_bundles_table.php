<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-PIN pay-ahead bundle (2026-12-10): ONE M-Pesa STK for several of a tenant's unpaid invoices.
 * Each invoice keeps its own ordinary Order (receipts, billing month and the owner's
 * collected-vs-expected stay exactly as for a single payment); the bundle ties them to the one push.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_bundles')) {
            Schema::create('payment_bundles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');                    // who started it (tenant, or the instant-link payer's tenant user)
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('owner_user_id');
                $table->unsignedBigInteger('gateway_id');                 // fixed at checkout: platform rent gateway or the owner's own
                $table->unsignedBigInteger('mpesa_account_id')->nullable();
                $table->decimal('total', 14, 2);                           // server-recomputed sum of the invoices
                $table->unsignedSmallInteger('invoice_count');
                $table->tinyInteger('status')->default(0)->comment('0=pending, 1=paid, 2=cancelled, 3=needs review');
                $table->string('payment_id')->nullable()->index();         // the STK CheckoutRequestID
                $table->string('mpesa_transaction_code', 20)->nullable();
                $table->decimal('paid_amount', 14, 2)->nullable();         // what M-Pesa says was paid
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasColumn('orders', 'bundle_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedBigInteger('bundle_id')->nullable()->after('invoice_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'bundle_id')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('bundle_id'));
        }
        Schema::dropIfExists('payment_bundles');
    }
};
