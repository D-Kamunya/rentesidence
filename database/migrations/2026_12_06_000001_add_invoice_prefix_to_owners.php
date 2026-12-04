<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The owner's own invoice-number prefix (null = made from the company name; see ownerInvoicePrefix()). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('owners', 'invoice_prefix')) {
            Schema::table('owners', function (Blueprint $table) {
                $table->string('invoice_prefix', 12)->nullable()->after('print_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('owners', 'invoice_prefix')) {
            Schema::table('owners', function (Blueprint $table) {
                $table->dropColumn('invoice_prefix');
            });
        }
    }
};
