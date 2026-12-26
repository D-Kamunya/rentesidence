<?php

namespace Tests\Feature\Tenant;

use Tests\TestCase;

/**
 * The tenant invoice table carries the one-PIN bundle (user mockup, 2026-12-10). The page needs the
 * whole tenant shell to render, so this guards the rules in its source; the behaviour (ticks survive
 * paging + filters, untick-all disables, Outstanding selects all, phone bar) was checked in headless
 * Chrome. The money rules themselves are tested on the endpoint (tests/Feature/Payment/RentBundleTest).
 */
class InvoiceTableBundleTest extends TestCase
{
    private function source(): string
    {
        return file_get_contents(resource_path('views/tenant/invoices/index.blade.php'));
    }

    public function test_only_payable_invoices_get_a_tick_box_and_none_starts_ticked(): void
    {
        $src = $this->source();
        $this->assertMatchesRegularExpression('/@if \(in_array\(\(int\) \$invoice->id, \$payIds, true\)\)\s*<input type="checkbox" class="inv-pick cs-bundle__pick".{0,160}?@checked\(in_array\(\(int\) \$invoice->id, \$preselect, true\)\)/s', $src); // only pay-ahead's own months
        $this->assertStringNotContainsString('data-cs-bundle-all checked', $src);
        $this->assertStringContainsString("\$payIds  = isset(\$bundleRows) ? \$bundleRows->pluck('id')", $src); // payable list from RentBundleService::payable
    }

    public function test_a_row_can_still_be_paid_on_its_own(): void
    {
        $this->assertStringContainsString("route('tenant.invoice.pay', \$invoice->id)", $this->source()); // Pay Now: bank / cash / M-Pesa code too
    }

    public function test_the_panel_reads_ticks_from_the_whole_table_and_posts_to_the_bundle_endpoint(): void
    {
        $src = $this->source();
        $this->assertStringContainsString('data-source="#allDataTable"', $src);
        $this->assertStringContainsString("route('tenant.invoice.pay.bundle')", $src);
        $this->assertStringContainsString('data-cs-bundle-all', $src);
        $this->assertStringContainsString('data-cs-bundle-select-all', $src); // Outstanding = select all

        $js = file_get_contents(public_path('assets/js/custom/pay-bundle.js'));
        $this->assertStringContainsString('new jQuery.fn.dataTable.Api(source).rows().nodes()', $js); // every page, not just the visible one
    }

    public function test_the_shared_table_script_still_finds_status_in_column_6(): void
    {
        // The tick box lives INSIDE the "#" cell, so the shared alldatatables.init.js filter keeps working.
        $src = $this->source();
        $thead = substr($src, strpos($src, '<thead>'), strpos($src, '</thead>') - strpos($src, '<thead>'));
        $this->assertSame(8, substr_count($thead, '<th '));
        $this->assertStringContainsString('api.column(6)', file_get_contents(public_path('assets/js/pages/alldatatables.init.js')));
    }

    public function test_pay_ahead_hands_over_to_the_one_prompt_payment(): void
    {
        $src = $this->source();
        $modal = substr($src, strpos($src, 'id="payUpcomingModal"'));
        $this->assertStringContainsString("__('Prepare & pay')", $modal);
        $this->assertStringContainsString("__('Due')", $modal);                       // an invoiced month joins the same prompt…
        $this->assertStringNotContainsString("route('tenant.invoice.pay', \$month['invoice_id'])", $modal); // …instead of its own Pay now
        $this->assertStringContainsString("It isn\\'t added here.", $modal);            // what's already due is never added
        $this->assertStringNotContainsString('in the same prompt', $modal);

        $controller = file_get_contents(app_path('Http/Controllers/Tenant/InvoiceController.php'));
        $this->assertStringContainsString("->with('bundle_focus', true)", $controller); // lands on the pay panel…
        $this->assertStringContainsString("->with('bundle_preselect', \$prepared)", $controller); // …with ONLY the prepared months ticked
        $this->assertStringContainsString('@checked(in_array((int) $invoice->id, $preselect, true))', $src);
    }

    public function test_the_month_column_shows_the_year_billed_not_the_year_created(): void
    {
        $this->assertStringContainsString("\$invoice->billing_period ? \\Carbon\\Carbon::parse(\$invoice->billing_period)->format('Y')", $this->source());
    }

    public function test_the_pay_link_list_starts_unticked_too(): void
    {
        $partial = file_get_contents(resource_path('views/tenant/invoices/partials/pay-bundle.blade.php'));
        $this->assertMatchesRegularExpression('/<input type="checkbox" class="cs-bundle__pick".{0,120}?\$row->amount\)? \}\}">/', $partial); // no `checked`
        $this->assertStringContainsString('data-cs-bundle-select-all', $partial);
    }
}
