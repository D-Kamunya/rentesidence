<?php

namespace Tests\Feature\Affiliate;

use App\Http\Controllers\Affiliates\TeamController;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Services\AffiliateService;
use App\Services\AffiliateTeamService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Affiliate team program (sitting 2026-11-15/26/27). The money rules under test:
 *  - the lead's override = TEAM_OVERRIDE_RATE % of the recruit's commission, a SEPARATE row paid on
 *    top; the recruit's own commission is never touched;
 *  - one level only; no override without the lead having their own PAYING owners (and it pauses
 *    when they stop); nothing when the program is off;
 *  - reverses with its parent, idempotent, and can never cost the recruit their own commission;
 *  - attribution only for brand-new accounts from an eligible lead's link; the lead never sees the
 *    recruit's owners.
 */
class TeamProgramTest extends TestCase
{
    private const LEAD = 1, RECRUIT = 2, SUB_RECRUIT = 3;
    private const LEAD_OWNER = 10, RECRUIT_OWNER = 20;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        config(['settings' => [
            'TEAM_PROGRAM_ENABLED' => 1, 'TEAM_OVERRIDE_RATE' => 5,
            'TEAM_MIN_PAYING_OWNERS' => 1, 'TEAM_ACTIVE_DAYS' => 60,
            'FIRST_TIME_COMMISSION_RATE' => 40, 'RECURRING_COMMISSION_RATE' => 10, 'RECURRING_COMMISSION_MONTHS' => 24,
        ]]);
        View::getFinder()->prependLocation(__DIR__ . '/dashboard-views');

        Schema::create('users', function ($t) { $t->id(); $t->timestamp('email_verified_at')->nullable(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->integer('status')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->boolean('must_change_password')->default(0); $t->string('verify_token')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('referral_code')->nullable(); $t->unsignedBigInteger('recruited_by_affiliate_id')->nullable(); $t->timestamp('recruited_at')->nullable(); $t->string('academy_status')->nullable(); $t->string('country')->nullable(); $t->string('county')->nullable(); $t->string('town')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamps(); $t->softDeletes(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_commissions', function ($t) {
            $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('product')->default('property_management'); $t->string('source')->nullable(); $t->string('external_ref')->nullable();
            $t->unsignedBigInteger('parent_commission_id')->nullable(); $t->unsignedBigInteger('recruit_affiliate_id')->nullable();
            $t->string('type')->nullable(); $t->decimal('subscription_amount', 14, 2)->default(0);
            $t->unsignedBigInteger('subscription_id')->nullable(); $t->unsignedBigInteger('subscription_payment_id')->nullable();
            $t->decimal('commission_amount', 14, 2)->default(0); $t->decimal('commission_rate', 8, 4)->default(0);
            $t->string('currency', 8)->default('KES'); $t->string('cadence', 20)->nullable(); $t->unsignedBigInteger('order_id')->nullable();
            $t->integer('period_month'); $t->integer('period_year'); $t->timestamps();
            $t->unique(['product', 'source', 'external_ref']);
        });
        Schema::create('affiliate_commission_payments', function ($t) {
            $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->integer('period_month'); $t->integer('period_year');
            foreach (['total_new_clients', 'total_recurring_clients'] as $c) { $t->integer($c)->default(0); }
            foreach (['new_commissions_amount', 'recurring_commissions_amount', 'total_commission_payout', 'new_commission_payout', 'recurring_commission_payout', 'rent_commissions_amount', 'rent_commission_payout', 'marketplace_commissions_amount', 'marketplace_commission_payout'] as $c) { $t->decimal($c, 14, 2)->default(0); }
            $t->timestamp('digest_notified_at')->nullable(); $t->timestamps(); $t->unique(['affiliate_id', 'period_month', 'period_year']);
        });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->integer('status')->default(1); $t->string('pricing_model')->nullable(); $t->integer('is_trail')->nullable(); $t->date('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('subscription_orders', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); $t->integer('payment_status')->default(0); $t->decimal('transaction_amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoices', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('orders', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id')->nullable(); $t->integer('payment_status')->default(0); $t->unsignedBigInteger('gateway_id')->nullable(); $t->unsignedBigInteger('bank_id')->nullable(); $t->decimal('transaction_amount', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->timestamps(); });
        DB::table('currencies')->insert(['currency_code' => 'KES', 'symbol' => 'KSh', 'currency_placement' => 'before', 'current_currency' => 'on']);
        Schema::create('affiliate_withdrawals', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->decimal('amount', 14, 2)->default(0); $t->integer('status')->default(0); $t->string('phone')->nullable(); $t->string('settlement_method')->nullable(); $t->string('mpesa_reference')->nullable(); $t->string('transaction_id')->nullable(); $t->timestamp('processed_at')->nullable(); $t->text('notes')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->string('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->integer('is_seen')->default(0); $t->timestamps(); });

        DB::table('users')->insert([
            ['id' => 100, 'first_name' => 'Lena', 'last_name' => 'Lead', 'email' => 'lead@example.test', 'contact_number' => '0711000100'],
            ['id' => 200, 'first_name' => 'Rafa', 'last_name' => 'Recruit', 'email' => 'recruit@example.test', 'contact_number' => '0711000200'],
            ['id' => 300, 'first_name' => 'Sam', 'last_name' => 'Sub', 'email' => 'sub@example.test', 'contact_number' => '0711000300'],
            ['id' => 1000, 'first_name' => 'Lead', 'last_name' => 'Owner', 'email' => 'lo@example.test', 'contact_number' => null],
            ['id' => 2000, 'first_name' => 'Secret', 'last_name' => 'Landlord', 'email' => 'ro@example.test', 'contact_number' => null],
        ]);
        DB::table('affiliates')->insert([
            ['id' => self::LEAD, 'user_id' => 100, 'referral_code' => 'LENA1', 'recruited_by_affiliate_id' => null, 'academy_status' => 'completed'],
            ['id' => self::RECRUIT, 'user_id' => 200, 'referral_code' => 'RAFA2', 'recruited_by_affiliate_id' => self::LEAD, 'academy_status' => 'completed'],
            ['id' => self::SUB_RECRUIT, 'user_id' => 300, 'referral_code' => 'SAM3', 'recruited_by_affiliate_id' => self::RECRUIT, 'academy_status' => null],
        ]);
        DB::table('owners')->insert([
            ['id' => self::LEAD_OWNER, 'user_id' => 1000, 'affiliate_id' => self::LEAD],
            ['id' => self::RECRUIT_OWNER, 'user_id' => 2000, 'affiliate_id' => self::RECRUIT],
        ]);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function svc(): AffiliateCommissionService
    {
        return app(AffiliateCommissionService::class);
    }

    private function team(): AffiliateTeamService
    {
        return app(AffiliateTeamService::class);
    }

    private function earn(int $affiliateId, ?int $ownerId, string $ref, float $amount, string $source = AFFILIATE_COMMISSION_SOURCE_RENT): AffiliateCommission
    {
        return $this->svc()->recordEvent([
            'affiliate_id' => $affiliateId, 'owner_id' => $ownerId, 'source' => $source, 'external_ref' => $ref,
            'commission_rate' => 0.15, 'commission_amount' => $amount, 'currency' => 'KES', 'cadence' => 'recurring',
            'period_month' => (int) now()->format('n'), 'period_year' => (int) now()->format('Y'),
        ]);
    }

    /** The lead has one paying owner: a recent commission they earned on their own owner. */
    private function leadIsProducing(): void
    {
        $this->earn(self::LEAD, self::LEAD_OWNER, 'lead-own-1', 50);
    }

    private function overrides(?int $affiliateId = null)
    {
        return AffiliateCommission::where('source', AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE)
            ->when($affiliateId, fn ($q) => $q->where('affiliate_id', $affiliateId))->get();
    }

    // ── the override ───────────────────────────────────────────────────────

    public function test_lead_earns_override_on_top_and_recruit_keeps_full_commission(): void
    {
        $this->leadIsProducing();
        $parent = $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $this->assertSame(150.0, (float) $parent->fresh()->commission_amount, 'recruit row untouched');
        $ovr = $this->overrides(self::LEAD)->sole();
        $this->assertSame(7.5, (float) $ovr->commission_amount);           // 5% of 150
        $this->assertNull($ovr->owner_id);                                   // recruit's owner never attached to the lead
        $this->assertSame($parent->id, (int) $ovr->parent_commission_id);
        $this->assertSame(self::RECRUIT, (int) $ovr->recruit_affiliate_id);
        $this->assertSame('ovr-' . $parent->id, $ovr->external_ref);

        // Payable: in the lead's period total (withdrawable balance); recruit's total is their full 150.
        $this->assertSame(57.5, $this->svc()->getLifeTimeGrossCommissions(self::LEAD));
        $this->assertSame(150.0, $this->svc()->getLifeTimeGrossCommissions(self::RECRUIT));
    }

    public function test_no_override_when_the_program_is_off(): void
    {
        $this->leadIsProducing();
        config(['settings.TEAM_PROGRAM_ENABLED' => 0]);

        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $this->assertCount(0, $this->overrides());
    }

    public function test_no_override_when_the_lead_has_no_paying_owners(): void
    {
        // Lead's owner exists but generates nothing (a free owner collecting rent off-platform).
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $this->assertCount(0, $this->overrides());
        $this->assertSame(0, $this->team()->payingOwnerCount(self::LEAD));
    }

    public function test_override_pauses_once_the_lead_stops_producing(): void
    {
        $own = $this->earn(self::LEAD, self::LEAD_OWNER, 'lead-own-1', 50);
        DB::table('affiliate_commissions')->where('id', $own->id)->update(['created_at' => now()->subDays(61)]);

        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $this->assertCount(0, $this->overrides());
    }

    public function test_one_level_only(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'recruit-own-1', 40); // recruit is a producer too → override 2.00 to lead

        // Sub-recruit (recruited by the RECRUIT) earns: only the recruit gets an override.
        $p = $this->earn(self::SUB_RECRUIT, null, 'sub-order-1', 200);

        $toRecruit = $this->overrides(self::RECRUIT);
        $this->assertCount(1, $toRecruit);
        $this->assertSame(10.0, (float) $toRecruit->first()->commission_amount);
        $this->assertSame($p->id, (int) $toRecruit->first()->parent_commission_id);

        // The lead got exactly one override (on the recruit's own sale) — nothing from the sub-recruit,
        // and the recruit's override row never generated a second-level override.
        $toLead = $this->overrides(self::LEAD);
        $this->assertCount(1, $toLead);
        $this->assertSame(2.0, (float) $toLead->first()->commission_amount);
        $this->assertSame(0, AffiliateCommission::whereIn('parent_commission_id', $toRecruit->pluck('id'))->count());
    }

    public function test_override_is_idempotent_with_its_parent(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150); // webhook re-fired

        $this->assertCount(1, $this->overrides());
        $this->assertSame(57.5, $this->svc()->getLifeTimeGrossCommissions(self::LEAD));
    }

    public function test_override_reverses_with_its_parent_even_after_the_program_is_switched_off(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '55', 30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);
        $this->assertSame(1.5, (float) $this->overrides(self::LEAD)->sum('commission_amount'));

        config(['settings.TEAM_PROGRAM_ENABLED' => 0]);
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '55-reversal', -30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);

        $rows = $this->overrides(self::LEAD);
        $this->assertCount(2, $rows);
        $this->assertSame(0.0, round((float) $rows->sum('commission_amount'), 2));
        $this->assertSame(50.0, $this->svc()->getLifeTimeGrossCommissions(self::LEAD)); // back to own sales only
    }

    public function test_a_suspended_or_archived_lead_earns_no_override_but_the_recruit_keeps_earning(): void
    {
        $this->leadIsProducing();
        DB::table('affiliates')->where('id', self::LEAD)->update(['status' => AFFILIATE_STATUS_INACTIVE]); // suspended

        $parent = $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-s', 150);
        $this->assertSame(150.0, (float) $parent->commission_amount, 'recruit unaffected');
        $this->assertCount(0, $this->overrides(), 'no override to a suspended lead');

        DB::table('affiliates')->where('id', self::LEAD)->update(['status' => AFFILIATE_STATUS_ACTIVE]);
        Affiliate::find(self::LEAD)->delete(); // archived
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-a', 150);
        $this->assertCount(0, $this->overrides(), 'no override to an archived lead');
    }

    public function test_an_archived_recruits_refund_still_claws_back_the_leads_override(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '88', 30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);
        $this->assertSame(1.5, (float) $this->overrides(self::LEAD)->sum('commission_amount'));

        DB::table('affiliates')->where('id', self::RECRUIT)->update(['status' => AFFILIATE_STATUS_INACTIVE, 'deleted_at' => now()]); // archived
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '88-reversal', -30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);

        $this->assertSame(0.0, round((float) $this->overrides(self::LEAD)->sum('commission_amount'), 2), 'override clawed back');
    }

    public function test_a_suspended_or_archived_leads_team_link_does_not_attribute(): void
    {
        $this->leadIsProducing();
        $this->assertSame(self::LEAD, $this->team()->recruiterForLink('LENA1', 'new@example.test')?->id);

        DB::table('affiliates')->where('id', self::LEAD)->update(['status' => AFFILIATE_STATUS_INACTIVE]);
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test'), 'suspended');

        DB::table('affiliates')->where('id', self::LEAD)->update(['status' => AFFILIATE_STATUS_ACTIVE, 'deleted_at' => now()]);
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test'), 'archived');
    }

    public function test_a_reversal_never_claws_back_an_override_that_was_never_paid(): void
    {
        // No paying owners when the sale happened → no override; then the sale is refunded.
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '77', 30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '77-reversal', -30, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);

        $this->assertCount(0, $this->overrides());
    }

    public function test_an_override_failure_never_loses_the_recruits_own_commission(): void
    {
        $this->app->instance(AffiliateTeamService::class, new class extends AffiliateTeamService {
            public function applyOverride(AffiliateCommission $parent): ?AffiliateCommission
            {
                throw new \RuntimeException('boom');
            }
        });

        $parent = $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $this->assertTrue($parent->exists);
        $this->assertSame(1, AffiliateCommission::where('external_ref', 'order-9')->count());
        $this->assertSame(150.0, $this->svc()->getLifeTimeGrossCommissions(self::RECRUIT));
    }

    // ── what "paying" means ─────────────────────────────────────────────────

    public function test_transaction_owner_with_recent_gateway_rent_counts_and_a_bank_deposit_does_not(): void
    {
        DB::table('owner_packages')->insert(['user_id' => 1000, 'status' => 1, 'pricing_model' => 'transaction', 'end_date' => now()->addYears(50)]);
        DB::table('invoices')->insert(['id' => 5, 'owner_user_id' => 1000]);

        DB::table('orders')->insert(['invoice_id' => 5, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'gateway_id' => null, 'bank_id' => 3, 'updated_at' => now()]);
        $this->assertSame(0, $this->team()->payingOwnerCount(self::LEAD), 'manual bank deposit never passed through us');

        DB::table('orders')->insert(['invoice_id' => 5, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'gateway_id' => 1, 'updated_at' => now()]);
        $this->assertSame(1, $this->team()->payingOwnerCount(self::LEAD));
    }

    public function test_a_live_paid_subscription_counts_and_a_trial_does_not(): void
    {
        DB::table('owner_packages')->insert(['user_id' => 1000, 'status' => 1, 'pricing_model' => 'subscription', 'is_trail' => 1, 'end_date' => now()->addMonth()]);
        $this->assertSame(0, $this->team()->payingOwnerCount(self::LEAD));

        DB::table('owner_packages')->update(['is_trail' => 0]);
        $this->assertSame(0, $this->team()->payingOwnerCount(self::LEAD), 'no real paid order behind it yet');

        DB::table('subscription_orders')->insert(['user_id' => 1000, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'transaction_amount' => 12000, 'created_at' => now()->subMonths(5)]);
        $this->assertSame(1, $this->team()->payingOwnerCount(self::LEAD), 'yearly subscriber between renewals');
    }

    // ── attribution ─────────────────────────────────────────────────────────

    public function test_team_link_attributes_only_to_an_eligible_lead_and_never_to_yourself(): void
    {
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test'), 'lead not producing yet');

        $this->leadIsProducing();
        $this->assertSame(self::LEAD, $this->team()->recruiterForLink('lena1', 'new@example.test')?->id);
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'LEAD@example.test'), 'own email');
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test', '0711 000 100'), 'own phone');
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test', '+254 711 000 100'), 'own phone, international format');
        $this->assertSame(self::LEAD, $this->team()->recruiterForLink('LENA1', 'new@example.test', '0722 000 100')?->id, 'a different number still attributes');
        $this->assertNull($this->team()->recruiterForLink('NOPE', 'new@example.test'));

        config(['settings.TEAM_PROGRAM_ENABLED' => 0]);
        $this->assertNull($this->team()->recruiterForLink('LENA1', 'new@example.test'), 'program off');
    }

    public function test_a_new_account_from_a_team_link_is_linked_and_the_lead_is_told(): void
    {
        $user = app(AffiliateService::class)->registerAffiliate([
            'first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.test', 'contact_number' => '0711999000',
            'recruited_by_affiliate_id' => self::LEAD,
        ]);

        $aff = Affiliate::where('user_id', $user->id)->first();
        $this->assertSame(self::LEAD, (int) $aff->recruited_by_affiliate_id);
        $this->assertNotNull($aff->recruited_at);
        $this->assertSame(1, DB::table('notifications')->where('user_id', 100)->where('title', 'like', '%joined your team%')->count());
    }

    // ── the Team page ───────────────────────────────────────────────────────

    private function teamPage(int $userId): string
    {
        Auth::login(User::find($userId));

        return app(TeamController::class)->index()->render();
    }

    public function test_locked_page_shows_the_calculator_and_what_unlocks_it_but_no_team_link(): void
    {
        $html = $this->teamPage(100);

        $this->assertStringContainsString('What could a team earn you?', $html);
        $this->assertStringContainsString('One level', $html);
        $this->assertStringContainsString('unlocks once you have 1 paying owner', $html);
        $this->assertStringNotContainsString('team=LENA1', $html);
        $this->assertStringNotContainsString('wa.me', $html); // no share links while locked
    }

    public function test_unlocked_page_gives_the_team_link_and_lists_partners_without_their_owners(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $html = $this->teamPage(100);

        $this->assertStringContainsString('team=LENA1', $html);
        // One-tap share links carry the SAME team link (url-encoded), copy still there.
        $enc = rawurlencode(route('affiliate.apply', ['team' => 'LENA1']));
        foreach (['https://wa.me/?text=', 'facebook.com/sharer/sharer.php?u=' . $enc, 'twitter.com/intent/tweet', 't.me/share/url?url=' . $enc, 'linkedin.com/sharing/share-offsite/?url=' . $enc, 'mailto:?subject=', 'sms:?&amp;body='] as $needle) {
            $this->assertStringContainsString($needle, $html, "share link $needle");
        }
        $this->assertStringContainsString('id="tmCopy"', $html);
        $this->assertStringContainsString('Rafa Recruit', $html);
        $this->assertStringContainsString('Ksh 7.50', $html);              // earned you
        $this->assertStringNotContainsString('Secret', $html);             // the recruit's owner stays private
        $this->assertStringNotContainsString('Sam Sub', $html);            // not a direct recruit of the lead
    }

    public function test_team_earnings_are_split_by_the_line_the_partner_earned_on(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);                                              // rent → 7.50
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'scr-1', 60, AFFILIATE_COMMISSION_SOURCE_SCREENING);           // → 3.00
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '55', 40, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);             // → 2.00
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, '55-reversal', -40, AFFILIATE_COMMISSION_SOURCE_MARKETPLACE);   // → -2.00

        $lines = collect($this->team()->teamEarningsByLine(self::LEAD))->keyBy('source');

        $this->assertSame(7.5, $lines['rent']['lifetime']);
        $this->assertSame(3.0, $lines['screening']['this_month']);
        $this->assertSame(0.0, $lines['marketplace']['lifetime']);      // the reversal nets it out
        $this->assertSame(0.0, $lines['subscription']['lifetime']);     // zero lines still listed
        $this->assertSame(10.5, round($lines->sum('lifetime'), 2));     // = the team total
        $this->assertSame(10.5, $this->team()->teamEarnings(self::LEAD)['lifetime']);

        // A partner's account later removed (their parent rows go with it): their overrides still
        // count, under "Earlier partners", so the lines keep adding up to the team total.
        DB::table('affiliate_commissions')->where('affiliate_id', self::RECRUIT)->delete();
        $lines = collect($this->team()->teamEarningsByLine(self::LEAD))->keyBy('source');
        $this->assertSame(10.5, $lines['earlier_partners']['lifetime']);
        $this->assertSame('Earlier partners', $lines['earlier_partners']['label']);
        $this->assertSame(10.5, round($lines->sum('lifetime'), 2));
    }

    public function test_page_shows_the_calculator_per_line_the_by_line_split_and_a_withdraw_link(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);

        $html = $this->teamPage(100);

        foreach (['subscription', 'rent', 'marketplace', 'screening', 'agreement'] as $line) {
            $this->assertStringContainsString('data-line="' . $line . '"', $html, "calculator row for $line");
        }
        $this->assertStringContainsString('e.g. 3 owners on a 1,000/month plan', $html); // assumption stated
        $this->assertStringContainsString('value="300"', $html);                          // 3 × 1,000 × 10%, live rate
        $this->assertStringContainsString('Your team earnings, by line', $html);
        $this->assertStringContainsString(route('affiliate.commissions.index'), $html);   // Withdraw → wallet
        $this->assertStringContainsString('Withdraw', $html);
    }

    public function test_a_recruit_sees_who_their_team_lead_is(): void
    {
        $html = $this->teamPage(200);

        $this->assertStringContainsString('Your team lead is Lena Lead', $html);
    }

    public function test_the_team_kb_article_stays_hidden_until_the_program_is_switched_on(): void
    {
        Schema::create('kb_articles', function ($t) { $t->id(); $t->string('slug'); $t->string('title')->nullable(); $t->string('status')->nullable(); $t->string('audience')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('kb_articles')->insert([
            ['slug' => 'af-team-program', 'status' => 'published', 'audience' => 'affiliates'],
            ['slug' => 'af-withdrawals', 'status' => 'published', 'audience' => 'affiliates'],
        ]);
        $article = \App\Models\KnowledgeBaseArticle::where('slug', 'af-team-program')->first();

        config(['settings.TEAM_PROGRAM_ENABLED' => 0]);
        $this->assertSame(['af-withdrawals'], \App\Models\KnowledgeBaseArticle::published()->pluck('slug')->all());
        $this->assertFalse($article->isVisible());

        config(['settings.TEAM_PROGRAM_ENABLED' => 1]);
        $this->assertCount(2, \App\Models\KnowledgeBaseArticle::published()->get());
        $this->assertTrue($article->isVisible());
    }

    public function test_the_monthly_digest_says_how_much_came_from_the_team(): void
    {
        $this->leadIsProducing();                                          // lead's own 50
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);   // → 7.50 team
        $this->travel(1)->months();                                        // the digest reports last month

        $this->artisan('affiliate:commission-digest')->assertExitCode(0);

        $lead = DB::table('notifications')->where('user_id', 100)->where('title', 'like', '%commission summary%')->value('body');
        $this->assertStringContainsString('57.50', $lead);                 // the full payable total
        $this->assertStringContainsString('includes', $lead);
        $this->assertStringContainsString('7.50 from your team', $lead);

        $recruit = DB::table('notifications')->where('user_id', 200)->where('title', 'like', '%commission summary%')->value('body');
        $this->assertStringNotContainsString('from your team', $recruit);  // no team line for someone without team income
    }

    // ── openness emails ─────────────────────────────────────────────────────

    private function mailOn(): void
    {
        config(['mail.status' => 1, 'mail.mailers.smtp.username' => 'test', 'settings.send_email_status' => 1]);
        \Illuminate\Support\Facades\Mail::fake();
    }

    public function test_the_team_lead_is_emailed_when_someone_joins(): void
    {
        $this->mailOn();

        $this->team()->announceJoin(Affiliate::find(self::RECRUIT));

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\CustomMail::class, fn ($m) => $m->hasTo('lead@example.test'));
        $this->assertSame(1, DB::table('notifications')->where('user_id', 100)->where('title', 'like', 'Rafa Recruit joined your team')->count());
    }

    public function test_the_recruits_welcome_email_names_their_team_lead(): void
    {
        $this->mailOn();

        app(AffiliateService::class)->registerAffiliate([
            'first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.test', 'contact_number' => '0711999000',
            'recruited_by_affiliate_id' => self::LEAD,
        ]);

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\WelcomeMail::class, function ($m) {
            return $m->hasTo('nia@example.test') && ($m->content['team_lead'] ?? null) === 'Lena Lead'
                && str_contains(view("mail.welcome", ["content" => $m->content])->render(), 'Lena Lead is your team lead');
        });
    }

    public function test_an_organic_welcome_email_has_no_team_line(): void
    {
        $this->mailOn();

        app(AffiliateService::class)->registerAffiliate([
            'first_name' => 'Ola', 'last_name' => 'Organic', 'email' => 'ola@example.test', 'contact_number' => '0711999001',
        ]);

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\WelcomeMail::class, fn ($m) => $m->hasTo('ola@example.test')
            && empty($m->content['team_lead']) && ! str_contains(view("mail.welcome", ["content" => $m->content])->render(), 'team lead'));
    }

    // ── self-recruit signals (payout numbers) ───────────────────────────────

    public function test_a_team_link_is_refused_for_a_number_the_lead_has_been_paid_to(): void
    {
        $this->leadIsProducing();
        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => self::LEAD, 'amount' => 10, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'phone' => '+254722333444']);

        $this->assertNull($this->team()->recruiterForLink('LENA1', 'fresh@example.test', '0722 333 444'), 'lead\'s payout number');
        $this->assertSame(self::LEAD, $this->team()->recruiterForLink('LENA1', 'fresh@example.test', '0733 000 000')?->id);
    }

    public function test_a_payout_to_the_same_number_as_the_team_lead_or_a_team_member_is_flagged(): void
    {
        // Recruit asks to be paid to the lead's login number → flagged, naming the lead.
        $flag = $this->team()->payoutMatch(self::RECRUIT, '+254711000100');
        $this->assertStringContainsString('their team lead Lena Lead', (string) $flag);

        // The lead asks to be paid to a number the recruit was paid to before → flagged, naming the member.
        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => self::RECRUIT, 'amount' => 5, 'status' => AFFILIATE_WITHDRAWAL_APPROVED, 'phone' => '+254755666777']);
        $this->assertStringContainsString('their team member Rafa Recruit', (string) $this->team()->payoutMatch(self::LEAD, '0755666777'));

        // Own number / unrelated number / someone not on a team → no flag.
        $this->assertNull($this->team()->payoutMatch(self::RECRUIT, '+254711000200'));
        $this->assertNull($this->team()->payoutMatch(self::RECRUIT, '+254799999999'));
        DB::table('affiliates')->insert(['id' => 9, 'user_id' => 1000, 'referral_code' => 'SOLO9']);
        $this->assertNull($this->team()->payoutMatch(9, '+254711000100'));
        // One level: the sub-recruit vs the lead (two levels apart) is not compared.
        $this->assertNull($this->team()->payoutMatch(self::SUB_RECRUIT, '+254711000100'));
    }

    public function test_a_flagged_withdrawal_request_warns_the_admins_and_shows_on_the_admin_list(): void
    {
        DB::table('users')->insert(['id' => 1, 'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN]);
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150); // recruit has 150 available
        \Illuminate\Support\Facades\Bus::fake();
        Auth::login(User::find(200));

        $res = app(\App\Http\Controllers\Affiliates\AffiliateWithdrawalController::class)
            ->withdraw(\Illuminate\Http\Request::create('/', 'POST', ['amount' => 100, 'phone' => '711000100'])); // the LEAD's number
        $this->assertTrue($res->getData()->success, json_encode($res->getData()));

        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SendWalletNotificationJob::class, fn ($job) =>
            str_contains($job->notificationData->title, 'team payout number')
            && str_contains($job->notificationData->body, 'their team lead Lena Lead'));

        $flags = app(\App\Http\Controllers\Affiliates\AffiliateWithdrawalController::class)->adminIndex()->getData()['teamFlags'];
        $wdId = DB::table('affiliate_withdrawals')->where('affiliate_id', self::RECRUIT)->value('id');
        $this->assertArrayHasKey($wdId, $flags);
    }

    // ── Admin → Affiliates → Teams (read-only oversight) ─────────────────────

    public function test_admin_teams_overview_drops_an_archived_lead_but_keeps_what_was_paid_to_them(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);   // 7.50 override paid to Lena
        Affiliate::find(self::LEAD)->delete();                             // Lena archived

        $view = app(\App\Http\Controllers\Admin\AffiliateTeamController::class)->index();
        $s = $view->getData()['summary'];

        $this->assertSame(1, $s['leads'], 'only Rafa (lead of Sam) — the count matches the rows');
        $this->assertSame([self::RECRUIT], $view->getData()['leads']->pluck('id')->all());
        $this->assertSame(7.5, $s['team_lifetime'], 'what the program cost still includes the archived lead');
    }

    public function test_admin_teams_overview_shows_whether_the_program_works_and_what_it_costs(): void
    {
        $this->leadIsProducing();                                          // lead's own 50
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);   // recruit producing → 7.50 to lead

        $view = app(\App\Http\Controllers\Admin\AffiliateTeamController::class)->index();
        $s = $view->getData()['summary'];

        $this->assertSame(2, $s['leads']);              // Lena (Rafa) and Rafa (Sam)
        $this->assertSame(2, $s['partners']);           // Rafa + Sam
        $this->assertSame(1, $s['producing_partners']); // only Rafa has a paying owner
        $this->assertSame(7.5, $s['team_this_month']);
        $this->assertSame(3.75, $s['cost_share']);      // 7.50 of 200 own-sales commission this month
        $this->assertSame(0, $s['flags']);

        $html = $view->render();
        $this->assertStringContainsString('Lena Lead', $html);
        $this->assertStringContainsString(route('admin.affiliates.teams.show', self::LEAD), $html);
        $this->assertStringContainsString('Program on', $html);
    }

    public function test_admin_teams_overview_and_detail_surface_a_flagged_payout(): void
    {
        $this->leadIsProducing();
        $this->earn(self::RECRUIT, self::RECRUIT_OWNER, 'order-9', 150);
        DB::table('affiliate_withdrawals')->insert(['affiliate_id' => self::RECRUIT, 'amount' => 100, 'status' => AFFILIATE_WITHDRAWAL_PENDING, 'phone' => '+254711000100']); // lead's number

        $index = app(\App\Http\Controllers\Admin\AffiliateTeamController::class)->index();
        $this->assertSame(1, $index->getData()['summary']['flags']);
        $lena = $index->getData()['leads']->firstWhere('id', self::LEAD);
        $this->assertSame(1, $lena->flags);
        $this->assertSame(1, $lena->producing);

        $show = app(\App\Http\Controllers\Admin\AffiliateTeamController::class)->show(Affiliate::find(self::LEAD));
        $rafa = $show->getData()['partners']->firstWhere('id', self::RECRUIT);
        $this->assertSame(150.0, $rafa->own_sales);
        $this->assertSame(7.5, $rafa->earned_lead);
        $this->assertCount(1, $rafa->flags);

        $html = $show->render();
        $this->assertStringContainsString('Team of Lena Lead', $html);
        $this->assertStringContainsString('their team lead Lena Lead', $html);
        $this->assertStringNotContainsString('Sam Sub', $html); // one level: Sam is Rafa's partner, not Lena's
    }

    public function test_admin_team_page_404s_for_an_affiliate_without_a_team(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        app(\App\Http\Controllers\Admin\AffiliateTeamController::class)->show(Affiliate::find(self::SUB_RECRUIT));
    }

    public function test_the_page_is_hidden_while_the_program_is_off(): void
    {
        config(['settings.TEAM_PROGRAM_ENABLED' => 0]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->teamPage(100);
    }
}
