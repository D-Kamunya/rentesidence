<?php

namespace App\Services;

use App\Models\Owner;
use App\Models\OwnerPackage;
use App\Models\Package;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * ONE source of truth for whether an owner's account is running: active, in grace, or paused.
 *
 *  - ACTIVE  a live plan; OR no live plan but within the Free unit cap (they run on Free terms —
 *            effectiveOwnerPackage); OR they never had a plan (nothing has lapsed).
 *  - GRACE   no live plan, over the Free cap, and the plan ended less than `owner_lapse_grace_days`
 *            (admin setting, default 5) ago. Everything keeps running on the expired plan's terms.
 *  - PAUSED  grace is over. New activity halts until they renew or switch plan; already-issued
 *            invoices stay payable, tickets/notices, utility tokens and withdrawals keep working.
 *
 * Computed LIVE from the plan records, so a gate is right the moment a plan lapses or is renewed —
 * the daily `owner:standing` job only sends the messages and refreshes the owners.standing snapshot
 * that list queries (House Hunt, storefronts) filter on. A plan lapse means "didn't renew" (there is
 * no auto-renew), never "payment failed".
 */
class OwnerStandingService
{
    public const ACTIVE = 'active';
    public const GRACE  = 'grace';
    /** Why an owner isn't active: their plan lapsed, or they never had one and are over the Free cap. */
    public const REASON_LAPSED = 'lapsed';
    public const REASON_OVER_FREE_CAP = 'over_free_cap';

    public const PAUSED = 'paused';

    /**
     * Kept for callers/tests; standing is deliberately NOT cached — a static memo goes stale inside
     * long-running processes (queue workers, scheduled commands) right after a renewal. An active
     * owner costs one indexed query.
     */
    public static function forget(?int $ownerId = null): void
    {
    }

    public function graceDays(): int
    {
        return max(0, (int) getOption('owner_lapse_grace_days', 5));
    }

    /**
     * @return array{state:string, lapsed_at:?Carbon, grace_ends_at:?Carbon, days_left:?int, plan:?OwnerPackage}
     *         plan = the lapsed plan (for grace terms and messages)
     */
    public function standing(int $ownerId, ?Carbon $now = null): array
    {
        return $this->compute($ownerId, $now ?? now());
    }

    public function state(int $ownerId): string
    {
        return $this->standing($ownerId)['state'];
    }

    public function isPaused(int $ownerId): bool
    {
        return $this->state($ownerId) === self::PAUSED;
    }

    /** When the owner's unit count first went above $cap (the creation time of unit number cap+1). */
    private function crossedCapAt(int $ownerId, int $cap): ?Carbon
    {
        $at = \App\Models\PropertyUnit::withTrashed()
            ->whereIn('property_id', \App\Models\Property::withTrashed()->where('owner_user_id', $ownerId)->select('id'))
            ->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')
            ->skip($cap)->value('created_at');
        return $at ? Carbon::parse($at) : null;
    }

    private function compute(int $ownerId, Carbon $now): array
    {
        $active = ['state' => self::ACTIVE, 'lapsed_at' => null, 'grace_ends_at' => null, 'days_left' => null, 'plan' => null, 'reason' => null];

        try {
            if (! Schema::hasTable('owner_packages')) {
                return $active;
            }
            // A live plan (same test as ownerCurrentPackage, evaluated at $now).
            $live = OwnerPackage::where('user_id', $ownerId)->where('status', ACTIVE)
                ->whereDate('end_date', '>=', $now->toDateString())->exists();
            if ($live) {
                return $active;
            }
            // Within the Free cap → Free terms, never paused.
            $cap = freeTierUnitCap();
            if ($cap !== null && ownerUnitCount($ownerId) <= $cap) {
                return $active;
            }
            // The plan that lapsed: the latest active row; else the latest row of any status (cancelled).
            $plan = OwnerPackage::where('user_id', $ownerId)->where('status', ACTIVE)->latest('id')->first()
                ?? OwnerPackage::where('user_id', $ownerId)->latest('id')->first();
            if (! $plan) {
                // Never had a plan, yet over the Free cap (a legacy account, or one an admin set up):
                // no plan covers their size, so they're paused straight away — no grace, because no
                // plan ended (user decision 2026-12-05; no live owners were affected). The pause
                // "starts" when they went over the cap. ⚠ Before LOWERING the Free cap while owners
                // exist, add a grace step: this branch would otherwise pause them overnight.
                $crossed = $this->crossedCapAt($ownerId, (int) $cap) ?? $now->copy();
                return ['state' => self::PAUSED, 'lapsed_at' => $crossed, 'grace_ends_at' => $crossed,
                    'days_left' => 0, 'plan' => null, 'reason' => self::REASON_OVER_FREE_CAP];
            }

            $end = $plan->end_date ? Carbon::parse($plan->end_date)->endOfDay() : $now->copy();
            // A cancelled plan whose end date is still ahead lapsed when it was cancelled.
            $lapsedAt = $end->gt($now) ? Carbon::parse($plan->updated_at ?? $now) : $end;
            $graceEnds = $lapsedAt->copy()->addDays($this->graceDays());

            if ($now->lt($graceEnds)) {
                return ['state' => self::GRACE, 'lapsed_at' => $lapsedAt, 'grace_ends_at' => $graceEnds,
                    'days_left' => max(1, (int) ceil($now->diffInSeconds($graceEnds) / 86400)), 'plan' => $plan, 'reason' => self::REASON_LAPSED];
            }
            return ['state' => self::PAUSED, 'lapsed_at' => $lapsedAt, 'grace_ends_at' => $graceEnds, 'days_left' => 0, 'plan' => $plan, 'reason' => self::REASON_LAPSED];
        } catch (\Throwable $e) {
            report($e);
            return $active; // fail open: never halt an owner on an evaluation error
        }
    }

    /** Recompute and store the owners.standing snapshot (job + renewal). Returns the live standing. */
    public function refreshSnapshot(int $ownerId): array
    {
        $s = $this->standing($ownerId);
        if (Schema::hasColumn('owners', 'standing')) {
            Owner::where('user_id', $ownerId)->where('standing', '!=', $s['state'])->update(['standing' => $s['state']]);
        }
        return $s;
    }

    /** owners.user_id of every PAUSED owner, per the snapshot — for list queries. */
    public static function pausedOwnerIdsQuery()
    {
        if (! Schema::hasTable('owners') || ! Schema::hasColumn('owners', 'standing')) {
            return \Illuminate\Support\Facades\DB::query()->selectRaw('0 as user_id')->whereRaw('1 = 0');
        }
        return Owner::query()->where('standing', self::PAUSED)->select('user_id');
    }

    /**
     * Why this owner's marketplace is closed, or null when it's open.
     *  'suspended' — an admin suspended it (stays until an admin lifts it, renewal or not)
     *  'paused'    — the account is paused (lifts on renewal)
     */
    public function marketplaceBlock(int $ownerUserId): ?string
    {
        try {
            if (Schema::hasColumn('owners', 'marketplace_suspended_at')
                && Owner::where('user_id', $ownerUserId)->whereNotNull('marketplace_suspended_at')->exists()) {
                return 'suspended';
            }
        } catch (\Throwable $e) {
            report($e);
        }
        return $this->isPaused($ownerUserId) ? 'paused' : null;
    }

    /**
     * Applications keep coming in while paused, but the ones that arrived AFTER the pause began are
     * locked: the owner sees that they exist (unit, property, date), never who applied, until they
     * renew. Applications from before the pause were already visible, so they stay visible.
     * Returns the pause start for a paused owner, null otherwise (= nothing is locked).
     */
    public function applicationsLockedSince(int $ownerId): ?Carbon
    {
        $s = $this->standing($ownerId);
        return $s['state'] === self::PAUSED ? $s['grace_ends_at'] : null;
    }

    /** Is this application hidden from its owner right now? */
    public function isApplicationLocked(\App\Models\HouseHuntApplication $app, int $ownerId): bool
    {
        $since = $this->applicationsLockedSince($ownerId);
        return $since !== null
            && (int) $app->status === (int) HOUSE_HUNT_APPLICATION_PENDING
            && $app->created_at && $app->created_at->gte($since);
    }

    /**
     * Captured demand → renewal nudge (locked 2026-12-04): the people who asked to hear about homes
     * at this owner's properties (storefront "notify me" / House Watch captures) since $since —
     * the moment the account paused. Counts distinct PEOPLE (by email, else phone), never rows, so a
     * prospect who signs up twice counts once. Owner-scope captures (the all-properties page) count
     * in the total but belong to no single property.
     *
     * Also counts the APPLICATIONS waiting behind the pause lock (same window, pending only).
     *
     * @return array{total:int, properties:list<array{name:string, count:int}>, applications:int}
     */
    public function capturedDemand(int $ownerId, Carbon $since, int $limit = 3): array
    {
        $none = ['total' => 0, 'properties' => [], 'applications' => 0];
        try {
            $propertyIds = \App\Models\Property::where('owner_user_id', $ownerId)->pluck('id')->all();
            $applications = (! $propertyIds || ! Schema::hasTable('house_hunt_applications')) ? 0
                : (int) \App\Models\HouseHuntApplication::where('status', HOUSE_HUNT_APPLICATION_PENDING)
                    ->where('created_at', '>=', $since)
                    ->whereHas('propertyUnit', fn ($q) => $q->whereIn('property_id', $propertyIds))
                    ->count();
            $none['applications'] = $applications;

            if (! Schema::hasTable('vacancy_notify_requests')) {
                return $none;
            }
            $person = 'COALESCE(LOWER(email), contact_number)';

            $base = fn () => \Illuminate\Support\Facades\DB::table('vacancy_notify_requests')
                ->where('created_at', '>=', $since)
                ->where(fn ($q) => $q
                    ->when($propertyIds, fn ($q) => $q->whereIn('scope_property_id', $propertyIds))
                    ->orWhere(fn ($q) => $q->whereNull('scope_property_id')->where('scope_owner_user_id', $ownerId)));

            $total = (int) $base()->selectRaw("COUNT(DISTINCT {$person}) as n")->value('n');
            if ($total === 0) {
                return $none;
            }

            $names = \App\Models\Property::whereIn('id', $propertyIds)->pluck('name', 'id');
            $properties = $base()->whereNotNull('scope_property_id')
                ->selectRaw("scope_property_id, COUNT(DISTINCT {$person}) as n")
                ->groupBy('scope_property_id')->orderByDesc('n')->limit($limit)->get()
                ->map(fn ($r) => ['name' => (string) ($names[$r->scope_property_id] ?? __('Your property')), 'count' => (int) $r->n])
                ->values()->all();

            return ['total' => $total, 'properties' => $properties, 'applications' => $applications];
        } catch (\Throwable $e) {
            report($e);
            return $none; // a nudge never breaks the dashboard
        }
    }

    /**
     * The honest "which plan is cheaper for you" guide on the paused screen. Reuses the Upgrade
     * Advisor's maths for Transaction (fee % of the active rent roll) and the plan catalogue for
     * Subscription (the cheapest active subscription plan whose unit cap fits).
     *
     * @return array{units:int, rent_roll:float, transaction:float, fee_percent:float, subscription:?array{name:string, price:float}, cheaper:string}
     */
    public function valueGuide(int $ownerId): array
    {
        $units = ownerUnitCount($ownerId);
        $rentRoll = (float) Tenant::where('owner_user_id', $ownerId)->where('status', TENANT_STATUS_ACTIVE)->sum('general_rent');
        $feePercent = \App\Services\OwnerAdvisor\OwnerAdvisorService::transactionFeePercent();
        $transaction = \App\Services\OwnerAdvisor\OwnerAdvisorService::transactionMonthlyCost($rentRoll);

        $plan = Package::where('status', ACTIVE)->where('pricing_model', 'subscription')
            ->where(fn ($q) => $q->where('max_unit', '>=', $units)->orWhere('max_unit', -1))
            ->orderBy('monthly_price')->first();
        $subscription = $plan ? ['name' => (string) $plan->name, 'price' => (float) $plan->monthly_price] : null;

        $cheaper = ! $subscription ? 'transaction'
            : ($transaction < $subscription['price'] ? 'transaction' : ($transaction > $subscription['price'] ? 'subscription' : 'either'));

        return ['units' => $units, 'rent_roll' => $rentRoll, 'transaction' => $transaction, 'fee_percent' => $feePercent,
            'subscription' => $subscription, 'cheaper' => $cheaper];
    }
}
