<?php

namespace App\Services\OwnerAdvisor;

use App\Models\OwnerSuggestionDismissal;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Schema;

/**
 * The Owner Upgrade Advisor — honest, personalised in-app nudges that pull an owner toward the
 * domain that is genuinely best for them (see the "Rails, Not Seats" pricing note). Suggestions
 * are computed LIVE from the owner's current state (plan, units, rent, infra), so they are always
 * accurate and never go stale; the ONLY persisted state is a per-owner dismissal/snooze.
 *
 * A DELIBERATELY SEPARATE rail from the affiliate lead-suggestion engine — no shared tables,
 * models or services — so the two can never entangle or regress each other.
 */
class OwnerAdvisorService
{
    /** Default snooze when an owner dismisses a nudge (days). */
    private const SNOOZE_DAYS = 30;

    /** All currently-visible suggestions for an owner, highest priority first. */
    public function suggestionsFor(int $userId): array
    {
        // A lapsed plan in grace or paused has ONE job: renew or switch plan (the standing card +
        // banner say so). Any other nudge would be noise, and getCurrentPlan() returns nothing for
        // a lapsed plan, so the rules would wrongly treat a paying owner as a Free one.
        if (app(\App\Services\OwnerStandingService::class)->state($userId) !== \App\Services\OwnerStandingService::ACTIVE) {
            return [];
        }

        $candidates = $this->rules($this->state($userId));

        // Drop anything the owner has dismissed and not yet un-snoozed.
        $hidden  = $this->activeDismissalKeys($userId);
        $visible = array_filter($candidates, fn (OwnerSuggestion $s) => ! in_array($s->key, $hidden, true));

        usort($visible, fn (OwnerSuggestion $a, OwnerSuggestion $b) => $b->weight() <=> $a->weight());

        return array_values($visible);
    }

    /**
     * Run the rules against a supplied state → the candidate suggestions (pure; no DB). Public so the
     * rule logic is directly testable with crafted states, independent of the plan-join in state().
     *
     * @return array<int,OwnerSuggestion>
     */
    public function rules(array $state): array
    {
        // Order matters for ties (equal priority): VALUE-EXPOSURE first — the philosophy is to show
        // owners the value already in the platform (SMS, marketplace, agreements, screening), which
        // earns the upgrade; the Transaction/financing push comes after. As an owner adopts a feature
        // its nudge stops firing and the next surfaces, so the advisor walks them through the value.
        return array_values(array_filter([
            $this->ruleAddProducts($state),
            $this->ruleTrySms($state),
            $this->ruleTryAgreements($state),
            $this->ruleTryScreening($state),
            $this->ruleUpgradeForUsage($state),
            $this->ruleUpgradeTransaction($state),
            $this->ruleFinancing($state),
            $this->ruleApproachingCap($state),
        ]));
    }

    /** The top N suggestions (for a compact dashboard surface). */
    public function topFor(int $userId, int $limit = 1): array
    {
        return array_slice($this->suggestionsFor($userId), 0, max(1, $limit));
    }

    /** Dismiss/snooze one suggestion for an owner (cross-device, unlike the old localStorage). */
    public function dismiss(int $userId, string $key, ?int $days = self::SNOOZE_DAYS): void
    {
        try {
            if (! Schema::hasTable('owner_suggestion_dismissals')) {
                return;
            }
            OwnerSuggestionDismissal::updateOrCreate(
                ['owner_user_id' => $userId, 'suggestion_key' => $key],
                ['snoozed_until' => $days ? now()->addDays($days) : null]
            );
        } catch (\Throwable $e) {
            // a dismiss never breaks the page
        }
    }

    /** Suggestion keys currently hidden for this owner (indefinite, or snooze not yet elapsed). */
    public function activeDismissalKeys(int $userId): array
    {
        try {
            if (! Schema::hasTable('owner_suggestion_dismissals')) {
                return [];
            }

            return OwnerSuggestionDismissal::where('owner_user_id', $userId)->get()
                ->filter(fn (OwnerSuggestionDismissal $d) => $d->isActive())
                ->pluck('suggestion_key')->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The owner's current, advisor-relevant state — computed once per request. Fully guarded so a
     * missing table/column (bare install) degrades to "no suggestions", never a broken dashboard.
     *
     * @return array{pricingModel:string,unitCap:int,unitsUsed:int,rentGmv:float,hasModule:bool,hasProperty:bool}
     */
    private function state(int $userId): array
    {
        $default = [
            'pricingModel' => 'free', 'unitCap' => 30, 'unitsUsed' => 0, 'rentGmv' => 0.0,
            'hasModule' => false, 'hasProperty' => false, 'hasTenants' => false,
            'hasProducts' => true, 'hasAgreements' => true, 'hasScreened' => true, 'usedSms' => true,
            'screeningMetered' => false, 'agreementMetered' => false,
        ];

        try {
            $plan = app(SubscriptionService::class)->getCurrentPlan($userId);

            $unitsUsed = PropertyUnit::whereHas('property', fn ($q) => $q->where('owner_user_id', $userId))->count();
            $rentGmv   = (float) Tenant::where('owner_user_id', $userId)
                ->where('status', TENANT_STATUS_ACTIVE)->sum('general_rent');
            $hasTenants = Tenant::where('owner_user_id', $userId)->where('status', TENANT_STATUS_ACTIVE)->exists();

            // Scope modules via the owner's properties (property_modules has no owner_user_id and
            // its `owner_id` semantics are ambiguous — property.owner_user_id is unambiguous).
            $propertyIds = Property::where('owner_user_id', $userId)->pluck('id');
            $hasProperty = $propertyIds->isNotEmpty();

            $hasModule = false;
            if ($hasProperty && Schema::hasTable('property_modules')) {
                $hasModule = \App\Centresidence\Models\PropertyModule::whereIn('property_id', $propertyIds)
                    ->where('status', \App\Centresidence\Models\PropertyModule::STATUS_ACTIVE)->exists();
            }

            // "Has the owner tried feature X?" — drives the value-exposure nudges. Default true (no
            // nudge) so a missing table never nags. exists() calls are cheap (indexed owner scope).
            $has = fn (string $table, callable $q) => Schema::hasTable($table) && $q();
            $hasProducts   = $has('products', fn () => \App\Models\Product::where('owner_user_id', $userId)->exists());
            $hasAgreements = $has('agreements', fn () => \App\Models\Agreement::where('owner_user_id', $userId)->exists());
            $hasScreened   = $has('tenant_screening_lookups', fn () => \Illuminate\Support\Facades\DB::table('tenant_screening_lookups')->where('owner_user_id', $userId)->exists());
            $usedSms       = $has('owner_credit_transactions', fn () => \Illuminate\Support\Facades\DB::table('owner_credit_transactions')->where('owner_user_id', $userId)->where('bucket', 'sms')->exists());

            // "Has the owner HIT a free-tier meter this month?" — the realized-usage upgrade signals
            // (distinct from the "has tried X" flags above). Counts this calendar month's free-billed
            // use against the config quota; 0 quota or a missing table → not metered (safe).
            $monthMeter = function (string $table, string $quotaOpt, int $quotaDefault) use ($userId): bool {
                $quota = (int) getOption($quotaOpt, $quotaDefault);
                if ($quota <= 0 || ! Schema::hasTable($table)) {
                    return false;
                }
                $used = \Illuminate\Support\Facades\DB::table($table)
                    ->where('owner_user_id', $userId)->where('billed_as', 'free')
                    ->whereYear('created_at', now()->year)->whereMonth('created_at', now()->month)->count();

                return $used >= $quota;
            };
            $screeningMetered = $monthMeter('tenant_screening_lookups', 'screening_free_quota', 5);
            $agreementMetered = $monthMeter('agreements', 'agreement_free_quota', 10);

            return [
                'pricingModel' => $plan->pricing_model ?? 'free',
                'unitCap'      => (int) ($plan->max_unit ?? 30),
                'unitsUsed'    => (int) $unitsUsed,
                'rentGmv'      => $rentGmv,
                'hasModule'    => $hasModule,
                'hasProperty'  => $hasProperty,
                'hasTenants'   => (bool) $hasTenants,
                'hasProducts'  => (bool) $hasProducts,
                'hasAgreements'=> (bool) $hasAgreements,
                'hasScreened'  => (bool) $hasScreened,
                'usedSms'      => (bool) $usedSms,
                'screeningMetered' => $screeningMetered,
                'agreementMetered' => $agreementMetered,
            ];
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** Resolve a route by name, degrading to home if it isn't registered (never throws). */
    private function url(string $name, $param = null): string
    {
        return \Illuminate\Support\Facades\Route::has($name)
            ? ($param === null ? route($name) : route($name, $param))
            : url('/');
    }

    // ── Value-exposure rules (free owners) — surface the value already in the platform ──────────
    // Each fires only when the feature is UNUSED and the owner has the context to benefit; as soon
    // as they try it the nudge stops and the next value nudge surfaces.

    /**
     * Any owner with a property but no shop → open a marketplace (an income stream). Deliberately
     * NOT gated by tier: selling water/gas/essentials to tenants is a good, revenue-positive feature
     * on every plan, so a paid owner who hasn't tried the marketplace gets the same nudge.
     */
    private function ruleAddProducts(array $s): ?OwnerSuggestion
    {
        if (! $s['hasProperty'] || $s['hasProducts']) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'try_marketplace', category: 'value', priority: 'medium',
            title: __('Earn more: open a shop for your tenants'),
            body: __('List products your tenants need — water, gas, essentials — and sell them right inside the app. An extra income stream, no extra platform.'),
            ctaLabel: __('Set up My Shop'),
            ctaUrl: $this->url('owner.products.index'),
            meta: []
        );
    }

    /** Free owner with tenants who hasn't used SMS → reach tenants instantly. */
    private function ruleTrySms(array $s): ?OwnerSuggestion
    {
        if ($s['pricingModel'] !== 'free' || ! $s['hasTenants'] || $s['usedSms']) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'try_sms', category: 'value', priority: 'medium',
            title: __('Let SMS do your rent follow-up'),
            body: __('Chasing tenants one by one eats your month. Automated SMS reminders carry a one-tap pay link, so tenants pay straight from the text — no calls, no WhatsApp round-ups. It\'s the surest way to get paid on time and the biggest time-saver in the app. Top up credits to switch it on.'),
            ctaLabel: __('Explore SMS'),
            ctaUrl: $this->url('owner.sms.credits.index'),
            learnLabel: __('What SMS can do for you'),
            learnUrl: $this->url('owner.kb.article', 'ow-sms-what-sends'),
            meta: []
        );
    }

    /** Free owner with tenants but no agreements → send a lease to e-sign. */
    private function ruleTryAgreements(array $s): ?OwnerSuggestion
    {
        if ($s['pricingModel'] !== 'free' || ! $s['hasTenants'] || $s['hasAgreements']) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'try_agreements', category: 'value', priority: 'medium',
            title: __('Sign leases in-app — no printing'),
            body: __('Send a tenancy agreement and have your tenant sign it on their phone, with a certified copy on file. Faster, safer, paperless.'),
            ctaLabel: __('Send an agreement'),
            ctaUrl: $this->url('owner.agreement.index'),
            meta: []
        );
    }

    /** Free owner with tenants who hasn't screened → check a tenant's payment record. */
    private function ruleTryScreening(array $s): ?OwnerSuggestion
    {
        if ($s['pricingModel'] !== 'free' || ! $s['hasTenants'] || $s['hasScreened']) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'try_screening', category: 'value', priority: 'medium',
            title: __('Know a tenant before you sign'),
            body: __('Screening shows a prospective tenant\'s objective rental payment record — on-time history, arrears and more — so you rent with confidence.'),
            ctaLabel: __('Try screening'),
            ctaUrl: $this->url('owner.screening.index'),
            meta: []
        );
    }

    // ── Upgrade / growth rules ──────────────────────────────────────────────────

    /**
     * Free owner who is ACTIVELY feeling a free-tier meter — screening or agreement cap hit this
     * month, or using SMS at the premium free rate → upgrade, where those are unlimited / cheaper.
     * The outcome-based complement to the on-page upsells: it fires only once the owner has shown
     * the usage, so it never nags a light user, and it's distinct from the "try X" value nudges
     * (which fire when the feature is UNUSED). High priority when a hard meter is actually blocking.
     */
    private function ruleUpgradeForUsage(array $s): ?OwnerSuggestion
    {
        if (($s['pricingModel'] ?? 'free') !== 'free') {
            return null;
        }

        $hits = [];
        if (! empty($s['screeningMetered'])) { $hits[] = __('unlimited tenant screening'); }
        if (! empty($s['agreementMetered'])) { $hits[] = __('unlimited agreements'); }
        if (! empty($s['usedSms']))          { $hits[] = __('SMS at about a third of the price'); }

        if (empty($hits)) {
            return null;
        }

        // A hit screening/agreement cap is a hard block ("can't do more without paying"); SMS alone
        // is a softer standing-saving nudge.
        $hardHit = ! empty($s['screeningMetered']) || ! empty($s['agreementMetered']);
        $list    = $this->humanJoin($hits);

        return new OwnerSuggestion(
            key: 'upgrade_for_usage',
            category: 'upgrade',
            priority: $hardHit ? 'high' : 'medium',
            title: $hardHit ? __('You\'ve hit a free-plan limit') : __('Your usage would cost less on a paid plan'),
            body: $hardHit
                ? __('You\'re making real use of the platform. A paid plan unlocks :list — no monthly caps, no per-use fees.', ['list' => $list])
                : __('On the Free plan you pay as you go. A paid plan includes :list, so the more you use, the more you save.', ['list' => $list]),
            ctaLabel: __('See plans'),
            ctaUrl: $this->url('owner.subscription.index', ['current_plan' => 'no']),
            meta: ['hits' => $hits]
        );
    }

    /** Join phrases naturally: "a", "a and b", "a, b and c". */
    private function humanJoin(array $items): string
    {
        $items = array_values(array_filter($items));
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' ' . __('and') . ' ' . $last;
    }

    /** The Transaction fee, as a percent of rent collected (config; 1 by default). */
    public static function transactionFeePercent(): float
    {
        return (float) config('centresidence.billing.transaction_fee_percentage', config('centresidence.transaction_fee_percentage', 1));
    }

    /** What Transaction costs an owner per month on a given monthly rent roll. */
    public static function transactionMonthlyCost(float $rentRoll): float
    {
        return round($rentRoll * self::transactionFeePercent() / 100, 2);
    }

    /** Free owner with real rent → the Transaction pull (their 1% cost, plus what it unlocks). */
    private function ruleUpgradeTransaction(array $s): ?OwnerSuggestion
    {
        if ($s['pricingModel'] !== 'free' || $s['rentGmv'] <= 0) {
            return null;
        }

        $monthly = (int) round(self::transactionMonthlyCost($s['rentGmv']));

        return new OwnerSuggestion(
            key: 'upgrade_transaction',
            category: 'upgrade',
            priority: 'medium',
            title: __('Get more from Centresidence as you grow'),
            body: __('Collecting rent through Transaction costs about :amt/mo for you — and unlocks financing (repaid from rent), lower marketplace fees and an in-app wallet. Not sure which mode suits you? It depends on your rent volume and whether you want to finance.', ['amt' => 'KES ' . number_format($monthly)]),
            ctaLabel: __('See Transaction'),
            ctaUrl: $this->url('owner.subscription.index'),
            learnLabel: __('Which payment mode fits you?'),
            learnUrl: $this->url('owner.kb.article', 'ow-pricing-modes'),
            meta: ['rent_gmv' => $s['rentGmv'], 'monthly_1pct' => $monthly]
        );
    }

    /** No smart infrastructure yet → finance meters/locks (the Finance-OS magnet, repaid from rent). */
    private function ruleFinancing(array $s): ?OwnerSuggestion
    {
        if ($s['hasModule'] || ! $s['hasProperty']) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'financing',
            category: 'financing',
            priority: 'medium',
            title: __('Boost your property cashflow with smart modules'),
            body: __('Add water/gas meters, smart locks and more — finance them through a partner (repaid from rent) or self-finance and own them outright.'),
            ctaLabel: __('Explore modules'),
            ctaUrl: $this->url('owner.financing.index'),
            meta: []
        );
    }

    /** Free owner nearing the 30-unit ceiling → informational, never punitive. */
    private function ruleApproachingCap(array $s): ?OwnerSuggestion
    {
        if ($s['pricingModel'] !== 'free' || $s['unitsUsed'] < 25) {
            return null;
        }

        return new OwnerSuggestion(
            key: 'approaching_cap',
            category: 'cap',
            priority: 'medium',
            title: __('You are at :used of :cap free units', ['used' => $s['unitsUsed'], 'cap' => $s['unitCap']]),
            body: __('As your portfolio grows, a paid plan lowers your fees and unlocks financing. See what each plan adds — no rush.'),
            ctaLabel: __('Compare plans'),
            ctaUrl: $this->url('owner.subscription.index'),
            meta: ['units_used' => $s['unitsUsed'], 'unit_cap' => $s['unitCap']]
        );
    }
}
