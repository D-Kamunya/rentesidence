<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Queue 2026-12-09 #5: the invoice prefix on invoice forms is a LABEL (the server never reads it),
 * the Settings page says plainly which prefix is in use, and the shared DataTables pager is one
 * pill per button and disappears when there's only one page.
 */
class InvoicePrefixLabelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.ipl_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'ipl_sqlite']);
        DB::purge('ipl_sqlite');
        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->tinyInteger('role')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('invoice_prefix')->nullable(); $t->string('print_name')->nullable(); $t->timestamps(); });
        DB::table('users')->insert(['id' => 10, 'first_name' => 'Selman', 'last_name' => 'Heights', 'role' => USER_ROLE_OWNER]);
        DB::table('owners')->insert(['id' => 1, 'user_id' => 10, 'print_name' => 'Selman Heights']);
        $this->actingAs(User::find(10));
    }

    public function test_the_prefix_is_a_label_with_a_hidden_field_and_a_settings_link(): void
    {
        $html = view('owner.invoice.partials.prefix-label', ['name' => 'name'])->render();

        $this->assertStringContainsString('<span data-prefix-text>SH</span>', $html);
        $this->assertStringContainsString('<input type="hidden" name="name" value="SH">', $html);
        $this->assertDoesNotMatchRegularExpression('/<input type="text"[^>]*name="name"/', $html); // nothing to focus or type in
        $this->assertStringContainsString(route('owner.setting.invoice-type.index') . '#invoicePrefix', $html);
        $this->assertStringContainsString('Change in Settings', $html);
    }

    public function test_every_invoice_form_uses_the_label_not_a_readonly_box(): void
    {
        foreach (['owner/invoice/index', 'owner/invoice/recurring', 'owner/tenants/details/payment'] as $view) {
            $src = file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertStringContainsString("@include('owner.invoice.partials.prefix-label'", $src, $view);
            $this->assertDoesNotMatchRegularExpression('/value="\{\{ ownerInvoicePrefix\(\(int\) auth\(\)->id\(\)\) \}\}"[^>]*readonly/', $src, $view);
        }
        // The edit modal shows the invoice's OWN prefix in the label.
        $this->assertStringContainsString('selector.find("[data-prefix-text]").text(response.data.invoice.name', file_get_contents(public_path('assets/js/custom/invoice.js')));
    }

    public function test_settings_can_name_the_business_name_default_even_when_a_custom_prefix_is_set(): void
    {
        $this->assertSame('SH', ownerInvoicePrefix(10));
        DB::table('owners')->where('user_id', 10)->update(['invoice_prefix' => 'zm1']);
        $this->assertSame('ZM1', ownerInvoicePrefix(10));
        $this->assertSame('SH', ownerInvoicePrefix(10, true)); // what clearing the box goes back to
    }

    public function test_settings_page_states_the_prefix_in_use_and_aligns_the_save(): void
    {
        $src = file_get_contents(resource_path('views/owner/setting/invoice-type.blade.php'));
        $this->assertStringContainsString("__('In use now')", $src);
        $this->assertStringContainsString("__('made from your business name')", $src);
        $this->assertStringContainsString("placeholder=\"{{ __('e.g. ABC') }}\"", $src); // never the live prefix as a grey "value"
        $this->assertStringContainsString('.ip-form { display:flex; align-items:stretch;', $src);
        // Its own section, well apart from the table above.
        $this->assertStringContainsString('<div class="ip-section" id="invoicePrefix">', $src);
        $this->assertStringContainsString('.ip-section { margin-top:56px; padding-top:32px;', $src);
    }

    public function test_shared_pager_is_one_pill_and_hides_on_a_single_page(): void
    {
        $css = file_get_contents(resource_path('views/common/layouts/datatable-style.blade.php'));
        // The list item is reset (no second box); the link is the only pill.
        $this->assertMatchesRegularExpression('/li\.paginate_button\.current \{\s*border: 0 !important; padding: 0 !important; background: transparent !important;/', $css);
        $this->assertStringContainsString('li.paginate_button > .page-link {', $css);
        $this->assertStringContainsString('li.paginate_button.disabled > .page-link {', $css);
        $this->assertStringContainsString('.dataTables_paginate:has(.paginate_button.previous.disabled):has(.paginate_button.next.disabled) { display: none; }', $css);
    }
}
