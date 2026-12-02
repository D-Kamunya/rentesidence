<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('demo_invites', function (Blueprint $table) {
            $table->timestamp('revoked_at')->nullable()->after('completed_at');
            $table->timestamp('expires_at')->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('demo_invites', function (Blueprint $table) {
            $table->dropColumn(['revoked_at', 'expires_at']);
        });
    }
};
