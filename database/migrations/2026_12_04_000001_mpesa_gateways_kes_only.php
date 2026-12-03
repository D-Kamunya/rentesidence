<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-Pesa settles in Kenyan Shillings only — the gateway settings already lock it to KES = 1.00 on
 * save. Older M-Pesa gateways can still carry extra currency rows from before that lock, which makes
 * checkout offer a pointless currency choice. Each M-Pesa gateway keeps exactly ONE currency: KES at
 * 1.00 (an existing KES row is kept; otherwise the first row becomes KES). Extra rows are soft-deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gateway_currencies') || ! Schema::hasTable('gateways')) {
            return;
        }
        $softDeletes = Schema::hasColumn('gateway_currencies', 'deleted_at');
        $gatewayIds = DB::table('gateways')->where('slug', 'mpesa')->pluck('id');

        foreach ($gatewayIds as $gid) {
            $rows = DB::table('gateway_currencies')->where('gateway_id', $gid)
                ->when($softDeletes, fn ($q) => $q->whereNull('deleted_at'))
                ->orderBy('id')->get();
            if ($rows->isEmpty()) {
                continue;
            }
            $keep = $rows->first(fn ($r) => strtoupper(trim((string) $r->currency)) === 'KES') ?? $rows->first();
            DB::table('gateway_currencies')->where('id', $keep->id)
                ->update(['currency' => 'KES', 'conversion_rate' => 1, 'updated_at' => now()]);

            $extra = $rows->where('id', '!=', $keep->id)->pluck('id');
            if ($extra->isNotEmpty()) {
                $softDeletes
                    ? DB::table('gateway_currencies')->whereIn('id', $extra)->update(['deleted_at' => now()])
                    : DB::table('gateway_currencies')->whereIn('id', $extra)->delete();
            }
        }
    }

    public function down(): void
    {
        // No-op: the extra M-Pesa currencies were invalid (M-Pesa is KES-only).
    }
};
