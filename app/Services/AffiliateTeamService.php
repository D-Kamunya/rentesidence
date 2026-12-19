<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Affiliate team program — the disciplined sales override (sitting converged 2026-11-15,
 * economics locked 2026-11-27). The rules this class enforces:
 *
 *  1. ONE LEVEL. A team lead earns only on their DIRECT recruits' commissions. An override row
 *     never produces another override, and a recruit's own recruits are never consulted.
 *  2. PAID BY US, ON TOP. The override is a separate ledger row for the team lead, funded from
 *     platform margin; the recruit's own commission row is never touched or reduced.
 *  3. SALES ONLY. There is no amount for the act of recruiting — the only trigger is a real
 *     commission the recruit earned from a real owner's activity. Joining is free.
 *  4. PROVE IT FIRST + STAY ACTIVE. A lead can build a team, and keeps earning on it, only while
 *     they have at least TEAM_MIN_PAYING_OWNERS owners of their own generating real revenue.
 *  5. BOUNDED. The override follows its parent line, so it inherits the parent's 24-month window
 *     per owner/line; it reverses when its parent is reversed.
 *
 * Every knob is a live setting (Admin → Settings → Affiliate Settings).
 */
class AffiliateTeamService
{
    // ── Settings ──────────────────────────────────────────────────────────────

    public function enabled(): bool
    {
        return (int) getOption('TEAM_PROGRAM_ENABLED', 0) === 1;
    }

    /** % of the recruit's commission the team lead earns on top. */
    public function rate(): float
    {
        return max(0.0, min(100.0, (float) getOption('TEAM_OVERRIDE_RATE', 5)));
    }

    public function minPayingOwners(): int
    {
        return max(1, (int) getOption('TEAM_MIN_PAYING_OWNERS', 1));
    }

    public function activeDays(): int
    {
        return max(1, (int) getOption('TEAM_ACTIVE_DAYS', 60));
    }

    // ── "Paying owner" = an owner generating real platform revenue (never a free-only owner) ──

    /**
     * owners.id of the affiliate's OWN owners that currently generate real revenue for us. Any of:
     *  (a) a positive net commission the affiliate earned on the owner in the last TEAM_ACTIVE_DAYS
     *      (covers subscription, transaction rent and every usage line — incl. a Free owner who
     *      buys screenings or sells on the marketplace);
     *  (b) an active, unexpired, non-trial SUBSCRIPTION plan backed by a real paid order (a yearly
     *      subscriber still counts between renewals);
     *  (c) TRANSACTION mode with rent paid through our gateway in the last TEAM_ACTIVE_DAYS (still
     *      counts after the affiliate's 24-month window on that owner has run out).
     * A Free owner who only collects rent off-platform generates nothing, so never counts.
     */
    public function payingOwnerIds(int $affiliateId): array
    {
        $owners = DB::table('owners')
            ->where('affiliate_id', $affiliateId)
            ->whereNull('deleted_at')
            ->get(['id', 'user_id']);
        if ($owners->isEmpty()) {
            return [];
        }

        $since    = now()->subDays($this->activeDays());
        $ownerIds = $owners->pluck('id')->all();
        $userIds  = $owners->pluck('user_id')->filter()->values()->all();
        $idByUser = $owners->pluck('id', 'user_id');

        // (a) recent net-positive commission on the owner (own sales lines only).
        $paying = DB::table('affiliate_commissions')
            ->where('affiliate_id', $affiliateId)
            ->whereIn('owner_id', $ownerIds) // override rows have no owner, so they can never match
            ->where('created_at', '>=', $since)
            ->groupBy('owner_id')
            ->havingRaw('SUM(commission_amount) > 0')
            ->pluck('owner_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (! empty($userIds)) {
            // (b) live paid subscription.
            $subUsers = DB::table('owner_packages')
                ->whereIn('user_id', $userIds)
                ->where('status', ACTIVE)
                ->where('pricing_model', 'subscription')
                ->where(fn ($q) => $q->whereNull('is_trail')->orWhere('is_trail', '!=', ACTIVE))
                ->whereDate('end_date', '>=', now()->toDateString())
                ->whereNull('deleted_at')
                ->pluck('user_id')->unique()->values()->all();
            if (! empty($subUsers)) {
                $paidSubUsers = DB::table('subscription_orders')
                    ->whereIn('user_id', $subUsers)
                    ->where('payment_status', ORDER_PAYMENT_STATUS_PAID)
                    ->where('transaction_amount', '>', 0)
                    ->where('created_at', '>=', now()->subMonths(13))
                    ->whereNull('deleted_at')
                    ->pluck('user_id')->unique()->all();
                foreach ($paidSubUsers as $uid) {
                    $paying[] = (int) $idByUser[$uid];
                }
            }

            // (c) transaction mode + rent paid through our gateway recently.
            $txUsers = DB::table('owner_packages')
                ->whereIn('user_id', $userIds)
                ->where('status', ACTIVE)
                ->where('pricing_model', 'transaction')
                ->whereNull('deleted_at')
                ->pluck('user_id')->unique()->values()->all();
            if (! empty($txUsers)) {
                $rentUsers = DB::table('orders')
                    ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                    ->whereIn('invoices.owner_user_id', $txUsers)
                    ->where('orders.payment_status', ORDER_PAYMENT_STATUS_PAID)
                    ->whereNotNull('orders.gateway_id')
                    ->whereNull('orders.bank_id') // a manual bank deposit never passed through us
                    ->where('orders.updated_at', '>=', $since)
                    ->whereNull('orders.deleted_at')
                    ->pluck('invoices.owner_user_id')->unique()->all();
                foreach ($rentUsers as $uid) {
                    $paying[] = (int) $idByUser[$uid];
                }
            }
        }

        return array_values(array_unique($paying));
    }

    public function payingOwnerCount(int $affiliateId): int
    {
        return count($this->payingOwnerIds($affiliateId));
    }

    /** Has ≥ N paying owners of their own — the gate to build a team AND to keep earning on it. */
    public function isActiveProducer(int $affiliateId): bool
    {
        return $this->payingOwnerCount($affiliateId) >= $this->minPayingOwners();
    }

    public function canBuildTeam(?Affiliate $affiliate): bool
    {
        return $affiliate !== null && $this->enabled() && $this->isActiveProducer($affiliate->id);
    }

    // ── Attribution (team link → new affiliate account) ─────────────────────

    /**
     * The team lead a team link points at, or null when the link must not attribute: program off,
     * unknown code, the applicant's OWN link (same email or phone), or a lead who isn't an active
     * producer (an affiliate with no paying owners can't build a team — rule 4).
     */
    public function recruiterForLink(?string $code, ?string $email, ?string $phone = null): ?Affiliate
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '' || ! $this->enabled()) {
            return null;
        }

        // Archived leads drop out via the soft-delete scope; a SUSPENDED lead can't recruit either.
        $lead = Affiliate::with('user')->where('referral_code', $code)->first();
        if (! $lead || ! $lead->user || (int) $lead->status !== AFFILIATE_STATUS_ACTIVE) {
            return null;
        }
        if ($email && strcasecmp((string) $lead->user->email, trim($email)) === 0) {
            return null;
        }
        // The applicant's phone must not be one of the lead's own numbers — their login number OR any
        // number they have been paid out to (self-recruit guard; same number in any format).
        $key = self::phoneKey($phone);
        if ($key !== null && in_array($key, $this->payoutNumbers($lead->id), true)) {
            return null;
        }

        return $this->isActiveProducer($lead->id) ? $lead : null;
    }

    // ── Self-recruit signals (payout numbers) ───────────────────────────────

    /** A phone in any format (0711…, +254 711…, 254711…) → its last 9 digits; null if not a phone. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /** Every number tied to an affiliate: their login number + every number they asked to be paid to. */
    public function payoutNumbers(int $affiliateId): array
    {
        $numbers = DB::table('affiliate_withdrawals')->where('affiliate_id', $affiliateId)->pluck('phone')->all();
        $numbers[] = DB::table('affiliates')->join('users', 'users.id', '=', 'affiliates.user_id')
            ->where('affiliates.id', $affiliateId)->value('users.contact_number');

        return array_values(array_unique(array_filter(array_map([self::class, 'phoneKey'], $numbers))));
    }

    /**
     * Self-recruit signal for a payout: is this M-Pesa number tied to someone on the SAME team — the
     * affiliate's own team lead, or one of their direct recruits? Returns a sentence for the admin
     * reviewing the withdrawal, or null. Never blocks by itself: a person decides.
     */
    public function payoutMatch(int $affiliateId, ?string $phone): ?string
    {
        $key = self::phoneKey($phone);
        if ($key === null) {
            return null;
        }
        $aff = Affiliate::find($affiliateId);
        if (! $aff) {
            return null;
        }

        $related = [];
        if ($aff->recruited_by_affiliate_id) {
            $related[] = [$aff->recruited_by_affiliate_id, __('their team lead')];
        }
        foreach (Affiliate::where('recruited_by_affiliate_id', $aff->id)->pluck('id') as $rid) {
            $related[] = [$rid, __('their team member')];
        }

        foreach ($related as [$otherId, $role]) {
            if (in_array($key, $this->payoutNumbers((int) $otherId), true)) {
                $who = trim((string) optional(optional(Affiliate::with('user')->find($otherId))->user)->name) ?: '#' . $otherId;
                return __('Same M-Pesa number as :role :name. Check this is not one person running two accounts before paying.', ['role' => $role, 'name' => $who]);
            }
        }

        return null;
    }

    /**
     * Tell the team lead a recruit's account now exists. Attribution itself is written by
     * AffiliateService::registerAffiliate inside the account-creation transaction — only ever for
     * a BRAND-NEW account, never onto an existing or restored affiliate. Fail-safe.
     */
    public function announceJoin(Affiliate $recruit): void
    {
        $lead = $recruit->recruited_by_affiliate_id ? Affiliate::with('user')->find($recruit->recruited_by_affiliate_id) : null;
        if (! $lead) {
            return;
        }

        if (! $lead->user) {
            return;
        }
        $name  = trim((string) optional($recruit->user)->first_name . ' ' . (string) optional($recruit->user)->last_name) ?: __('A new partner');
        $title = __(':name joined your team', ['name' => $name]);
        $body  = __('Help them finish the academy and land their first owner — you earn :rate% on top of everything they earn, paid by Centresidence. They keep all of their own commission.', ['rate' => rtrim(rtrim(number_format($this->rate(), 2), '0'), '.')]);

        // In-app and email are independent and each fail-safe: a mail problem never blocks the bell.
        try {
            addNotification($title, $body, route('affiliate.team.index'), null, $lead->user->id, $lead->user->id);
        } catch (\Throwable $e) {
            Log::warning('Team join notice failed: ' . $e->getMessage(), ['lead' => $lead->id, 'recruit' => $recruit->id]);
        }
        try {
            if (filled($lead->user->email)) {
                \App\Services\SmsMail\MailService::sendMail([$lead->user->email], $title, $body . ' ' . __('See your team: :url', ['url' => route('affiliate.team.index')]), null);
            }
        } catch (\Throwable $e) {
            Log::warning('Team join email failed: ' . $e->getMessage(), ['lead' => $lead->id, 'recruit' => $recruit->id]);
        }
    }

    // ── The override (called from AffiliateCommissionService::recordEvent) ──

    /**
     * Write the team lead's override for a freshly recorded commission, if one is due. Runs inside
     * the parent's transaction; idempotent on 'ovr-{parent id}' through recordEvent's unique key.
     */
    public function applyOverride(AffiliateCommission $parent): ?AffiliateCommission
    {
        if ($parent->source === AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE) {
            return null; // one level: an override never earns its own override
        }
        $amount = (float) $parent->commission_amount;
        if ($amount == 0.0) {
            return null;
        }
        // Program off → nothing new is earned (no query). Reversals still run below: a clawback of
        // an override already paid must happen even after the program is switched off.
        if ($amount > 0 && ! $this->enabled()) {
            return null;
        }

        // withTrashed: a reversal of an ARCHIVED recruit's commission must still claw back the lead's
        // override. (A new override to a suspended/archived lead is refused by recordEvent's gate.)
        $leadId = (int) Affiliate::withTrashed()->whereKey($parent->affiliate_id)->value('recruited_by_affiliate_id');
        if (! $leadId || $leadId === (int) $parent->affiliate_id) {
            return null;
        }

        if ($amount < 0) {
            return $this->reverseOverride($parent);
        }

        if (! $this->isActiveProducer($leadId)) {
            return null; // lead no longer has their own paying owners — the override pauses
        }

        $rate     = $this->rate();
        $override = round($amount * $rate / 100, 2);
        if ($override <= 0) {
            return null;
        }

        return app(AffiliateCommissionService::class)->recordEvent([
            'product'              => $parent->product,
            'affiliate_id'         => $leadId,
            'owner_id'             => null, // never expose the recruit's owners to the lead
            'source'               => AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE,
            'external_ref'         => 'ovr-' . $parent->id,
            'parent_commission_id' => $parent->id,
            'recruit_affiliate_id' => $parent->affiliate_id,
            'commission_rate'      => $rate,
            'commission_amount'    => $override,
            'currency'             => $parent->currency ?: 'KES',
            'cadence'              => $parent->cadence,
            'period_month'         => $parent->period_month,
            'period_year'          => $parent->period_year,
        ]);
    }

    /**
     * A reversal of the recruit's commission claws back exactly the override we paid on the
     * original — regardless of whether the program is still on or the lead still qualifies, and
     * never more than was paid (no override was paid → nothing to reverse).
     */
    private function reverseOverride(AffiliateCommission $reversal): ?AffiliateCommission
    {
        $ref = (string) $reversal->external_ref;
        if (! str_ends_with($ref, '-reversal')) {
            return null;
        }
        $original = AffiliateCommission::where('product', $reversal->product)
            ->where('source', $reversal->source)
            ->where('external_ref', substr($ref, 0, -strlen('-reversal')))
            ->first();
        if (! $original) {
            return null;
        }
        $paid = AffiliateCommission::where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)
            ->where('parent_commission_id', $original->id)
            ->first();
        if (! $paid || (float) $paid->commission_amount <= 0) {
            return null;
        }

        return app(AffiliateCommissionService::class)->recordEvent([
            'product'              => $paid->product,
            'affiliate_id'         => $paid->affiliate_id,
            'owner_id'             => null,
            'source'               => AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE,
            'external_ref'         => 'ovr-' . $reversal->id,
            'parent_commission_id' => $reversal->id,
            'recruit_affiliate_id' => $reversal->affiliate_id,
            'commission_rate'      => $paid->commission_rate,
            'commission_amount'    => -1 * abs((float) $paid->commission_amount),
            'currency'             => $paid->currency,
            'cadence'              => $paid->cadence,
            'period_month'         => $reversal->period_month,
            'period_year'          => $reversal->period_year,
        ]);
    }

    // ── Read side (Team page) ───────────────────────────────────────────────

    /**
     * The lead's direct recruits with what each has earned the lead. Shows the recruit's name and
     * progress counts only — never the recruit's owners (those stay private to the recruit).
     */
    public function recruitsFor(int $leadId): Collection
    {
        $recruits = Affiliate::with('user')
            ->where('recruited_by_affiliate_id', $leadId)
            ->orderByDesc('recruited_at')
            ->get();
        if ($recruits->isEmpty()) {
            return collect();
        }

        $earned = AffiliateCommission::where('affiliate_id', $leadId)
            ->where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)
            ->whereIn('recruit_affiliate_id', $recruits->pluck('id'))
            ->groupBy('recruit_affiliate_id')
            ->select('recruit_affiliate_id', DB::raw('SUM(commission_amount) as total'))
            ->pluck('total', 'recruit_affiliate_id');

        return $recruits->map(fn (Affiliate $r) => [
            'name'          => trim((string) optional($r->user)->first_name . ' ' . (string) optional($r->user)->last_name) ?: __('Partner'),
            'joined'        => $r->recruited_at ?? $r->created_at,
            'certified'     => ($r->academy_status ?? null) === 'completed',
            'paying_owners' => $this->payingOwnerCount($r->id),
            'earned_you'    => round((float) ($earned[$r->id] ?? 0), 2),
        ]);
    }

    /** Team income for the lead: [this_month, lifetime]. */
    public function teamEarnings(int $leadId): array
    {
        $base = AffiliateCommission::where('affiliate_id', $leadId)
            ->where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE);

        return [
            'this_month' => round((float) (clone $base)->where('period_month', (int) now()->format('n'))
                ->where('period_year', (int) now()->format('Y'))->sum('commission_amount'), 2),
            'lifetime'   => round((float) (clone $base)->sum('commission_amount'), 2),
        ];
    }

    /**
     * Team income split by the LINE the partner earned on (traced through parent_commission_id),
     * over every line an affiliate can currently earn on — zero lines included, so the lead sees
     * the whole set of channels their team pays them through, not one opaque total.
     *
     * @return array<int, array{source:string,label:string,this_month:float,lifetime:float}>
     */
    public function teamEarningsByLine(int $leadId): array
    {
        $month = (int) now()->format('n');
        $year  = (int) now()->format('Y');

        // LEFT join: if a partner's account (and so their parent rows) was later removed, their overrides
        // still count — under "Earlier partners" — so the lines always add up to the team total.
        $sums = DB::table('affiliate_commissions as o')
            ->leftJoin('affiliate_commissions as p', 'p.id', '=', 'o.parent_commission_id')
            ->where('o.affiliate_id', $leadId)
            ->where('o.source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)
            ->selectRaw("COALESCE(p.source, 'earlier_partners') as source, SUM(o.commission_amount) as lifetime, "
                . 'SUM(CASE WHEN o.period_month = ? AND o.period_year = ? THEN o.commission_amount ELSE 0 END) as this_month', [$month, $year])
            ->groupByRaw("COALESCE(p.source, 'earlier_partners')")
            ->get()
            ->keyBy('source');

        $labels = AffiliateCommissionService::surfacedStreams();
        foreach ($sums->keys() as $source) { // anything earned on a line not (yet) surfaced still shows
            $labels[$source] ??= $source === 'earlier_partners' ? __('Earlier partners') : ucwords(str_replace('_', ' ', (string) $source));
        }

        $lines = [];
        foreach ($labels as $source => $label) {
            $lines[] = [
                'source'     => $source,
                'label'      => $label,
                'this_month' => round((float) ($sums[$source]->this_month ?? 0), 2),
                'lifetime'   => round((float) ($sums[$source]->lifetime ?? 0), 2),
            ];
        }

        return $lines;
    }

    /**
     * Calculator rows — one per live commission line, prefilled with an ILLUSTRATIVE monthly figure
     * a partner might earn on it (derived from the live rates, with the assumption stated) so the
     * lead sees every channel the 5% applies to. The affiliate edits any of them.
     *
     * @return array<int, array{source:string,label:string,default:float,assumption:string}>
     */
    public function calculatorLines(): array
    {
        $recurring = (float) getOption('RECURRING_COMMISSION_RATE', 10);
        $rentPct   = AcademyContentService::AFFILIATE_RENT_PERCENT;
        $screening = (float) getOption('screening_price', 30);
        $agreement = (float) getOption('agreement_price', 50);

        $presets = [
            AFFILIATE_COMMISSION_SOURCE_SUBSCRIPTION => [3 * 1000 * $recurring / 100, __('e.g. 3 owners on a 1,000/month plan')],
            AFFILIATE_COMMISSION_SOURCE_RENT         => [100000 * $rentPct / 100, __('e.g. 1 owner collecting 100,000 rent a month through Centresidence')],
            AFFILIATE_COMMISSION_SOURCE_MARKETPLACE  => [50, __('e.g. a few tenant orders a month')],
            AFFILIATE_COMMISSION_SOURCE_SCREENING    => [4 * $screening * $recurring / 100, __('e.g. 4 paid tenant screenings a month')],
            AFFILIATE_COMMISSION_SOURCE_AGREEMENT    => [2 * $agreement * $recurring / 100, __('e.g. 2 paid e-sign agreements a month')],
            AFFILIATE_COMMISSION_SOURCE_FINANCING    => [0, __('one-off per facility; enter a monthly average if you expect any')],
            AFFILIATE_COMMISSION_SOURCE_GAS_TOKEN    => [0, __('per gas token bought')],
        ];

        $rows = [];
        foreach (AffiliateCommissionService::surfacedStreams() as $source => $label) {
            [$default, $assumption] = $presets[$source] ?? [0, ''];
            $rows[] = ['source' => $source, 'label' => $label, 'default' => round($default), 'assumption' => $assumption];
        }

        return $rows;
    }

    /**
     * Worked example from the LIVE rates (the same one the sitting locked): an owner on a 1,000/mo
     * plan → what the recruit earns, and what the lead earns on top, month 1 and each month after.
     */
    public function workedExample(float $planFee = 1000): array
    {
        $first     = (float) getOption('FIRST_TIME_COMMISSION_RATE', 0);
        $recurring = (float) getOption('RECURRING_COMMISSION_RATE', 0);
        $months    = max(1, (int) getOption('RECURRING_COMMISSION_MONTHS', 24));
        $rate      = $this->rate();

        $recruitFirst = round($planFee * $first / 100, 2);
        $recruitNext  = round($planFee * $recurring / 100, 2);
        $leadFirst    = round($recruitFirst * $rate / 100, 2);
        $leadNext     = round($recruitNext * $rate / 100, 2);

        return [
            'plan_fee'       => $planFee,
            'months'         => $months,
            'recruit_first'  => $recruitFirst,
            'recruit_next'   => $recruitNext,
            'recruit_total'  => round($recruitFirst + $recruitNext * ($months - 1), 2),
            'lead_first'     => $leadFirst,
            'lead_next'      => $leadNext,
            'lead_total'     => round($leadFirst + $leadNext * ($months - 1), 2),
        ];
    }
}
