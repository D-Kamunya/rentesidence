<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly Rental Income (MRI) reports — one per owner per month, built from residential rent
 * actually RECEIVED. The owner files on iTax themselves; we prepare, remind and keep the history.
 *
 *  • owners.mri_auto              — prepare + send the report automatically each month (default on).
 *  • owners.mri_accountant_email  — optional copy for whoever files for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('owners')) {
            Schema::table('owners', function (Blueprint $table) {
                if (! Schema::hasColumn('owners', 'mri_auto')) {
                    $table->boolean('mri_auto')->default(true);
                }
                if (! Schema::hasColumn('owners', 'mri_accountant_email')) {
                    $table->string('mri_accountant_email')->nullable();
                }
            });
        }

        if (! Schema::hasTable('mri_reports')) {
            Schema::create('mri_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('owner_user_id')->index();
                $table->date('period');                         // first day of the month reported
                $table->decimal('gross_rent', 14, 2)->default(0);
                $table->decimal('tax_rate', 5, 2);              // rate used when prepared (config)
                $table->decimal('tax_due', 14, 2)->default(0);
                $table->unsignedInteger('payments_count')->default(0);
                $table->unsignedInteger('units_count')->default(0);
                $table->date('due_date');
                $table->timestamp('prepared_at')->nullable();
                $table->timestamp('notified_at')->nullable();
                $table->timestamp('reminded_at')->nullable();
                $table->timestamp('filed_at')->nullable();
                $table->string('filed_reference', 100)->nullable();
                $table->timestamps();
                $table->unique(['owner_user_id', 'period']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mri_reports');
        Schema::table('owners', function (Blueprint $table) {
            foreach (['mri_accountant_email', 'mri_auto'] as $col) {
                if (Schema::hasColumn('owners', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
