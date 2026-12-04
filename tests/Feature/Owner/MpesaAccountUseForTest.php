<?php

namespace Tests\Feature\Owner;

use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\MpesaAccount;
use App\Models\User;
use App\Services\GatewayService;
use App\Services\InstantBookService;
use App\Services\MpesaAccountResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M-Pesa accounts "Use for": each account serves All properties or specific ones, the checkout picks
 * the account from the invoice's property (specific beats all), and settings refuse overlaps so the
 * tenant never has to choose.
 */
class MpesaAccountUseForTest extends TestCase
{
    private const OWNER = 10;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.usefor_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'usefor_sqlite']);
        DB::purge('usefor_sqlite');
        config(['settings' => []]);
        \Illuminate\Database\Eloquent\Model::unguard();

        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedTinyInteger('status'); $t->string('pricing_model')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateways', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('title')->nullable(); $t->string('slug')->nullable();
            $t->tinyInteger('status')->nullable(); $t->tinyInteger('mode')->nullable(); $t->string('url')->nullable(); $t->string('key')->nullable();
            $t->string('secret')->nullable(); $t->string('image')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('gateway_currencies', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('gateway_id'); $t->string('currency')->nullable(); $t->decimal('conversion_rate', 16, 6)->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_accounts', function ($t) {
            $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('account_type')->nullable();
            $t->string('label', 40)->nullable(); $t->boolean('applies_to_all')->default(true); $t->string('paybill')->nullable(); $t->string('till_number')->nullable();
            $t->string('account_name')->nullable(); $t->string('passkey')->nullable(); $t->tinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('mpesa_account_property', function ($t) { $t->id(); $t->unsignedBigInteger('mpesa_account_id'); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('owner_user_id'); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name'); $t->softDeletes(); $t->timestamps(); });

        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => self::OWNER, 'name' => 'Riverside'],
            ['id' => 2, 'owner_user_id' => self::OWNER, 'name' => 'Hilltop'],
            ['id' => 3, 'owner_user_id' => self::OWNER, 'name' => 'Lakeview'],
            ['id' => 9, 'owner_user_id' => 99, 'name' => 'Someone else'],
        ]);
        DB::table('gateways')->insert(['id' => 1, 'owner_user_id' => self::OWNER, 'slug' => 'mpesa', 'status' => ACTIVE]);
    }

    private function account(string $till, bool $all = true, array $props = [], int $status = ACTIVE, ?string $label = null): MpesaAccount
    {
        $a = MpesaAccount::create(['owner_user_id' => self::OWNER, 'gateway_id' => 1, 'account_type' => 'TILLNUMBER',
            'till_number' => $till, 'status' => $status, 'applies_to_all' => $all, 'label' => $label]);
        $a->properties()->sync(array_fill_keys($props, ['owner_user_id' => self::OWNER]));
        return $a;
    }

    private function resolver(): MpesaAccountResolver
    {
        return app(MpesaAccountResolver::class);
    }

    private function invoiceFor(int $propertyId): Invoice
    {
        return new Invoice(['owner_user_id' => self::OWNER, 'property_id' => $propertyId]);
    }

    // ── Resolution ──────────────────────────────────────────────────────────────────────────

    public function test_a_property_specific_account_beats_the_all_properties_account(): void
    {
        $main = $this->account('111111');
        $river = $this->account('222222', false, [1]);

        $this->assertSame($river->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1))->id);
        $this->assertSame($main->id, $this->resolver()->resolveForInvoice($this->invoiceFor(2))->id);
        $this->assertCount(1, $this->resolver()->forInvoice($this->invoiceFor(1)));
    }

    public function test_three_scoped_accounts_each_auto_select_for_their_property(): void
    {
        $a = $this->account('111111', false, [1]);
        $b = $this->account('222222', false, [2]);
        $c = $this->account('333333', false, [3]);

        $this->assertSame($a->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1))->id);
        $this->assertSame($b->id, $this->resolver()->resolveForInvoice($this->invoiceFor(2))->id);
        $this->assertSame($c->id, $this->resolver()->resolveForInvoice($this->invoiceFor(3))->id);
    }

    public function test_a_switched_off_scoped_account_falls_back_to_the_all_properties_account(): void
    {
        $main = $this->account('111111');
        $this->account('222222', false, [1], DEACTIVATE);

        $this->assertSame($main->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1))->id);
    }

    public function test_an_uncovered_property_has_no_account(): void
    {
        $this->account('111111', false, [1]);

        $this->assertNull($this->resolver()->resolveForInvoice($this->invoiceFor(2)));
        $this->assertSame(['Hilltop', 'Lakeview'], $this->resolver()->coverage(self::OWNER)['uncovered']->all());
    }

    public function test_a_posted_account_id_is_honoured_only_when_it_serves_the_property(): void
    {
        $main = $this->account('111111');
        $river = $this->account('222222', false, [1]);
        $off = $this->account('333333', true, [], DEACTIVATE);

        // One candidate → the server uses it whatever was posted (a tampered id can't redirect money).
        $this->assertSame($river->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1), $main->id)->id);
        $this->assertSame($river->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1), $off->id)->id);
    }

    public function test_legacy_overlap_needs_a_valid_pick(): void
    {
        // Saved before scoping existed: two active All-properties accounts.
        $a = $this->account('111111');
        $b = $this->account('222222');
        $off = $this->account('333333', true, [], DEACTIVATE);

        $this->assertNull($this->resolver()->resolveForInvoice($this->invoiceFor(1)));
        $this->assertSame($b->id, $this->resolver()->resolveForInvoice($this->invoiceFor(1), $b->id)->id);
        $this->assertNull($this->resolver()->resolveForInvoice($this->invoiceFor(1), $off->id));
        $this->assertContains('Riverside', $this->resolver()->coverage(self::OWNER)['overlapping']->all());
    }

    public function test_paying_to_label_includes_the_owners_label(): void
    {
        $a = $this->account('5203988', true, [], ACTIVE, 'Rent – Riverside');
        $this->assertSame('Till 5203988 (Rent – Riverside)', $a->payingToLabel());
    }

    // ── Settings save ───────────────────────────────────────────────────────────────────────

    private function actAs(int $role = USER_ROLE_OWNER, int $id = self::OWNER): void
    {
        $u = new User(); $u->id = $id; $u->role = $role; $this->be($u);
    }

    /** @param array<int, array{till:string, status?:int, label?:string, use_for?:string, props?:string}> $rows */
    private function save(array $rows)
    {
        $in = ['id' => [], 'account_type' => [], 'status' => [], 'till_number' => [], 'paybill_number' => [], 'account_name' => [], 'label' => [], 'use_for' => [], 'property_ids' => []];
        foreach ($rows as $r) {
            $in['id'][] = $r['id'] ?? null;
            $in['account_type'][] = 'TILLNUMBER';
            $in['status'][] = $r['status'] ?? ACTIVE;
            $in['till_number'][] = $r['till'];
            $in['paybill_number'][] = null;
            $in['account_name'][] = null;
            $in['label'][] = $r['label'] ?? '';
            $in['use_for'][] = $r['use_for'] ?? 'all';
            $in['property_ids'][] = $r['props'] ?? '';
        }
        return app(GatewayService::class)->store(Request::create('/', 'POST', ['id' => 1, 'mode' => 1, 'status' => ACTIVE, 'mpesaAccount' => $in]));
    }

    public function test_settings_save_stores_label_and_scope(): void
    {
        $this->actAs();
        $res = $this->save([
            ['till' => '111111', 'label' => 'Main'],
            ['till' => '222222', 'label' => 'Riverside', 'use_for' => 'specific', 'props' => '1,9'], // 9 = not this owner's
        ]);

        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $river = MpesaAccount::where('till_number', '222222')->first();
        $this->assertFalse($river->applies_to_all);
        $this->assertSame('Riverside', $river->label);
        $this->assertSame([1], $river->properties->pluck('id')->all()); // the foreign property is dropped
        $this->assertTrue(MpesaAccount::where('till_number', '111111')->first()->applies_to_all);
    }

    public function test_settings_refuse_two_active_all_properties_accounts(): void
    {
        $this->actAs();
        $res = $this->save([['till' => '111111'], ['till' => '222222']]);

        $this->assertSame(500, $res->getStatusCode());
        $this->assertStringContainsString('Only one active account can be used for All properties', $res->getData(true)['message']);
        $this->assertSame(0, MpesaAccount::count());
    }

    public function test_settings_allow_a_second_all_account_when_it_is_switched_off(): void
    {
        $this->actAs();
        $res = $this->save([['till' => '111111'], ['till' => '222222', 'status' => DEACTIVATE]]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
    }

    public function test_settings_refuse_one_property_on_two_active_accounts(): void
    {
        $this->actAs();
        $res = $this->save([
            ['till' => '111111', 'use_for' => 'specific', 'props' => '1,2'],
            ['till' => '222222', 'use_for' => 'specific', 'props' => '2'],
        ]);

        $this->assertSame(500, $res->getStatusCode());
        $this->assertStringContainsString('Hilltop is set on two active accounts', $res->getData(true)['message']);
    }

    public function test_specific_without_any_property_is_refused(): void
    {
        $this->actAs();
        $res = $this->save([['till' => '111111', 'use_for' => 'specific', 'props' => '']]);

        $this->assertSame(500, $res->getStatusCode());
        $this->assertStringContainsString('Pick at least one property', $res->getData(true)['message']);
    }

    public function test_save_warns_about_uncovered_properties(): void
    {
        $this->actAs();
        $res = $this->save([['till' => '111111', 'use_for' => 'specific', 'props' => '1']]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('no active M-Pesa account covers Hilltop, Lakeview', $res->getData(true)['message']);
    }

    public function test_admin_platform_accounts_may_all_be_active(): void
    {
        DB::table('gateways')->where('id', 1)->update(['owner_user_id' => 1]);
        $this->actAs(USER_ROLE_ADMIN, 1);
        $res = $this->save([['till' => '111111', 'label' => 'Rent'], ['till' => '222222', 'label' => 'Marketplace']]);

        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(2, MpesaAccount::where('owner_user_id', 1)->where('status', ACTIVE)->count());
    }

    // ── Instant booking: rail check per property ────────────────────────────────────────────

    public function test_instant_book_rail_names_the_property_account_or_says_none_covers_it(): void
    {
        $this->account('111111', false, [1], ACTIVE, 'Riverside');

        $covered = app(InstantBookService::class)->paymentRail(self::OWNER, 1);
        $this->assertTrue($covered['ok']);
        $this->assertSame('Till 111111 (Riverside)', $covered['account']);

        $uncovered = app(InstantBookService::class)->paymentRail(self::OWNER, 2);
        $this->assertFalse($uncovered['ok']);
        $this->assertStringContainsString('No active M-Pesa account covers Hilltop', $uncovered['hint']);

        // Owner-level checklist (no property) is unchanged: one active account is enough.
        $this->assertTrue(app(InstantBookService::class)->paymentRail(self::OWNER)['ok']);
    }

    // ── Other M-Pesa surfaces agree on coverage ──────────────────────────────────────────────

    public function test_instant_book_readiness_names_uncovered_properties(): void
    {
        $this->account('111111', false, [1], ACTIVE, 'Riverside');

        $rail = app(InstantBookService::class)->paymentRail(self::OWNER);
        $this->assertTrue($rail['ok']);
        $this->assertStringContainsString('No account covers Hilltop, Lakeview yet', $rail['hint']);
    }

    public function test_short_list_caps_names(): void
    {
        $this->assertSame('A, B, C and 2 more', MpesaAccountResolver::shortList(collect(['A', 'B', 'C', 'D', 'E'])));
        $this->assertSame('A, B', MpesaAccountResolver::shortList(collect(['A', 'B'])));
    }
}
