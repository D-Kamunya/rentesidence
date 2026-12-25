<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two tiny tables so ops:snapshot can tell the truth:
 *  - ops_daily_counts: per-day counters (emails actually sent / suppressed). Counts only, no addresses.
 *  - ops_scheduled_runs: the last start / finish / exit code / failure / skip of each scheduled task.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_daily_counts')) {
            Schema::create('ops_daily_counts', function (Blueprint $t) {
                $t->id();
                $t->date('day');
                $t->string('metric', 40);
                $t->unsignedInteger('count')->default(0);
                $t->timestamps();
                $t->unique(['day', 'metric']);
            });
        }
        if (! Schema::hasTable('ops_scheduled_runs')) {
            Schema::create('ops_scheduled_runs', function (Blueprint $t) {
                $t->id();
                $t->string('task', 191)->unique();
                $t->string('expression', 60)->nullable();
                $t->timestamp('last_started_at')->nullable();
                $t->timestamp('last_finished_at')->nullable();
                $t->integer('last_exit_code')->nullable();
                $t->unsignedInteger('last_runtime_ms')->nullable();
                $t->timestamp('last_failed_at')->nullable();
                $t->string('last_error', 300)->nullable();
                $t->timestamp('last_skipped_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_scheduled_runs');
        Schema::dropIfExists('ops_daily_counts');
    }
};
