<?php

namespace App\Services\Subscription;

use App\Models\OwnerPackage;
use App\Models\Package;
use App\Models\SubscriptionOrder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mid-period plan changes, the way normal subscription services work (decided 2026-12-14):
 *
 *  - SAME plan, early         → full price; the new period continues from the current end (no paid day lost).
 *  - UPGRADE (dearer per day) → pay only the difference for the days left; the new plan starts now and the
 *                               renewal date stays. Changing billing period (monthly ↔ yearly) on an upgrade
 *                               instead credits the unused days against a full new period from today.
 *  - DOWNGRADE (cheaper/equal)→ takes effect at renewal: nothing to pay until the renewal window opens
 *                               (plan_expiry_notice_days before the end); renewing then onto the cheaper plan
 *                               starts it where the current period ends.
 *  - to FREE / TRANSACTION    → the owner chooses: now (the paid days left are given up, said plainly) or
 *                               when the paid period ends (a ScheduledPlanChange, applied by plans:apply-scheduled).
 *
 * Every path that activates a paid order (STK callback, reconciler, page fallbacks, admin approval of a
 * bank/cash/code payment) goes through activate(), so they all apply the same period.
 */
class PlanChangeService
{
    /** The owner's live, PAID subscription (not a trial, not Free/Transaction, not ended), or null. */
    public function livePaidPlan(int $ownerUserId): ?OwnerPackage
    {
        $plan = OwnerPackage::where('user_id', $ownerUserId)
            ->where('status', ACTIVE)
            ->orderByDesc('id')
            ->first();

        if (! $plan
            || (int) ($plan->is_trail ?? 0) === ACTIVE
            || ! in_array($plan->pricing_model ?? 'subscription', ['subscription', '', null], true)
            || empty($plan->end_date)
            || Carbon::parse($plan->end_date)->lte(now())
            || $this->paidPrice($plan) <= 0
            || $this->isGift($plan)) {
            return null;
        }

        return $plan;
    }

    /**
     * The owner's live plan given by an admin (Assign Package: no money), or null. A gift is never paid days: it
     * earns no upgrade credit and no "keep my paid days" choice. Buying the SAME plan during it starts when it
     * ends, so the owner keeps what they were given.
     */
    public function liveGift(int $ownerUserId): ?OwnerPackage
    {
        $plan = OwnerPackage::where('user_id', $ownerUserId)
            ->where('status', ACTIVE)
            ->orderByDesc('id')
            ->first();

        return $plan && ! empty($plan->end_date) && Carbon::parse($plan->end_date)->gt(now()) && $this->isGift($plan)
            ? $plan
            : null;
    }

    /** Was this plan row an admin gift? (Assign Package records a KES 0 order marked `gift`.) */
    public function isGift(OwnerPackage $plan): bool
    {
        return ! empty($plan->order_id)
            && SubscriptionOrder::where('id', $plan->order_id)->value('change_type') === PlanChangeQuote::GIFT;
    }

    /**
     * Does $target cover the owner's units? null = it fits; otherwise the message to show them.
     *
     * Reads the plan's OWN max_unit (admin-editable; -1 = unlimited), so the Free cap, or any tier's,
     * moves without a code change. Every way onto a plan asks this: the Free/Transaction switch (now
     * or scheduled), the paid order screen + checkout, and a scheduled switch when it falls due.
     * Without it an owner over the Free cap could pick Free and leave grace/pause for good, because
     * a live plan row counts as ACTIVE standing.
     */
    public function unitCapRefusal(int $ownerUserId, Package $target): ?string
    {
        if ($target->max_unit === null || (int) $target->max_unit < 0) {
            return null;
        }
        $cap   = (int) $target->max_unit;
        $units = ownerUnitCount($ownerUserId);
        if ($units <= $cap) {
            return null;
        }

        return __('You have :units units, and the :plan plan covers up to :cap. Choose a plan that covers all your units, or remove units first.', [
            'units' => $units, 'plan' => $target->name, 'cap' => $cap,
        ]);
    }

    public function quote(int $ownerUserId, Package $target, int $durationType): PlanChangeQuote
    {
        $durationType = (int) $durationType === (int) PACKAGE_DURATION_TYPE_YEARLY ? (int) PACKAGE_DURATION_TYPE_YEARLY : (int) PACKAGE_DURATION_TYPE_MONTHLY;
        $days  = $this->durationDays($durationType);
        $price = (float) ($durationType === (int) PACKAGE_DURATION_TYPE_YEARLY ? $target->yearly_price : $target->monthly_price);
        $now   = now();

        $current = $this->livePaidPlan($ownerUserId);
        if (! $current) {
            // Paying for the plan an admin gave them: it starts when the gift ends (nothing is credited for the gift).
            $gift = $this->liveGift($ownerUserId);
            if ($gift && (int) $gift->package_id === (int) $target->id) {
                $giftEnd = Carbon::parse($gift->end_date);

                return new PlanChangeQuote(PlanChangeQuote::RENEW, $target, $durationType, $price, 0.0, $price,
                    $giftEnd, $giftEnd->copy()->addDays($days));
            }

            return new PlanChangeQuote(PlanChangeQuote::NEW, $target, $durationType, $price, 0.0, $price, $now, $now->copy()->addDays($days));
        }

        $end      = Carbon::parse($current->end_date);
        $daysLeft = max(0.0, $now->diffInSeconds($end, false) / 86400);
        $opens    = $end->copy()->subDays($this->renewalWindowDays())->startOfDay();

        if ((int) $current->package_id === (int) $target->id) {
            return new PlanChangeQuote(PlanChangeQuote::RENEW, $target, $durationType, $price, 0.0, $price,
                $end, $end->copy()->addDays($days), $current, $daysLeft, $opens);
        }

        $curDays  = $this->periodDays($current);
        $curDaily = $this->paidPrice($current) / $curDays;
        $newDaily = $price / $days;

        if ($newDaily > $curDaily + 0.0001) {
            // Whole shillings, so the breakdown the owner sees adds up exactly: new − credit = due.
            $credit = round($curDaily * $daysLeft);
            if ($this->sameBillingPeriod($curDays, $days)) {
                // Pay the difference for the days left; the renewal date stays where it is.
                $covered = round($newDaily * $daysLeft);
                $charge  = max(1.0, $covered - $credit);
                return new PlanChangeQuote(PlanChangeQuote::UPGRADE, $target, $durationType, $price, $credit, $charge,
                    $now, $end, $current, $daysLeft, $opens, $covered);
            }
            // Monthly ↔ yearly: a full new period from today, less the unused days.
            $charge = max(1.0, $price - $credit);
            return new PlanChangeQuote(PlanChangeQuote::UPGRADE, $target, $durationType, $price, $credit, $charge,
                $now, $now->copy()->addDays($days), $current, $daysLeft, $opens, $price);
        }

        // Cheaper or equal: a downgrade happens at renewal.
        if ($now->gte($opens)) {
            return new PlanChangeQuote(PlanChangeQuote::RENEW_INTO, $target, $durationType, $price, 0.0, $price,
                $end, $end->copy()->addDays($days), $current, $daysLeft, $opens);
        }

        return new PlanChangeQuote(PlanChangeQuote::AT_RENEWAL, $target, $durationType, $price, 0.0, 0.0,
            $end, null, $current, $daysLeft, $opens);
    }

    /**
     * Activate a PAID subscription order for its owner with the right period. Called inside the
     * settling transaction by every activation path. Also resolves any switch to Free/Transaction the
     * owner had scheduled: buying a paid plan supersedes it.
     */
    public function activate(SubscriptionOrder $order): void
    {
        $package = Package::find($order->package_id);
        if (! $package) {
            throw new \RuntimeException("Subscription order #{$order->id}: package {$order->package_id} not found");
        }

        $days  = $this->durationDays((int) $order->duration_type);
        $endAt = $this->activationEnd($order, $days);

        setUserPackage((int) $order->user_id, $package, $days, $order->quantity, $order->id, true, $endAt);

        $this->cancelScheduled((int) $order->user_id, 'superseded');
    }

    /** The end of the period a paid order buys, decided at activation (an approval may come days later). */
    public function activationEnd(SubscriptionOrder $order, int $days): Carbon
    {
        $now = now();

        // A prorated upgrade keeps the renewal date it was priced against. If it is activated after that
        // date (a bank payment approved late), it still gives exactly the days that were paid for.
        if ($order->change_type === PlanChangeQuote::UPGRADE && $order->period_end_at) {
            $paidEnd = Carbon::parse($order->period_end_at);
            if ($paidEnd->gt($now)) {
                return $paidEnd;
            }
            $paidSeconds = max(0, Carbon::parse($order->created_at ?? $now)->diffInSeconds($paidEnd, false));

            return $now->copy()->addSeconds($paidSeconds);
        }

        // A renewal (same plan, or onto a cheaper plan in the window) continues from the live plan's end.
        // Orders from before this existed have no change_type: treat a same-plan purchase as a renewal.
        // A paid renewal of the plan an admin gave continues from the gift's end too (quote(): RENEW).
        $current = $this->livePaidPlan((int) $order->user_id);
        if (! $current && ($gift = $this->liveGift((int) $order->user_id)) && (int) $gift->package_id === (int) $order->package_id) {
            $current = $gift;
        }
        $isRenewal = in_array($order->change_type, [PlanChangeQuote::RENEW, PlanChangeQuote::RENEW_INTO], true)
            || ($order->change_type === null && $current && (int) $current->package_id === (int) $order->package_id);

        if ($isRenewal && $current) {
            return Carbon::parse($current->end_date)->addDays($days);
        }

        return $now->copy()->addDays($days);
    }

    // ── scheduled switches to Free / Transaction ──────────────────────────────────────────────

    public function scheduledFor(int $ownerUserId): ?object
    {
        if (! Schema::hasTable('scheduled_plan_changes')) {
            return null;
        }

        return DB::table('scheduled_plan_changes')
            ->where('owner_user_id', $ownerUserId)->where('status', 'pending')
            ->orderByDesc('id')->first();
    }

    /** Switch to a no-fee plan when the paid period ends. Replaces any earlier pending choice. */
    public function scheduleNoFeeSwitch(int $ownerUserId, Package $target): object
    {
        $current = $this->livePaidPlan($ownerUserId);
        if (! $current) {
            throw new \RuntimeException('There is no paid period to wait for.');
        }

        return DB::transaction(function () use ($ownerUserId, $target, $current) {
            $this->cancelScheduled($ownerUserId, 'replaced');
            $id = DB::table('scheduled_plan_changes')->insertGetId([
                'owner_user_id'         => $ownerUserId,
                'package_id'            => $target->id,
                'pricing_model'         => (string) $target->pricing_model,
                'from_owner_package_id' => $current->id,
                'effective_at'          => Carbon::parse($current->end_date),
                'status'                => 'pending',
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);

            return DB::table('scheduled_plan_changes')->find($id);
        });
    }

    public function cancelScheduled(int $ownerUserId, string $reason): int
    {
        if (! Schema::hasTable('scheduled_plan_changes')) {
            return 0;
        }

        return DB::table('scheduled_plan_changes')
            ->where('owner_user_id', $ownerUserId)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Apply every pending switch whose date has come. Exactly once per row (claimed with a conditional
     * update). A switch is dropped if the owner has since moved to another plan.
     *
     * @return array{applied:int, dropped:int}
     */
    public function applyDue(): array
    {
        $out = ['applied' => 0, 'dropped' => 0];
        if (! Schema::hasTable('scheduled_plan_changes')) {
            return $out;
        }

        $due = DB::table('scheduled_plan_changes')->where('status', 'pending')->where('effective_at', '<=', now())->orderBy('id')->get();
        foreach ($due as $row) {
            $active = OwnerPackage::where('user_id', $row->owner_user_id)->where('status', ACTIVE)->orderByDesc('id')->first();
            $target = Package::find($row->package_id);

            // Moved on since choosing (renewed, bought another plan…): the choice no longer applies.
            if (! $target || ($active && (int) $active->id !== (int) $row->from_owner_package_id)) {
                $out['dropped'] += DB::table('scheduled_plan_changes')->where('id', $row->id)->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'cancel_reason' => 'superseded', 'cancelled_at' => now(), 'updated_at' => now()]);
                continue;
            }

            // Units added since choosing: the plan no longer covers them. Don't apply it; the paid
            // period simply ends and the usual lapse rules (grace, renewal reminders) take over.
            if ($refusal = $this->unitCapRefusal((int) $row->owner_user_id, $target)) {
                $dropped = DB::table('scheduled_plan_changes')->where('id', $row->id)->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'cancel_reason' => 'over_unit_cap', 'cancelled_at' => now(), 'updated_at' => now()]);
                $out['dropped'] += $dropped;
                if ($dropped === 1) {
                    $this->notifyOwner((int) $row->owner_user_id, __('Your plan change did not go ahead'),
                        __('You chose to move to the :plan plan when your paid period ended, but :reason', ['plan' => $target->name, 'reason' => $refusal]),
                        $row->id);
                }
                continue;
            }

            $applied = false;
            DB::transaction(function () use ($row, $target, &$out, &$applied) {
                $claimed = DB::table('scheduled_plan_changes')->where('id', $row->id)->where('status', 'pending')
                    ->update(['status' => 'applied', 'applied_at' => now(), 'updated_at' => now()]);
                if ($claimed !== 1) {
                    return;
                }
                setUserPackage((int) $row->owner_user_id, $target, 365 * 50, 1, null);
                $out['applied']++;
                $applied = true;
            });

            // Only the run that applied it tells the owner (an overlapping run must not repeat it).
            if ($applied) {
                $this->notifyOwner((int) $row->owner_user_id, __('Your plan has changed'),
                    $target->pricing_model === 'transaction'
                        ? __('Your paid period has ended and you are now on the Transaction plan, as you chose. Rent is now collected through Centresidence.')
                        : __('Your paid period has ended and you are now on the :plan plan, as you chose.', ['plan' => $target->name]),
                    $row->id);
            }
        }

        return $out;
    }

    private function notifyOwner(int $ownerUserId, string $title, string $body, int $rowId): void
    {
        try {
            $admin = \App\Models\User::where('role', USER_ROLE_ADMIN)->first();
            addNotification($title, $body, route('owner.subscription.index'), null, $ownerUserId, $admin?->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Scheduled plan change notice failed', ['id' => $rowId, 'error' => $e->getMessage()]);
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────

    public function durationDays(int $durationType): int
    {
        return (int) $durationType === (int) PACKAGE_DURATION_TYPE_YEARLY ? 365 : 30;
    }

    public function renewalWindowDays(): int
    {
        return max(0, (int) getOption('plan_expiry_notice_days', 3));
    }

    /** Length of the plan's paid period in days: from its order when known, else from its dates. */
    private function periodDays(OwnerPackage $plan): int
    {
        if ($plan->order_id && ($order = SubscriptionOrder::find($plan->order_id)) && $order->duration_type) {
            return $this->durationDays((int) $order->duration_type);
        }
        $span = ($plan->start_date && $plan->end_date)
            ? Carbon::parse($plan->start_date)->diffInDays(Carbon::parse($plan->end_date))
            : 30;

        return $span >= 300 ? 365 : 30;
    }

    /** What the owner paid for one period of their current plan (its snapshot prices). */
    private function paidPrice(OwnerPackage $plan): float
    {
        return (float) ($this->periodDays($plan) >= 365 ? $plan->yearly_price : $plan->monthly_price);
    }

    private function sameBillingPeriod(int $a, int $b): bool
    {
        return ($a >= 365) === ($b >= 365);
    }
}
