<?php

namespace App\Services;

use App\Models\LandlordReferral;
use App\Models\LandlordReferralCode;
use App\Models\Lead;
use App\Models\Owner;
use App\Models\ReferralPayout;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The invite-a-landlord funnel engine.
 *
 * Two responsibilities, kept separate on purpose:
 *   1. The referral PRIMITIVE — a tenant's stable invite code, recording an invite, and
 *      attaching the resulting Lead when the invited landlord submits the intake form.
 *      This always runs, regardless of whether any reward is switched on.
 *   2. The reward STATE MACHINE — confirming a reward once the referred owner becomes a
 *      real customer (real money through us), holding it, paying it, or clawing it back.
 *      The cash reward itself is a config-gated rule (config/referrals.php); with cash off
 *      the funnel still works on the primitive + graduation-to-affiliate.
 *
 * Money invariant: a referral can be rewarded at most once, and only a real customer
 * (an owner who moved real money) can trigger a cash reward — a phantom owner cannot.
 */
class LandlordReferralService
{
    /** Whether the funnel is switched on at all (per market / season). */
    public function enabled(): bool
    {
        return (bool) config('referrals.enabled', true);
    }

    /** Whether the cash reward layer is on. Off ⇒ funnel still runs (non-cash + graduation). */
    public function cashEnabled(): bool
    {
        return $this->enabled() && (bool) config('referrals.cash_enabled', true);
    }

    // -------------------------------------------------------------------------
    // The primitive — code + invite + lead attachment
    // -------------------------------------------------------------------------

    /** Get (or lazily create) the tenant's single stable, shareable invite code. */
    public function codeForTenant(int $userId): string
    {
        $row = LandlordReferralCode::firstOrCreate(
            ['user_id' => $userId],
            ['code' => $this->generateUniqueCode()]
        );

        return $row->code;
    }

    /** Resolve the referring tenant behind an invite code, or null if unknown. */
    public function resolveReferrer(string $code): ?User
    {
        $row = LandlordReferralCode::where('code', $code)->first();

        return $row ? User::find($row->user_id) : null;
    }

    /**
     * Record an invite the tenant is sending to a specific landlord.
     *
     * Anti-spam: an invite to a contact this tenant has ALREADY invited returns the existing
     * row (never a duplicate, and — because the caller only notifies a freshly-created row —
     * never a repeat SMS/email to the same person). A brand-new invite is refused past the
     * daily velocity cap. Returns null only when the funnel is off or the cap is hit; the caller
     * distinguishes "already invited" (existing row) from "sent" via wasRecentlyCreated().
     */
    public function startInvite(User $referrer, array $invitee): ?LandlordReferral
    {
        if (! $this->enabled()) {
            return null;
        }

        $phone = $this->normalizePhone($invitee['phone'] ?? null);
        $email = isset($invitee['email']) ? strtolower(trim((string) $invitee['email'])) ?: null : null;

        // Dedupe: same tenant, same contact → hand back the existing invite, don't re-send.
        if ($phone || $email) {
            $existing = LandlordReferral::where('referrer_user_id', $referrer->id)
                ->where(function ($q) use ($phone, $email) {
                    if ($phone) {
                        $q->orWhere('invitee_phone', $phone);
                    }
                    if ($email) {
                        $q->orWhere('invitee_email', $email);
                    }
                })
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        if ($this->invitesToday($referrer->id) >= (int) config('referrals.anti_abuse.max_invites_per_day', 20)) {
            return null;
        }

        return LandlordReferral::create([
            'referrer_user_id' => $referrer->id,
            'code'             => $this->codeForTenant($referrer->id),
            'invitee_name'     => $invitee['name'] ?? null,
            'invitee_phone'    => $phone,
            'invitee_email'    => $email,
            'invitee_company'  => $invitee['company'] ?? null,
            'status'           => LandlordReferral::STATUS_PENDING,
            'meta'             => ['self_referral' => $this->looksLikeSelfReferral($referrer, $invitee)],
        ]);
    }

    /**
     * Tie a Lead (created from the public intake form) back to a referral.
     * Prefers an existing PENDING invite the tenant already logged for this landlord
     * (matched by phone/email); otherwise opens a fresh lead_created row. Idempotent
     * on the lead — a lead is never attached twice.
     */
    public function attachLead(string $code, Lead $lead, array $invitee = []): ?LandlordReferral
    {
        if (! $this->enabled()) {
            return null;
        }

        $referrer = $this->resolveReferrer($code);
        if (! $referrer) {
            return null;
        }

        // A lead is only ever attributed to one referral.
        if ($existing = LandlordReferral::where('lead_id', $lead->id)->first()) {
            return $existing;
        }

        $phone = $this->normalizePhone($invitee['phone'] ?? null);
        $email = $invitee['email'] ?? null;

        $referral = LandlordReferral::where('referrer_user_id', $referrer->id)
            ->where('status', LandlordReferral::STATUS_PENDING)
            ->when($phone || $email, function ($q) use ($phone, $email) {
                $q->where(function ($q2) use ($phone, $email) {
                    if ($phone) {
                        $q2->orWhere('invitee_phone', $phone);
                    }
                    if ($email) {
                        $q2->orWhere('invitee_email', $email);
                    }
                });
            })
            ->latest()
            ->first();

        if (! $referral) {
            $referral = LandlordReferral::create([
                'referrer_user_id' => $referrer->id,
                'code'             => $code,
                'invitee_name'     => $invitee['name'] ?? null,
                'invitee_phone'    => $phone,
                'invitee_email'    => $email,
                'invitee_company'  => $invitee['company'] ?? null,
                'status'           => LandlordReferral::STATUS_PENDING,
                'meta'             => ['self_referral' => $this->looksLikeSelfReferral($referrer, $invitee)],
            ]);
        }

        $referral->update([
            'lead_id'         => $lead->id,
            'status'          => LandlordReferral::STATUS_LEAD_CREATED,
            'invitee_name'    => $referral->invitee_name ?: ($invitee['name'] ?? null),
            'invitee_phone'   => $referral->invitee_phone ?: $phone,
            'invitee_email'   => $referral->invitee_email ?: $email,
            'invitee_company' => $referral->invitee_company ?: ($invitee['company'] ?? null),
        ]);

        return $referral->fresh();
    }

    // -------------------------------------------------------------------------
    // The reward state machine
    // -------------------------------------------------------------------------

    /**
     * The referred owner became a real customer — confirm the tenant's reward.
     *
     * Called from the real-money signal (first paid subscription, or cumulative revenue
     * crossing the threshold). Idempotent: a referral already rewarded is left untouched,
     * and only pending / lead_created referrals advance. Returns the confirmed referral,
     * or null when there's nothing to confirm (no referral, already rewarded, funnel off).
     *
     * @param  int     $ownerId  owners.id of the referred owner
     * @param  string  $reason   first_subscription | revenue_threshold | manual
     */
    public function confirmForOwner(int $ownerId, string $reason): ?LandlordReferral
    {
        if (! $this->enabled()) {
            return null;
        }

        return DB::transaction(function () use ($ownerId, $reason) {
            $referral = LandlordReferral::where('owner_id', $ownerId)
                ->lockForUpdate()
                ->first()
                ?? LandlordReferral::whereHas('lead', fn ($q) => $q->where('owner_id', $ownerId))
                    ->lockForUpdate()
                    ->first();

            if (! $referral) {
                return null;
            }

            // Idempotent + only forward from a non-rewarded, open state.
            if ($referral->isRewarded() || $referral->isClosed()) {
                return null;
            }

            [$rewardType, $amount] = $this->resolveReward();

            $referral->update([
                'owner_id'       => $ownerId,
                'status'         => LandlordReferral::STATUS_CONFIRMED,
                'reward_type'    => $rewardType,
                'reward_amount'  => $amount,
                'currency'       => $rewardType === LandlordReferral::REWARD_CASH ? config('referrals.currency', 'KES') : null,
                'trigger_reason' => $reason,
                'confirmed_at'   => now(),
                'held_until'     => now()->addDays((int) config('referrals.hold_days', 30)),
                'needs_review'   => $this->shouldFlagForReview($referral),
            ]);

            return $referral->fresh();
        });
    }

    /**
     * Confirm from an owner's USER id (what the payment paths carry) rather than owners.id.
     * Resolves the Owner record, then delegates. Safe to call on every payment — the
     * once-only guard in confirmForOwner() means only the first real-money event rewards.
     */
    public function confirmForOwnerUser(int $ownerUserId, string $reason): ?LandlordReferral
    {
        if (! $this->enabled()) {
            return null;
        }

        $ownerId = Owner::where('user_id', $ownerUserId)->value('id');

        return $ownerId ? $this->confirmForOwner((int) $ownerId, $reason) : null;
    }

    /**
     * What this owner has EARNED US: the second "real customer" signal, for an owner who monetizes
     * without ever buying a subscription (e.g. a transaction-mode owner earning us rent commission).
     * Counts our revenue only: plan payments (the plan's price, without any bundled equipment bill)
     * plus our commission on rent and shop sales, net of shop refunds.
     *
     * It used to add up the GROSS of every wallet credit: KES 1,000 of rent passed through a fake
     * owner (KES 10 in fees to us) confirmed a KES 500 reward, so the "real customer" bar could be
     * farmed for 1% of it (money sweep round 3, pass 2, 2026-12-27). Utility tokens are left out
     * until the financing audit separates our commission from facility deductions on those rows;
     * leaving a stream out only delays a reward, it never pays one early.
     * Guarded so it degrades to 0 on a bare/partial schema.
     */
    public function ourRevenueFromOwnerUser(int $ownerUserId): float
    {
        $total = 0.0;

        if (Schema::hasTable('subscription_orders')) {
            $total += (float) DB::table('subscription_orders')
                ->where('user_id', $ownerUserId)
                ->where('payment_status', ORDER_PAYMENT_STATUS_PAID)
                ->whereNull('deleted_at')
                ->sum(DB::raw('COALESCE(transaction_amount, 0) - COALESCE(infra_amount, 0)'));
        }

        if (Schema::hasTable('owner_wallets') && Schema::hasTable('wallet_transactions')) {
            $walletId = DB::table('owner_wallets')->where('user_id', $ownerUserId)->value('id');
            if ($walletId) {
                // Shop refunds are 'refund' rows carrying our commission back as a negative amount.
                $total += (float) DB::table('wallet_transactions')
                    ->where('owner_wallet_id', $walletId)
                    ->whereIn('transaction_source', ['rent', 'marketplace'])
                    ->whereIn('type', ['credit', 'refund'])
                    ->sum('commission_amount');
            }
        }

        return round($total, 2);
    }

    /**
     * Sweep attributed-but-unconfirmed referrals whose owner has crossed the revenue threshold
     * and confirm them ('revenue_threshold'). Complements the paid-subscription hook: this is the
     * "OR cumulative revenue ≥ threshold" half of the real-customer bar. Returns the count confirmed.
     * Idempotent (confirmForOwner rewards once), so it's safe to run daily.
     */
    public function confirmEligibleByRevenue(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $threshold = (float) config('referrals.revenue_threshold', 0);
        if ($threshold <= 0) {
            return 0;
        }

        // Candidates: attributed (pending/lead_created), not yet rewarded, whose lead has
        // converted to an owner. The owner_id lives on the linked lead until confirm sets it.
        $candidates = LandlordReferral::whereIn('status', [LandlordReferral::STATUS_PENDING, LandlordReferral::STATUS_LEAD_CREATED])
            ->whereHas('lead', fn ($q) => $q->whereNotNull('owner_id'))
            ->with('lead')
            ->get();

        $confirmed = 0;
        foreach ($candidates as $referral) {
            $ownerId = (int) optional($referral->lead)->owner_id;
            if (! $ownerId) {
                continue;
            }

            $ownerUserId = Owner::where('id', $ownerId)->value('user_id');
            if (! $ownerUserId) {
                continue;
            }

            if ($this->ourRevenueFromOwnerUser((int) $ownerUserId) >= $threshold) {
                if ($this->confirmForOwner($ownerId, 'revenue_threshold')) {
                    $confirmed++;
                }
            }
        }

        return $confirmed;
    }

    /**
     * Reverse a confirmed (not-yet-paid) reward when the referred owner churns or refunds
     * inside the holding window. A reward already paid out is out of scope here (that's a
     * recovery decision, not an automatic clawback).
     */
    public function clawback(int $ownerId, string $reason = 'churn'): ?LandlordReferral
    {
        $referral = LandlordReferral::where('owner_id', $ownerId)
            ->where('status', LandlordReferral::STATUS_CONFIRMED)
            ->first();

        if (! $referral) {
            return null;
        }

        $meta = $referral->meta ?? [];
        $meta['clawback_reason'] = $reason;

        $referral->update([
            'status'         => LandlordReferral::STATUS_CLAWED_BACK,
            'clawed_back_at' => now(),
            'meta'           => $meta,
        ]);

        return $referral->fresh();
    }

    /** Mark a payable reward as paid (called by the payout run once released). */
    public function markPaid(LandlordReferral $referral): void
    {
        $referral->update([
            'status'  => LandlordReferral::STATUS_PAID,
            'paid_at' => now(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Payouts — batch a tenant's payable rewards and settle them (reuses the B2C rail)
    // -------------------------------------------------------------------------

    /**
     * Open a payout for a tenant: atomically reserve their payable referrals (set payout_id so
     * no concurrent payout can grab the same ones) and create a PENDING ReferralPayout. Returns
     * null when the tenant has no registered phone or the payable balance is below the min-payout
     * floor. The caller then initiates B2C (or settles manually) and transitions the payout.
     */
    public function openPayout(int $referrerUserId, ?string $phone = null): ?ReferralPayout
    {
        return DB::transaction(function () use ($referrerUserId, $phone) {
            // One in-flight request at a time (mirrors the affiliate withdrawal guard).
            if ($this->hasPendingPayout($referrerUserId)) {
                return null;
            }

            $referrals = $this->payableReferralsQuery($referrerUserId)->lockForUpdate()->get();

            $amount = (float) $referrals->sum('reward_amount');
            if ($amount < (float) config('referrals.min_payout', 0) || $referrals->isEmpty()) {
                return null;
            }

            $phone = $phone ?: optional(User::find($referrerUserId))->contact_number;
            if (! $phone) {
                return null;
            }

            $payout = ReferralPayout::create([
                'referrer_user_id' => $referrerUserId,
                'amount'           => $amount,
                'currency'         => config('referrals.currency', 'KES'),
                'phone'            => $phone,
                'status'           => ReferralPayout::STATUS_PENDING,
            ]);

            LandlordReferral::whereIn('id', $referrals->pluck('id'))->update(['payout_id' => $payout->id]);

            return $payout;
        });
    }

    /** Whether the tenant already has a payout awaiting release or in flight. */
    public function hasPendingPayout(int $referrerUserId): bool
    {
        return ReferralPayout::where('referrer_user_id', $referrerUserId)
            ->whereIn('status', [ReferralPayout::STATUS_PENDING, ReferralPayout::STATUS_PROCESSING])
            ->exists();
    }

    /** The tenant's current in-flight payout request, if any. */
    public function pendingPayout(int $referrerUserId): ?ReferralPayout
    {
        return ReferralPayout::where('referrer_user_id', $referrerUserId)
            ->whereIn('status', [ReferralPayout::STATUS_PENDING, ReferralPayout::STATUS_PROCESSING])
            ->latest()
            ->first();
    }

    /** B2C accepted → in-flight; store the correlation ref for the callback. */
    public function markPayoutProcessing(ReferralPayout $payout, ?string $reference): void
    {
        $payout->update([
            'status'            => ReferralPayout::STATUS_PROCESSING,
            'settlement_method' => 'b2c',
            'mpesa_reference'   => $reference,
        ]);
    }

    /** Abandon a payout before/at send failure → release its reserved referrals. False if already handled. */
    public function cancelPayout(ReferralPayout $payout, string $reason = 'cancelled'): bool
    {
        return DB::transaction(function () use ($payout, $reason) {
            if (! $payout->claimStatus(ReferralPayout::STATUS_PENDING, [
                'status' => ReferralPayout::STATUS_CANCELLED,
                'notes'  => trim(($payout->notes ? $payout->notes . "\n" : '') . $reason),
            ])) {
                return false;
            }
            LandlordReferral::where('payout_id', $payout->id)->update(['payout_id' => null]);

            return true;
        });
    }

    /** Admin settled the payout out-of-band → mark it and its referrals paid. False if already handled. */
    public function settlePayoutManually(ReferralPayout $payout, ?string $notes = null): bool
    {
        return DB::transaction(function () use ($payout, $notes) {
            if (! $payout->claimStatus(ReferralPayout::STATUS_PENDING, [
                'status'            => ReferralPayout::STATUS_PAID,
                'settlement_method' => 'manual',
                'processed_at'      => now(),
                'notes'             => trim(($payout->notes ? $payout->notes . "\n" : '') . ($notes ?? '')),
            ])) {
                return false;
            }
            $this->markReferralsPaid($payout);

            return true;
        });
    }

    /**
     * Reconcile a B2C result for a payout (from B2CResult / B2CTimeout). Idempotent — only an
     * in-flight (processing) payout transitions. Success → payout + its referrals paid; failure
     * → payout failed and its referrals released back to payable for a retry.
     */
    public function reconcilePayout(ReferralPayout $payout, bool $success, ?string $transactionId = null, ?string $resultDesc = null): void
    {
        if ($payout->status !== ReferralPayout::STATUS_PROCESSING) {
            return;
        }

        if ($success) {
            DB::transaction(function () use ($payout, $transactionId) {
                if ($payout->claimStatus(ReferralPayout::STATUS_PROCESSING, [
                    'status'         => ReferralPayout::STATUS_PAID,
                    'transaction_id' => $transactionId,
                    'processed_at'   => now(),
                ])) {
                    $this->markReferralsPaid($payout);
                }
            });

            return;
        }

        DB::transaction(function () use ($payout, $resultDesc) {
            if ($payout->claimStatus(ReferralPayout::STATUS_PROCESSING, [
                'status'       => ReferralPayout::STATUS_FAILED,
                'processed_at' => now(),
                'notes'        => trim(($payout->notes ? $payout->notes . "\n" : '') . 'M-Pesa failed: ' . ($resultDesc ?: 'unknown')),
            ])) {
                LandlordReferral::where('payout_id', $payout->id)->update(['payout_id' => null]);
            }
        });
    }

    private function markReferralsPaid(ReferralPayout $payout): void
    {
        LandlordReferral::where('payout_id', $payout->id)->update([
            'status'  => LandlordReferral::STATUS_PAID,
            'paid_at' => now(),
        ]);
    }

    /** Tenants with a payable balance at or above the min-payout floor — the admin work-list. */
    public function tenantsEligibleForPayout()
    {
        $min = (float) config('referrals.min_payout', 0);

        return LandlordReferral::where('status', LandlordReferral::STATUS_CONFIRMED)
            ->where('reward_type', LandlordReferral::REWARD_CASH)
            ->where('needs_review', false)
            ->whereNull('payout_id')
            ->whereNotNull('held_until')
            ->where('held_until', '<=', now())
            ->groupBy('referrer_user_id')
            ->selectRaw('referrer_user_id, SUM(reward_amount) as payable, COUNT(*) as reward_count')
            // $min is a trusted config number; inline it so the comparison stays numeric across
            // MySQL and sqlite (a bound value takes text affinity in sqlite and compares wrong).
            ->havingRaw('SUM(reward_amount) >= ' . (float) $min)
            ->get();
    }

    /** Sum of a tenant's rewards that are confirmed, held-period elapsed, and clear to pay. */
    public function payableBalance(int $referrerUserId): float
    {
        return (float) $this->payableReferralsQuery($referrerUserId)->sum('reward_amount');
    }

    /** All confirmed-but-not-yet-paid cash rewards (payable + still-held + reserved + in-review). */
    public function confirmedCashTotal(int $referrerUserId): float
    {
        return (float) LandlordReferral::where('referrer_user_id', $referrerUserId)
            ->where('status', LandlordReferral::STATUS_CONFIRMED)
            ->where('reward_type', LandlordReferral::REWARD_CASH)
            ->sum('reward_amount');
    }

    /** Total cash rewards already paid out to the tenant. */
    public function paidTotal(int $referrerUserId): float
    {
        return (float) LandlordReferral::where('referrer_user_id', $referrerUserId)
            ->where('status', LandlordReferral::STATUS_PAID)
            ->where('reward_type', LandlordReferral::REWARD_CASH)
            ->sum('reward_amount');
    }

    /**
     * The referrals that make up a tenant's payable balance: confirmed cash rewards, past the
     * hold, not flagged for review, and not already reserved to an in-flight/settled payout.
     */
    public function payableReferralsQuery(int $referrerUserId)
    {
        return LandlordReferral::where('referrer_user_id', $referrerUserId)
            ->where('status', LandlordReferral::STATUS_CONFIRMED)
            ->where('reward_type', LandlordReferral::REWARD_CASH)
            ->where('needs_review', false)
            ->whereNull('payout_id')
            ->whereNotNull('held_until')
            ->where('held_until', '<=', now());
    }

    // -------------------------------------------------------------------------
    // Graduation
    // -------------------------------------------------------------------------

    /** Confirmed-or-paid referral count — the proof a tenant is a channel. */
    public function confirmedCount(int $referrerUserId): int
    {
        return LandlordReferral::where('referrer_user_id', $referrerUserId)
            ->whereIn('status', LandlordReferral::REWARDED_STATUSES)
            ->count();
    }

    /** Whether the tenant has earned the offer to become a full affiliate. */
    public function graduationEligible(int $referrerUserId): bool
    {
        return $this->confirmedCount($referrerUserId)
            >= (int) config('referrals.graduation_threshold', 3);
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /** Cash when the cash layer is on and set; otherwise nothing (non-cash rail is pending). */
    private function resolveReward(): array
    {
        $amount = (float) config('referrals.cash_amount', 0);

        if ($this->cashEnabled() && $amount > 0) {
            return [LandlordReferral::REWARD_CASH, $amount];
        }

        // Non-cash activation credits ride the Helper-credit rail, which isn't built yet.
        // Until then a cash-off funnel still confirms attribution + graduation with no reward.
        return [LandlordReferral::REWARD_NONE, 0.0];
    }

    /** Flag for a human when the referrer looks like a self-referral or is spiking. */
    private function shouldFlagForReview(LandlordReferral $referral): bool
    {
        if (! empty($referral->meta['self_referral'])) {
            return true;
        }

        $recentConfirms = LandlordReferral::where('referrer_user_id', $referral->referrer_user_id)
            ->where('status', LandlordReferral::STATUS_CONFIRMED)
            ->where('confirmed_at', '>=', now()->subDays(30))
            ->count();

        return $recentConfirms >= (int) config('referrals.anti_abuse.manual_review_after', 10);
    }

    /** Shared-instrument smell test: the invited landlord's contact matches the referrer's own. */
    private function looksLikeSelfReferral(User $referrer, array $invitee): bool
    {
        $refPhone = $this->normalizePhone($referrer->contact_number ?? null);
        $invPhone = $this->normalizePhone($invitee['phone'] ?? null);

        if ($refPhone && $invPhone && $refPhone === $invPhone) {
            return true;
        }

        $refEmail = strtolower(trim((string) ($referrer->email ?? '')));
        $invEmail = strtolower(trim((string) ($invitee['email'] ?? '')));

        return $refEmail !== '' && $refEmail === $invEmail;
    }

    private function invitesToday(int $referrerUserId): int
    {
        return LandlordReferral::where('referrer_user_id', $referrerUserId)
            ->where('created_at', '>=', Carbon::today())
            ->count();
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        return $digits === '' ? null : $digits;
    }

    /** 8-char uppercase alphanumeric, collision-checked. */
    private function generateUniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (LandlordReferralCode::where('code', $code)->exists());

        return $code;
    }
}
