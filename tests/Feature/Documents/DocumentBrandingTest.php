<?php

namespace Tests\Feature\Documents;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceType;
use App\Support\BrandedDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Every system-generated document carries the new CS mark (icon + "Real Estate. Simplified.
 * Connected."), via the shared common/partials/doc-brand-pdf (dompdf, base64) and
 * common/partials/doc-brand-strip (on-screen) partials. One test per surface in the
 * system-documents-cs-branding inventory that didn't already carry the mark.
 */
class DocumentBrandingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::unguard();
        config(['settings' => ['app_name' => 'Centresidence']]);

        // common.layouts.style (CommonMiddleware's locale lookup) + currencyPrice() both hit the DB —
        // the on-screen receipts pull both in, so an empty table of each is enough to satisfy them.
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->string('default')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => '1']);

        // common.layouts.script reads $errors, normally shared by the session error middleware.
        View::share('errors', new \Illuminate\Support\ViewErrorBag());
    }

    public function test_the_shared_pdf_brand_partial_carries_the_cs_mark_and_tagline(): void
    {
        $html = view('common.partials.doc-brand-pdf', ['docTitle' => 'Test Document'])->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Test Document', $html);
        $this->assertStringContainsString('Centresidence', $html);
    }

    public function test_the_shared_screen_brand_strip_carries_the_cs_mark_and_tagline(): void
    {
        $html = view('common.partials.doc-brand-strip')->render();

        $this->assertStringContainsString('assets/images/cs-icon.png', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
    }

    private function reportPayload(array $overrides = []): array
    {
        return array_merge([
            'title'     => 'Tenant Report',
            'headers'   => ['SL', 'Name'],
            'rows'      => [[1, 'Amina']],
            'totals'    => null,
            'logo'      => null, // no owner print logo set — the view falls back to the CS mark
            'appName'   => 'Centresidence',
            'ownerName' => 'Lan Lord',
        ], $overrides);
    }

    public function test_an_owner_report_pdf_export_falls_back_to_the_cs_mark_when_the_owner_has_no_print_logo(): void
    {
        $html = view('owner.report.pdf.table', $this->reportPayload())->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Powered by Centresidence', $html);
        $this->assertStringContainsString('Tenant Report', $html);
        $this->assertStringContainsString('Lan Lord', $html);
    }

    public function test_an_owner_report_pdf_export_leads_with_the_owners_own_print_logo_when_set(): void
    {
        $ownerLogo = 'data:image/png;base64,' . base64_encode('fake-owner-logo-bytes');
        $html = view('owner.report.pdf.table', $this->reportPayload(['logo' => $ownerLogo]))->render();

        $this->assertStringContainsString($ownerLogo, $html);
        $this->assertStringNotContainsString('Real Estate. Simplified. Connected.', $html); // no CS wordmark in the header
        $this->assertStringContainsString('Powered by Centresidence', $html); // but still credited in the footer
    }

    public function test_owner_logo_base64_reads_the_owners_own_print_logo_when_set(): void
    {
        config(['app.STORAGE_DRIVER' => 'public']);
        Storage::fake('public');
        Storage::disk('public')->put('files/Owner/logo-123.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('logo_id')->nullable(); $t->string('print_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('file_managers')->insert(['id' => 1, 'folder_name' => 'files/Owner', 'file_name' => 'logo-123.png']);
        DB::table('owners')->insert(['user_id' => 10, 'logo_id' => 1, 'print_name' => 'Lan Lord']);

        $this->assertStringStartsWith('data:image/png;base64,', BrandedDocument::ownerLogoBase64(10));
    }

    public function test_owner_logo_base64_is_null_when_the_owner_never_set_up_a_print_logo(): void
    {
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('logo_id')->nullable(); $t->string('print_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('owners')->insert(['user_id' => 20, 'logo_id' => null, 'print_name' => null]);

        $this->assertNull(BrandedDocument::ownerLogoBase64(20));
    }

    public function test_the_signed_agreement_pdf_carries_the_cs_mark(): void
    {
        $agreement = (object) [
            'template_data' => [],
            'owner' => (object) ['name' => 'Lan Lord'],
            'body' => '<p>Terms...</p>',
            'title' => 'Tenancy agreement',
            'id' => 7,
            'signature_method' => 'typed',
            'signature_data' => null,
            'signer_full_name' => 'Amina Tenant',
            'signed_at' => now(),
            'otp_verified_at' => now(),
            'signed_ip' => '127.0.0.1',
            'verification_code' => 'ABC123',
            'document_hash' => null,
            'events' => collect([(object) ['event' => 'signed', 'created_at' => now(), 'ip_address' => '127.0.0.1']]),
        ];

        $html = view('agreement.pdf.signed', ['agreement' => $agreement])->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Signed Agreement', $html);
    }

    public function test_the_invoice_print_carries_powered_by_centresidence_in_the_footer(): void
    {
        $invoice = new Invoice([
            'invoice_no' => 'INV-500', 'month' => 'December', 'due_date' => '2026-12-20',
            'amount' => 5000, 'status' => INVOICE_STATUS_PAID,
        ]);
        $invoice->updated_at = now();

        $item = new InvoiceItem(['description' => 'Rent for December', 'amount' => 5000, 'tax_amount' => 0]);
        $item->created_at = now();
        $item->setRelation('invoiceType', new InvoiceType(['name' => 'Rent']));

        $tenant = (object) ['first_name' => 'Amina', 'last_name' => 'Tenant', 'email' => 'amina@example.com', 'contact_number' => '0712345678', 'property_name' => 'Riverside Court', 'unit_name' => 'A1'];
        $owner  = (object) ['print_name' => null, 'folder_name' => null, 'file_name' => null];

        config(['settings' => ['app_name' => 'Centresidence', 'app_location' => 'Nairobi', 'app_contact_number' => '0700000000']]);

        $html = view('tenant.invoices.print', ['invoice' => $invoice, 'tenant' => $tenant, 'owner' => $owner, 'items' => [$item]])->render();

        $this->assertStringContainsString('Powered by Centresidence', $html);
        $this->assertStringContainsString('assets/images/cs-icon.png', $html);
    }

    public function test_the_on_screen_rent_receipt_carries_the_cs_brand_strip(): void
    {
        $invoice = (object) ['invoice_no' => 'INV-600', 'month' => 'December', 'status' => INVOICE_STATUS_PAID, 'due_date' => '2026-12-20', 'created_at' => now(), 'id' => 600, 'amount' => 5000];
        $order   = (object) ['updated_at' => now(), 'created_at' => now(), 'gatewayTitle' => 'M-Pesa', 'bank_name' => null, 'mpesa_transaction_code' => 'QAX123'];
        $owner   = (object) ['print_name' => 'Lan Lord', 'first_name' => 'Lan', 'last_name' => 'Lord'];
        $items   = [(object) ['invoiceType' => (object) ['name' => 'Rent'], 'description' => null, 'amount' => 5000]];

        $html = view('tenant.invoices.receipt', ['invoice' => $invoice, 'order' => $order, 'owner' => $owner, 'items' => $items])->render();

        $this->assertStringContainsString('assets/images/cs-icon.png', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Payment Receipt', $html);
    }

    public function test_the_marketplace_order_receipt_carries_the_cs_brand_strip(): void
    {
        View::getFinder()->prependLocation(__DIR__ . '/order-receipt-views');

        $order = (object) [
            'order_id' => 'ORD-900', 'payment_status' => PRODUCT_ORDER_STATUS_PAID, 'order_status' => ORDER_STATUS_COMPLETED,
            'created_at' => now(), 'gateway' => (object) ['slug' => 'mpesa', 'icon' => 'mpesa.png', 'title' => 'M-Pesa'],
            'bank_name' => null, 'mpesa_transaction_code' => 'QAX999', 'subtotal' => 1000, 'tax_amount' => 0,
            'tax_percentage' => 0, 'transaction_amount' => 1000, 'gateway_currency' => 'KES',
            'orderItems' => collect([(object) ['product' => (object) ['name' => 'Gas cylinder', 'category' => 'Gas', 'images' => null, 'price' => 1000], 'quantity' => 1]]),
        ];

        $html = view('tenant.products.order.receipt', ['order' => $order])->render();

        $this->assertStringContainsString('assets/images/cs-icon.png', $html);
        $this->assertStringContainsString('Real Estate. Simplified. Connected.', $html);
        $this->assertStringContainsString('Order Received', $html);
    }
}
