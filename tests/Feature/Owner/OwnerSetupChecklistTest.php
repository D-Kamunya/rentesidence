<?php

namespace Tests\Feature\Owner;

use App\Services\OwnerAdvisor\OwnerSetupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The owner setup checklist — steps derived from real data, completing as the owner sets up. */
class OwnerSetupChecklistTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.setup_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'setup_sqlite']);
        DB::purge('setup_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->unsignedTinyInteger('security_deposit_type')->default(0); $t->decimal('security_deposit', 14, 2)->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->unsignedTinyInteger('status')->nullable(); $t->string('pay_token')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('invoice_recurring_settings', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->softDeletes(); $t->timestamps(); });
        // "How you get paid" step reads active M-Pesa accounts (no owner_packages table here, so the
        // service treats the owner as a Free-plan owner, who must set a Till/Paybill to collect rent).
        Schema::create('mpesa_accounts', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('label', 40)->nullable(); $t->boolean('applies_to_all')->default(true); $t->unsignedTinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('mpesa_account_property', function ($t) { $t->id(); $t->unsignedBigInteger('mpesa_account_id'); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('owner_user_id'); $t->timestamps(); });
        // "Choose your deposit rule" reads the owner's deposit policy.
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('deposit_policy', 20)->nullable(); $t->decimal('deposit_policy_value', 12, 2)->nullable(); $t->timestamp('deposit_policy_set_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        \App\Services\DepositPolicyService::flushCache();
    }

    private function svc(): OwnerSetupService
    {
        return app(OwnerSetupService::class);
    }

    public function test_a_fresh_owner_has_everything_to_do(): void
    {
        $c = $this->svc()->checklist(1);
        $this->assertSame(6, $c['total']); // property, units, deposit rule, tenant, get-paid + Load SMS credits (rent billing turns itself on)
        $this->assertSame(0, $c['done']);
        $this->assertFalse($c['complete']);
    }

    public function test_get_paid_stays_open_while_a_property_has_no_account(): void
    {
        \App\Models\Property::create(['id' => 10, 'owner_user_id' => 1, 'name' => 'Riverside']);
        \App\Models\Property::create(['id' => 11, 'owner_user_id' => 1, 'name' => 'Hilltop']);
        $acc = \App\Models\MpesaAccount::create(['owner_user_id' => 1, 'status' => 1, 'applies_to_all' => false]);
        $acc->properties()->sync([10 => ['owner_user_id' => 1]]); // only Riverside

        $step = collect($this->svc()->checklist(1)['steps'] ?? [])->firstWhere('key', 'getpaid');
        $this->assertNotNull($step);
        $this->assertFalse($step['done']);
        $this->assertStringContainsString('Hilltop', $step['label']);

        $acc->update(['applies_to_all' => true]); // now covers every property
        $step = collect($this->svc()->checklist(1)['steps'] ?? [])->firstWhere('key', 'getpaid');
        $this->assertTrue($step['done']);
    }

    public function test_steps_complete_as_the_owner_sets_up(): void
    {
        \App\Models\Property::create(['id' => 10, 'owner_user_id' => 1]);
        $this->assertSame(1, $this->svc()->checklist(1)['done']); // property only

        \App\Models\PropertyUnit::create(['property_id' => 10]);
        $this->assertSame(2, $this->svc()->checklist(1)['done']); // + units

        \App\Models\Tenant::create(['owner_user_id' => 1, 'status' => 1]);
        \App\Models\InvoiceRecurringSetting::create(['owner_user_id' => 1]);

        // Core setup is NOT complete until the owner has set how they get paid — on Free plan rent
        // can't be collected without an active M-Pesa Till/Paybill, so the checklist stays open.
        $beforePayout = $this->svc()->checklist(1);
        $this->assertSame(3, $beforePayout['done']); // property, units, tenant
        $this->assertFalse($beforePayout['complete']);

        \App\Models\MpesaAccount::create(['owner_user_id' => 1, 'status' => 1]); // ACTIVE
        $noDeposit = $this->svc()->checklist(1);
        $this->assertSame(4, $noDeposit['done']); // + get-paid
        $this->assertFalse($noDeposit['complete']); // the deposit rule is a core step too

        // Choosing a rule — even "No deposit" — completes it: what matters is the owner decided.
        app(\App\Services\DepositPolicyService::class)->apply(1, 'none', null);
        $done = $this->svc()->checklist(1);
        $this->assertSame(5, $done['done']); // + deposit rule
        $this->assertTrue($done['complete']);
    }

    public function test_no_checklist_link_falls_back_to_the_home_page(): void
    {
        // A wrong route name makes url() return the home page silently ("More options" on the
        // get-paid step did, 2026-12-26). Every link must open its own page.
        foreach ($this->svc()->checklist(1)['steps'] as $step) {
            $this->assertNotSame(url('/'), $step['cta_url'], "{$step['key']} links to the home page");
        }
        $getPaid = collect($this->svc()->checklist(1)['steps'])->firstWhere('key', 'getpaid');
        $this->assertSame(route('owner.setting.gateway.index'), $getPaid['cta_url']);
    }

    public function test_checklist_is_per_owner(): void
    {
        \App\Models\Property::create(['owner_user_id' => 1]);
        $this->assertSame(1, $this->svc()->checklist(1)['done']);
        $this->assertSame(0, $this->svc()->checklist(2)['done']); // a different owner sees nothing done
    }
}
