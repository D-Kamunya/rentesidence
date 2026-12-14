<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per pending payment the reconciler has asked a provider about: how often, what it last
 * heard, how it ended, and whether an admin was alerted. The audit trail for "why did this
 * payment settle without a callback?" and the guard that alerts only once.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('payment_reconciliations')) {
            return;
        }
        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('source', 24);                  // ReconcileSource key: rent, bundle, product, subscription, credit…
            $table->unsignedBigInteger('source_id');
            $table->string('gateway', 24);
            $table->string('reference', 120);              // provider's payment id (STK CheckoutRequestID)
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_state', 12)->nullable();  // paid | failed | pending | unknown
            $table->string('last_code', 40)->nullable();
            $table->string('last_description', 255)->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->string('outcome', 12)->nullable();     // settled | already | failed | gave_up
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'source_id']);
            $table->index('outcome');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
    }
};
