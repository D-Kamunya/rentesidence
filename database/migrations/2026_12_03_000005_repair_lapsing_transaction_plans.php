<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Transaction plan must never lapse (it isn't paid per period). Plan records created before
 * 21 May 2026 went through the paid checkout and got a 30-day / 1-year end date. Extend every
 * ACTIVE Transaction plan whose end date is under 10 years away to 50 years from its start —
 * the same "active until cancelled" the plan page has given since then.
 *
 * Only ACTIVE rows are touched (history is left as it was). Rows are logged so the change is
 * traceable. down() is a no-op: the old short dates were the bug.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('owner_packages')) {
            return;
        }
        $rows = DB::table('owner_packages')
            ->where('pricing_model', 'transaction')
            ->where('status', 1)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '<', now()->addYears(10)))
            ->get(['id', 'user_id', 'start_date', 'end_date', 'created_at']);

        foreach ($rows as $r) {
            $start = $r->start_date ?: $r->created_at ?: now();
            $newEnd = Carbon::parse($start)->addDays(365 * 50);
            DB::table('owner_packages')->where('id', $r->id)->update(['end_date' => $newEnd, 'updated_at' => now()]);
            \Illuminate\Support\Facades\Log::info('Repaired lapsing Transaction plan', [
                'owner_package_id' => $r->id, 'user_id' => $r->user_id, 'old_end' => $r->end_date, 'new_end' => $newEnd->toDateTimeString(),
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally a no-op — the short end dates were the bug.
    }
};
