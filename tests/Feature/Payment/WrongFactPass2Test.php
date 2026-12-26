<?php

namespace Tests\Feature\Payment;

use App\Models\OwnerCreditTransaction;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Money sweep round 3, PASS 2 (2026-12-27): trusting the wrong fact, from the rule rather than pass 1's
 * notes. A credit top-up must record exactly what M-Pesa charges: the STK push carries whole shillings
 * only, so a price with cents (SMS at 0.90 on paid plans) recorded 139.50 for a 139 charge.
 * (The referral half of this pass lives in Referral/ReferralIntakeTest.)
 */
class WrongFactPass2Test extends TestCase
{
    private const UID = 77;

    /** @var array<int, array> STK push bodies Safaricom would have received */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.wf2_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'wf2_sqlite']);
        DB::purge('wf2_sqlite');

        Schema::create('settings', fn ($t) => [$t->id(), $t->string('option_key'), $t->text('option_value')->nullable(), $t->timestamps()]);
        Schema::create('owners', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('sms_credits')->default(0); $t->unsignedInteger('sms_granted_credits')->default(0);
            $t->unsignedInteger('sms_purchased_credits')->default(0); $t->unsignedInteger('agreement_credits')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('owner_credit_transactions', function ($t) {
            $t->id(); $t->string('bucket', 32); $t->unsignedBigInteger('owner_user_id'); $t->string('type', 24);
            $t->unsignedInteger('quantity'); $t->decimal('amount_paid', 10, 2)->nullable();
            $t->unsignedInteger('balance_before'); $t->unsignedInteger('balance_after');
            $t->string('reference')->nullable(); $t->string('payment_id')->nullable(); $t->string('description')->nullable();
            $t->string('status', 12)->default('success'); $t->timestamps();
        });
        Schema::create('users', fn ($t) => [$t->id(), $t->string('role')->nullable(), $t->string('contact_number')->nullable(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->softDeletes(), $t->timestamps()]);
        Schema::create('gateways', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->string('slug'), $t->tinyInteger('status')->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('gateway_currencies', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->unsignedBigInteger('gateway_id'), $t->string('currency'), $t->decimal('conversion_rate', 10, 2)->default(1), $t->softDeletes(), $t->timestamps()]);
        Schema::create('mpesa_accounts', fn ($t) => [$t->id(), $t->unsignedBigInteger('owner_user_id')->nullable(), $t->unsignedBigInteger('gateway_id'), $t->string('account_type'), $t->string('paybill')->nullable(), $t->string('till_number')->nullable(), $t->string('account_name')->nullable(), $t->string('passkey')->nullable(), $t->tinyInteger('status')->default(1), $t->softDeletes(), $t->timestamps()]);

        DB::table('settings')->insert(['option_key' => 'b2c_callback_secret', 'option_value' => 'server-only']);
        DB::table('owners')->insert(['user_id' => self::UID]);
        DB::table('users')->insert([['id' => 1, 'role' => USER_ROLE_ADMIN], ['id' => self::UID, 'role' => USER_ROLE_OWNER]]);
        DB::table('gateways')->insert(['id' => 3, 'owner_user_id' => 1, 'slug' => 'mpesa']);
        DB::table('mpesa_accounts')->insert(['id' => 41, 'owner_user_id' => 1, 'gateway_id' => 3, 'account_type' => 'PAYBILL', 'paybill' => '111', 'account_name' => 'CS']);
        config(['settings.centresidence_mpesa_account_id' => 41, 'settings.agreement_price' => 0.90,
            'mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk', 'mpesa.environment' => 'sandbox']);

        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/processrequest' => function (HttpRequest $r) {
            $this->pushes[] = $r->data();

            return Http::response(['ResponseCode' => '0', 'MerchantRequestID' => 'm', 'CheckoutRequestID' => 'ws_CO_WF2_' . count($this->pushes)]);
        }]);
        $this->actingAs(\App\Models\User::find(self::UID));
    }

    private function buy(int $quantity, float $rate = 1.0): OwnerCreditTransaction
    {
        DB::table('gateway_currencies')->delete();
        DB::table('gateway_currencies')->insert(['owner_user_id' => 1, 'gateway_id' => 3, 'currency' => 'KES', 'conversion_rate' => $rate]);
        app(\App\Http\Controllers\Owner\CreditTopUpController::class)->checkout(
            \Illuminate\Http\Request::create('/', 'POST', ['quantity' => $quantity, 'phone' => '0712345678']), 'agreement');

        return OwnerCreditTransaction::latest('id')->firstOrFail();
    }

    public function test_a_price_with_cents_records_what_m_pesa_charges(): void
    {
        $purchase = $this->buy(155); // 155 x 0.90 = 139.50

        $this->assertSame(140, (int) end($this->pushes)['Amount'], 'Charged whole shillings, rounded up');
        $this->assertSame(140.0, (float) $purchase->amount_paid, 'Recorded what was charged (was 139.50 for a 139 charge)');
    }

    public function test_the_currency_conversion_is_applied_once(): void
    {
        $this->buy(100, 2.0); // 100 x 0.90 = 90, at a rate of 2 = 180

        $this->assertSame(180, (int) end($this->pushes)['Amount'], 'The rate was applied twice (rate x rate)');
    }
}
