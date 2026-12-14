<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mid-period plan changes (2026-12-14, PlanChangeService):
 *  - subscription_orders remember what kind of change was bought and, for a prorated upgrade, the
 *    renewal date it keeps — so whichever path activates the order (callback, reconciler, admin
 *    approval of a bank/cash/code payment) applies the same period;
 *  - scheduled_plan_changes holds a switch to Free/Transaction the owner chose to take effect when
 *    their paid period ends.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('subscription_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('subscription_orders', 'change_type')) {
                $table->string('change_type', 16)->nullable();          // new | renew | renew_into | upgrade
            }
            if (! Schema::hasColumn('subscription_orders', 'period_end_at')) {
                $table->dateTime('period_end_at')->nullable();          // upgrade: the renewal date it keeps
            }
            if (! Schema::hasColumn('subscription_orders', 'credit_amount')) {
                $table->decimal('credit_amount', 12, 2)->nullable();    // value of unused days credited
            }
        });

        if (! Schema::hasTable('scheduled_plan_changes')) {
            Schema::create('scheduled_plan_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('owner_user_id')->index();
                $table->unsignedBigInteger('package_id');               // the plan to move to
                $table->string('pricing_model', 16);                    // free | transaction
                $table->unsignedBigInteger('from_owner_package_id')->nullable();
                $table->dateTime('effective_at');                       // when the paid period ends
                $table->string('status', 12)->default('pending');       // pending | applied | cancelled
                $table->string('cancel_reason', 40)->nullable();        // owner | superseded | facility
                $table->dateTime('applied_at')->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'effective_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_plan_changes');
        Schema::table('subscription_orders', function (Blueprint $table) {
            foreach (['change_type', 'period_end_at', 'credit_amount'] as $col) {
                if (Schema::hasColumn('subscription_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
