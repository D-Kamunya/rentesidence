<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The application form's address fields became OPTIONAL in the vacancy form-trim pass
 * (HouseApplicationRequest: nullable), but house_hunt_applications was created with these
 * columns NOT NULL — so any application submitted without an address failed the INSERT with
 * SQLSTATE 23000 / 1048 "permanent_address cannot be null". Match the schema to the validation
 * (same fix as tenant_details, 2026_10_11_000002). Guarded/idempotent.
 */
return new class extends Migration
{
    private array $cols = [
        'permanent_address', 'permanent_country_id', 'permanent_state_id', 'permanent_city_id', 'permanent_zip_code',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('house_hunt_applications')) {
            return;
        }
        Schema::table('house_hunt_applications', function (Blueprint $table) {
            foreach ($this->cols as $col) {
                if (Schema::hasColumn('house_hunt_applications', $col)) {
                    $table->string($col)->nullable()->change();
                }
            }
        });
    }

    public function down(): void
    {
        // Not reverted — NOT NULL here was the bug; rows with null address values would block it.
    }
};
