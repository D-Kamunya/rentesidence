<?php

namespace App\Services;

use App\Models\Owner;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin suspension of an owner's marketplace (e.g. reported for breaking the marketplace rules).
 *
 *  - Closes the shop through the same gate as a paused account (OwnerStandingService::marketplaceBlock):
 *    tenants see a neutral "unavailable", checkout refuses, the owner can't add or change products.
 *  - Unlike the pause it does NOT lift on renewal — only an admin lifts it.
 *  - Orders already paid still complete or refund (buyers' money is never stranded) and the owner's
 *    earned wallet balance stays withdrawable. Holding payouts for fraud would be a separate,
 *    explicit admin action (not built).
 *  - Every suspend/lift is recorded in marketplace_suspensions (who, when, why) and the owner is told.
 */
class MarketplaceSuspensionService
{
    public function __construct(private OwnerStandingNotifier $notifier)
    {
    }

    public function suspend(int $ownerUserId, string $reason, int $adminUserId): void
    {
        $reason = trim($reason);
        DB::transaction(function () use ($ownerUserId, $reason, $adminUserId) {
            $owner = Owner::firstOrCreate(['user_id' => $ownerUserId]);
            $owner->forceFill([
                'marketplace_suspended_at'     => now(),
                'marketplace_suspended_reason' => mb_substr($reason, 0, 500),
                'marketplace_suspended_by'     => $adminUserId,
            ])->save();
            DB::table('marketplace_suspensions')->insert([
                'owner_user_id' => $ownerUserId, 'action' => 'suspended', 'reason' => mb_substr($reason, 0, 500),
                'admin_user_id' => $adminUserId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        Log::info('Marketplace suspended', ['owner' => $ownerUserId, 'admin' => $adminUserId, 'reason' => $reason]);

        if ($user = User::find($ownerUserId)) {
            $this->notifier->marketplaceSuspended($user, $reason);
        }
    }

    public function lift(int $ownerUserId, int $adminUserId, ?string $note = null): void
    {
        DB::transaction(function () use ($ownerUserId, $adminUserId, $note) {
            Owner::where('user_id', $ownerUserId)->update([
                'marketplace_suspended_at' => null, 'marketplace_suspended_reason' => null, 'marketplace_suspended_by' => null,
            ]);
            DB::table('marketplace_suspensions')->insert([
                'owner_user_id' => $ownerUserId, 'action' => 'lifted', 'reason' => $note ? mb_substr(trim($note), 0, 500) : null,
                'admin_user_id' => $adminUserId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        Log::info('Marketplace suspension lifted', ['owner' => $ownerUserId, 'admin' => $adminUserId]);

        if ($user = User::find($ownerUserId)) {
            $this->notifier->marketplaceLifted($user);
        }
    }
}
