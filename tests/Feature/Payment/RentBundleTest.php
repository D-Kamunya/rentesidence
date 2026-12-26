<?php

namespace Tests\Feature\Payment;

use App\Jobs\SendPaymentsSuccessEmailJob;
use App\Models\Order;
use App\Models\PaymentBundle;
use App\Models\Tenant;
use App\Services\Payment\RentBundleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * One-PIN pay-ahead bundle (2026-12-10): ONE M-Pesa STK for several of a tenant's unpaid months.
 * Every month keeps its own order and receipt; the total is recomputed server-side; each month is
 * settled exactly once; a month paid some other way meanwhile is never paid twice.
 */
class RentBundleTest extends RentPaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_10_000001_create_payment_bundles_table.php'))->up();
        Schema::table('orders', function ($t) {
            foreach (['currency' => 'system_currency', 'rate' => 'conversion_rate', 'bank_id', 'bank_name', 'bank_account_number', 'deposit_by', 'deposit_slip_id'] as $col) {
                if (! Schema::hasColumn('orders', $col)) {
                    $t->string($col)->nullable();
                }
            }
        });
        // A second tenant of another owner, to prove nobody can bundle someone else's invoice.
        DB::table('users')->insert(['id' => 41, 'first_name' => 'Oth', 'email' => 'o@x.test', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 20]);
        DB::table('tenants')->insert(['id' => 2, 'user_id' => 41, 'owner_user_id' => 20, 'status' => TENANT_STATUS_ACTIVE]);
    }

    private function unpaid(string $month, float $amount, string $due, int $tenant = 1, int $owner = self::OWNER, ?string $token = null): int
    {
        $id = DB::table('invoices')->insertGetId(['owner_user_id' => $owner, 'tenant_id' => $tenant, 'status' => INVOICE_STATUS_PENDING,
            'amount' => $amount, 'month' => $month, 'due_date' => $due, 'invoice_no' => 'INV-' . $month, 'name' => $month,
            'payment_token' => $token, 'payment_token_expires_at' => $token ? now()->addDays(10) : null]);
        DB::table('invoice_items')->insert(['invoice_id' => $id, 'invoice_type_id' => 1, 'amount' => $amount]);

        return $id;
    }

    private function tenant(): Tenant
    {
        return Tenant::find(1);
    }

    /** Opens a bundle on the platform's rent gateway (so owner credits are visible). */
    private function openPlatformBundle(array $ids): PaymentBundle
    {
        $svc = app(RentBundleService::class);
        $invoices = $svc->select($this->tenant(), $ids);
        $this->assertInstanceOf(Collection::class, $invoices, is_string($invoices) ? $invoices : '');
        $bundle = $svc->open($invoices, \App\Models\Gateway::find(3), new \App\Models\GatewayCurrency(['currency' => 'KES', 'conversion_rate' => 1]), null, 31);
        $svc->recordPush($bundle, 'ws_CO_BUNDLE_1');

        return $bundle->fresh();
    }

    private function bundleCallback(PaymentBundle $bundle, int $resultCode = 0, ?float $amount = null)
    {
        $items = [['Name' => 'MpesaReceiptNumber', 'Value' => 'BND123XYZ']];
        if ($amount !== null) {
            $items[] = ['Name' => 'Amount', 'Value' => $amount];
        }

        return $this->postJson('/api/payment/confirm?type=RentBundle&id=' . $bundle->id . '&token=' . self::SECRET, ['Body' => ['stkCallback' => [
            'ResultCode' => $resultCode, 'CheckoutRequestID' => 'ws_CO_BUNDLE_1', 'CallbackMetadata' => ['Item' => $items],
        ]]]);
    }

    private function invoiceStatus(int $id): int
    {
        return (int) DB::table('invoices')->where('id', $id)->value('status');
    }

    // ── Choosing the months ─────────────────────────────────────────────────────────────────────

    public function test_the_total_is_the_sum_of_the_tenants_own_unpaid_months_oldest_first(): void
    {
        $dec = $this->unpaid('December', 10000, '2026-12-05');
        $oct = $this->unpaid('October', 9000, '2026-10-05');

        $bundle = $this->openPlatformBundle([$dec, $oct]);

        $this->assertEquals(19000, (float) $bundle->total);
        $this->assertSame(2, (int) $bundle->invoice_count);
        $this->assertSame([$oct, $dec], Order::where('bundle_id', $bundle->id)->orderBy('id')->pluck('invoice_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, Order::where('bundle_id', $bundle->id)->where('payment_id', 'ws_CO_BUNDLE_1')->count());
    }

    public function test_someone_elses_or_a_paid_or_a_credit_invoice_refuses_the_whole_bundle(): void
    {
        $mine     = $this->unpaid('December', 10000, '2026-12-05');
        $theirs   = $this->unpaid('December', 5000, '2026-12-05', 2, 20);
        $paid     = $this->unpaid('November', 10000, '2026-11-05');
        DB::table('invoices')->where('id', $paid)->update(['status' => INVOICE_STATUS_PAID]);
        $credit   = $this->unpaid('Credit', -500, '2026-12-01');
        $svc = app(RentBundleService::class);

        foreach ([$theirs, $paid, $credit] as $bad) {
            $this->assertIsString($svc->select($this->tenant(), [$mine, $bad]));
        }
        $this->assertSame(0, PaymentBundle::count());
    }

    public function test_a_total_above_the_mpesa_limit_is_refused_with_a_way_forward(): void
    {
        config(['mpesa.stk_max_amount' => 15000]);
        $a = $this->unpaid('November', 10000, '2026-11-05');
        $b = $this->unpaid('December', 10000, '2026-12-05');

        $error = app(RentBundleService::class)->select($this->tenant(), [$a, $b]);

        $this->assertIsString($error);
        $this->assertStringContainsString('Pay fewer invoices', $error);
    }

    // ── The callback ────────────────────────────────────────────────────────────────────────────

    public function test_one_paid_callback_settles_every_month_once_with_its_own_order_and_one_email(): void
    {
        config(['settings.send_email_status' => (string) ACTIVE]);
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $bundle = $this->openPlatformBundle([$oct, $nov]);

        $this->bundleCallback($bundle, 0, 19000);
        $this->bundleCallback($bundle, 0, 19000); // Safaricom retry

        $this->assertSame(PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(INVOICE_STATUS_PAID, $this->invoiceStatus($oct));
        $this->assertSame(INVOICE_STATUS_PAID, $this->invoiceStatus($nov));
        foreach (Order::where('bundle_id', $bundle->id)->get() as $order) {
            $this->assertSame(ORDER_PAYMENT_STATUS_PAID, (int) $order->payment_status);
            $this->assertSame('BND123XYZ', $order->mpesa_transaction_code);
            $this->assertSame($order->id, (int) DB::table('invoices')->where('id', $order->invoice_id)->value('order_id'));
        }
        $this->assertSame(2, $this->walletCredits());                       // one owner credit per month, never doubled
        $this->assertEqualsWithDelta(18810.0, (float) DB::table('owner_wallets')->where('user_id', self::OWNER)->value('balance'), 0.001); // 19,000 − 1%
        $this->assertSame(1, DB::table('notifications')->count());           // one bell for the whole payment
        Bus::assertDispatchedTimes(SendPaymentsSuccessEmailJob::class, 1);   // one email (a PDF per month inside)
        Event::assertDispatchedTimes(\App\Events\MpesaTransactionProcessed::class, 1);
    }

    public function test_a_paid_amount_that_does_not_match_the_total_settles_nothing_and_waits_for_review(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $bundle = $this->openPlatformBundle([$oct, $nov]);

        $this->bundleCallback($bundle, 0, 9000);

        $this->assertSame(PaymentBundle::STATUS_REVIEW, (int) $bundle->fresh()->status);
        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($oct));
        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($nov));
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_a_month_paid_another_way_meanwhile_is_not_paid_twice(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $bundle = $this->openPlatformBundle([$oct, $nov]);
        // The owner marks October paid in cash while the tenant's phone is showing the prompt.
        $cash = DB::table('orders')->insertGetId(['invoice_id' => $oct, 'user_id' => 31, 'gateway_id' => 7, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'amount' => 9000, 'transaction_amount' => 9000]);
        DB::table('invoices')->where('id', $oct)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

        $this->bundleCallback($bundle, 0, 19000);

        $this->assertSame(INVOICE_STATUS_PAID, $this->invoiceStatus($nov));
        $this->assertSame($cash, (int) DB::table('invoices')->where('id', $oct)->value('order_id')); // October keeps its cash payment
        $octBundleOrder = Order::where('bundle_id', $bundle->id)->where('invoice_id', $oct)->first();
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) $octBundleOrder->payment_status);
        $this->assertSame(1, $this->walletCredits());   // only November credited
    }

    public function test_a_month_already_paid_in_an_own_till_bundle_asks_the_owner_to_refund(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $svc = app(RentBundleService::class);
        $bundle = $svc->open($svc->select($this->tenant(), [$oct, $nov]), \App\Models\Gateway::find(7),
            new \App\Models\GatewayCurrency(['currency' => 'KES', 'conversion_rate' => 1]), \App\Models\MpesaAccount::find(9), 31);
        $svc->recordPush($bundle, 'ws_CO_BUNDLE_1');
        $cash = DB::table('orders')->insertGetId(['invoice_id' => $oct, 'user_id' => 31, 'gateway_id' => 7, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'amount' => 9000, 'transaction_amount' => 9000]);
        DB::table('invoices')->where('id', $oct)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

        $this->bundleCallback($bundle->fresh(), 0, 19000);

        // Old code told only the admin, who doesn't hold this money; the owner does.
        $bell = DB::table('notifications')->where('user_id', self::OWNER)->sole();
        $this->assertStringContainsString('INV-October', $bell->body);
        $this->assertStringContainsString('9,000.00', $bell->body);
    }

    public function test_a_month_already_paid_in_a_platform_bundle_does_not_ask_the_owner_to_refund(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $bundle = $this->openPlatformBundle([$oct, $nov]);
        $cash = DB::table('orders')->insertGetId(['invoice_id' => $oct, 'user_id' => 31, 'gateway_id' => 7, 'payment_status' => ORDER_PAYMENT_STATUS_PAID, 'amount' => 9000, 'transaction_amount' => 9000]);
        DB::table('invoices')->where('id', $oct)->update(['status' => INVOICE_STATUS_PAID, 'order_id' => $cash]);

        $this->bundleCallback($bundle, 0, 19000);

        $this->assertSame(0, DB::table('notifications')->where('user_id', self::OWNER)->count());   // the platform holds it: admin refunds
    }

    public function test_a_declined_prompt_closes_the_bundle_and_pays_nothing(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $bundle = $this->openPlatformBundle([$oct]);

        $this->bundleCallback($bundle, 1032);

        $this->assertSame(PaymentBundle::STATUS_CANCELLED, (int) $bundle->fresh()->status);
        $this->assertSame(ORDER_PAYMENT_STATUS_CANCELLED, (int) Order::where('bundle_id', $bundle->id)->value('payment_status'));
        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($oct));
        // …and a "paid" callback arriving after that pays nothing automatically (the months may have been paid
        // another way since), but the money is NOT dropped silently: the bundle goes to review with its receipt
        // and a critical alert asks for a refund (ledger 2026-12-26).
        \Illuminate\Support\Facades\Log::spy();
        $this->bundleCallback($bundle, 0, 9000);
        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($oct));
        $this->assertSame(0, $this->walletCredits());
        $this->assertSame([PaymentBundle::STATUS_REVIEW, 'BND123XYZ', 9000.0], [(int) $bundle->fresh()->status, $bundle->fresh()->mpesa_transaction_code, (float) $bundle->fresh()->paid_amount]);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('critical')->withArgs(fn ($title) => str_contains($title, 'after the bundle was closed'))->once();

        // A repeat of that callback raises nothing new and changes nothing.
        $this->bundleCallback($bundle, 0, 9000);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('critical')->withArgs(fn ($title) => str_contains($title, 'after the bundle was closed'))->once();
        $this->assertSame(PaymentBundle::STATUS_REVIEW, (int) $bundle->fresh()->status);
    }

    public function test_a_forged_bundle_callback_is_refused(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $bundle = $this->openPlatformBundle([$oct]);
        Http::fake(['*' => Http::response(['ResultCode' => '1032'])]); // Safaricom: not paid

        $this->postJson('/api/payment/confirm?type=RentBundle&id=' . $bundle->id, ['Body' => ['stkCallback' => [
            'ResultCode' => 0, 'CheckoutRequestID' => 'ws_CO_BUNDLE_1', 'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 9000]]],
        ]]]);

        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($oct));
        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) $bundle->fresh()->status);
    }

    // ── Checkout endpoints ──────────────────────────────────────────────────────────────────────

    private function stkAccepted(): void
    {
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk']);
        Http::fake([
            '*/oauth/*' => Http::response(['access_token' => 't']),
            '*/processrequest' => Http::response(['ResponseCode' => '0', 'MerchantRequestID' => 'm', 'CheckoutRequestID' => 'ws_CO_LINK_1']),
        ]);
    }

    public function test_a_pay_link_bundles_its_own_tenants_months_into_one_prompt_for_the_exact_total(): void
    {
        $this->stkAccepted();
        $oct = $this->unpaid('October', 9000, '2026-10-05', 1, self::OWNER, 'tok-oct');
        $nov = $this->unpaid('November', 10000, '2026-11-05');

        $r = $this->postJson('/instant-invoice-pay/tok-oct/bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct, $nov]]);

        $r->assertOk()->assertJson(['success' => true, 'months' => 2, 'total' => 19000, 'transaction_id' => 'ws_CO_LINK_1']);
        $bundle = PaymentBundle::first();
        $this->assertSame('ws_CO_LINK_1', $bundle->payment_id);
        $this->assertSame(7, (int) $bundle->gateway_id); // the owner's own till, as a single payment would
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/processrequest')
            && (float) $req['Amount'] === 19000.0
            && str_contains($req['CallBackURL'], 'type=RentBundle')
            && $req['AccountReference'] === 'RENT');
    }

    // ── The send's answer: refused, never sent, or UNKNOWN (round 2 pass 2, 2026-12-27) ─────────

    private function stkSendGoes(callable $processrequest): void
    {
        config(['mpesa.callback_url' => 'https://example.test/api/payment/confirm', 'mpesa.shortcode' => '174379', 'mpesa.passkey' => 'pk']);
        Http::fake(['*/oauth/*' => Http::response(['access_token' => 't']), '*/processrequest' => $processrequest]);
    }

    private function payLinkBundle(): \Illuminate\Testing\TestResponse
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05', 1, self::OWNER, 'tok-oct');
        $nov = $this->unpaid('November', 10000, '2026-11-05');

        return $this->postJson('/instant-invoice-pay/tok-oct/bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct, $nov]]);
    }

    public function test_a_send_that_timed_out_keeps_the_bundle_open_and_says_so_honestly(): void
    {
        $this->stkSendGoes(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds'));

        $r = $this->payLinkBundle();

        // Old code: the timeout threw (error page; tenants paid again). Now: a plain answer, and the bundle stays
        // open so the signed callback can still record a prompt that did go out.
        $r->assertOk()->assertJson(['success' => false]);
        $this->assertStringContainsString('Check your phone', $r->json('error'));
        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) PaymentBundle::sole()->status);
    }

    public function test_a_send_answered_with_a_server_error_is_unknown_too(): void
    {
        $this->stkSendGoes(fn () => Http::response('<html>Bad gateway</html>', 502));

        $this->assertStringContainsString('Check your phone', $this->payLinkBundle()->json('error'));
        $this->assertSame(PaymentBundle::STATUS_PENDING, (int) PaymentBundle::sole()->status);
    }

    public function test_a_send_that_never_left_or_was_refused_closes_the_bundle(): void
    {
        $this->stkSendGoes(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect'));
        $r = $this->payLinkBundle();
        $this->assertStringContainsString('could not reach M-Pesa', $r->json('error'));
        $this->assertSame(PaymentBundle::STATUS_CANCELLED, (int) PaymentBundle::sole()->status);
    }

    public function test_a_send_safaricom_refused_closes_the_bundle(): void
    {
        $this->stkSendGoes(fn () => Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber'], 400));
        $this->payLinkBundle()->assertJson(['success' => false]);
        $this->assertSame(PaymentBundle::STATUS_CANCELLED, (int) PaymentBundle::sole()->status);
    }

    // ── Cents: M-Pesa carries whole shillings only (money sweep 2026-12-26) ─────────────────────

    public function test_a_pay_link_charges_an_invoice_with_cents_in_whole_shillings_and_records_that_amount(): void
    {
        $this->stkAccepted();
        $this->unpaid('December', 9666.67, '2026-12-05', 1, self::OWNER, 'tok-dec');   // a pro-rated move-in month

        $this->postJson('/instant-invoice-pay/tok-dec', ['mpesa_number' => '0712345678'])->assertOk()->assertJson(['success' => true]);

        // Old code pushed 9,666 (cents dropped) and recorded 9,666.67: the owner was credited money that never came.
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/processrequest') && (float) $req['Amount'] === 9667.0);
        $order = Order::sole();
        $this->assertEqualsWithDelta(9667.0, (float) $order->total, 0.001);
        $this->assertEqualsWithDelta(9667.0, (float) $order->transaction_amount, 0.001);
    }

    public function test_a_bundle_with_cents_settles_when_mpesa_reports_the_whole_shilling_total(): void
    {
        $dec = $this->unpaid('December', 9666.67, '2026-12-05');
        $jan = $this->unpaid('January', 10000, '2027-01-05');
        $bundle = $this->openPlatformBundle([$dec, $jan]);

        $this->assertEqualsWithDelta(19667.0, (float) $bundle->total, 0.001);
        $this->bundleCallback($bundle, 0, 19667);   // what the tenant's phone was asked for and paid

        // Old code expected 19,666.67, so the whole payment went to review and nothing was settled.
        $this->assertSame(PaymentBundle::STATUS_PAID, (int) $bundle->fresh()->status);
        $this->assertSame(INVOICE_STATUS_PAID, $this->invoiceStatus($dec));
        $this->assertSame(INVOICE_STATUS_PAID, $this->invoiceStatus($jan));
        $this->assertEqualsWithDelta(19667.0, (float) DB::table('wallet_transactions')->sum('gross_amount'), 0.001);   // credited = received
    }

    public function test_a_pay_link_cannot_bundle_another_tenants_invoice(): void
    {
        $this->stkAccepted();
        $oct    = $this->unpaid('October', 9000, '2026-10-05', 1, self::OWNER, 'tok-oct');
        $theirs = $this->unpaid('October', 5000, '2026-10-05', 2, 20);

        $this->postJson('/instant-invoice-pay/tok-oct/bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct, $theirs]])
            ->assertStatus(422)->assertJson(['success' => false]);

        $this->assertSame(0, PaymentBundle::count());
        Http::assertNothingSent();
    }

    public function test_a_month_waiting_in_a_bundle_cannot_be_pushed_again_on_its_own(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05', 1, self::OWNER, 'tok-oct');
        $this->openPlatformBundle([$oct]);

        $this->postJson('/instant-invoice-pay/tok-oct', ['mpesa_number' => '0712345678'])
            ->assertStatus(409)->assertJson(['success' => false]);
    }

    public function test_the_tenant_portal_bundles_the_logged_in_tenants_own_invoices(): void
    {
        $this->stkAccepted();
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $theirs = $this->unpaid('October', 5000, '2026-10-05', 2, 20);

        $this->actingAs(\App\Models\User::find(31))
            ->postJson('/tenant/invoice/pay-bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct, $theirs]])
            ->assertStatus(422);
        $this->assertSame(0, PaymentBundle::count());

        $this->actingAs(\App\Models\User::find(31))
            ->postJson('/tenant/invoice/pay-bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct, $nov]])
            ->assertOk()->assertJson(['success' => true, 'months' => 2, 'total' => 19000]);
        $this->assertSame(31, (int) PaymentBundle::first()->user_id);
    }

    public function test_the_landing_page_only_reports_the_outcome(): void
    {
        $oct = $this->unpaid('October', 9000, '2026-10-05');
        $nov = $this->unpaid('November', 10000, '2026-11-05');
        $bundle = $this->openPlatformBundle([$oct, $nov]);

        // Still pending: "being confirmed", and nothing is settled by landing here.
        $this->get('/payment/bundle/' . $bundle->id . '/verify?id=' . $bundle->id . '&gateway=mpesa&payment_token=tok-x&callback=true&stk_success=true')
            ->assertRedirect('/pay/invoice/tok-x')->assertSessionHas('info');
        $this->assertSame(INVOICE_STATUS_PENDING, $this->invoiceStatus($oct));

        $this->bundleCallback($bundle, 0, 19000);
        $this->get('/payment/bundle/' . $bundle->id . '/verify?payment_token=tok-x')
            ->assertSessionHas('success', fn ($m) => str_contains($m, '2 invoices') && str_contains($m, '19,000'));
    }

    public function test_a_malformed_post_to_the_callback_is_ignored_quietly(): void
    {
        $this->postJson('/api/payment/confirm?type=RentBundle&id=1', [])->assertOk();
        $this->postJson('/api/payment/confirm', ['Body' => ['stkCallback' => []]])->assertOk();
        $this->assertSame(0, $this->walletCredits());
    }

    public function test_the_bundle_email_says_a_receipt_for_each_invoice_is_attached(): void
    {
        $content = ['subject' => 's', 'message' => 'm', 'title' => 't', 'method' => 'mpesa', 'status' => 'Paid', 'amount' => 2, 'invoiceNo' => 'A, B', 'month' => 'Oct, Nov', 'code' => 'X', 'receiptUrl' => '/'];
        $many = view('mail.rent-payment-success', ['content' => $content + ['invoiceIds' => [1, 2]]])->render();
        $one  = view('mail.rent-payment-success', ['content' => $content + ['invoiceIds' => [1]]])->render();

        $this->assertStringContainsString('A receipt for each invoice is attached', $many);
        $this->assertStringContainsString('Your receipt is also attached', $one);
    }

    public function test_an_owner_opening_a_tenants_pay_link_never_becomes_the_payer(): void
    {
        $this->stkAccepted();
        $oct = $this->unpaid('October', 9000, '2026-10-05', 1, self::OWNER, 'tok-oct');

        $this->actingAs(\App\Models\User::find(self::OWNER))
            ->postJson('/instant-invoice-pay/tok-oct/bundle', ['mpesa_number' => '0712345678', 'invoice_ids' => [$oct]])
            ->assertOk();

        $this->assertSame(31, (int) PaymentBundle::first()->user_id);                      // the tenant, not the owner
        $this->assertSame(31, (int) Order::where('bundle_id', PaymentBundle::first()->id)->value('user_id'));
    }
}
