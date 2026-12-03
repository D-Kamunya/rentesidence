<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affordable Housing Levy on gross rental income (KRA's 2026 MRI brochure mentions 1.5%) — kept as
 * its own line, at the rate in force when the report was prepared. 0 = not applied (admin setting).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mri_reports')) {
            Schema::table('mri_reports', function (Blueprint $table) {
                if (! Schema::hasColumn('mri_reports', 'levy_rate')) {
                    $table->decimal('levy_rate', 5, 2)->default(0)->after('tax_due');
                }
                if (! Schema::hasColumn('mri_reports', 'levy_due')) {
                    $table->decimal('levy_due', 14, 2)->default(0)->after('levy_rate');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('mri_reports', function (Blueprint $table) {
            foreach (['levy_due', 'levy_rate'] as $col) {
                if (Schema::hasColumn('mri_reports', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
