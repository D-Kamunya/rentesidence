<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When rent starts billing for a tenancy, if later than its lease start (2026-12-28).
 *
 * "No charge this period" in the first-invoice choice, and an import's "this month already collected",
 * used to create nothing; the next 06:00 run then billed the full month anyway (it only skips a month
 * that already has a rent invoice). The run, the first-invoice offer and pay-ahead now all start at
 * the later of the lease start and this date (InvoiceRecurringService::billingStart).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenants', 'rent_bills_from')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->date('rent_bills_from')->nullable()->after('lease_start_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenants', 'rent_bills_from')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('rent_bills_from');
            });
        }
    }
};
