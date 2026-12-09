<?php

namespace Tests\Feature\Owner;

use Tests\TestCase;

/**
 * Queue 2026-12-09 #4: the tenant pages' secondary actions are visible buttons.
 * - All Tenants: "Import tenants" is an outlined button (was bare grey text: no ghost style on the page).
 * - Payments & Deposit: the Scan-to-pay QR sits WITH "+ Add New Invoice" in one group, outlined.
 * - Every tenant tab: the rail hero carries a Scan-to-pay QR chip for an active tenant only.
 */
class TenantPageButtonsTest extends TestCase
{
    public function test_all_tenants_import_button_is_a_visible_outlined_button(): void
    {
        $src = file_get_contents(resource_path('views/owner/tenants/index.blade.php'));
        $this->assertMatchesRegularExpression('/route\(\'owner\.tenant\.import\.index\'\) \}\}" class="ow-btn ow-btn--outline"/', $src);
        $this->assertStringContainsString('.ow-btn--outline { background:#fff; color:#185FA5; border:1px solid #185FA5;', $src);
        // Send logins is ghost, and ghost is now actually styled on this page.
        $this->assertStringContainsString('.ow-btn--ghost { background:#f3f4f6;', $src);
    }

    public function test_payment_tab_groups_the_qr_with_add_invoice(): void
    {
        $src = file_get_contents(resource_path('views/owner/tenants/details/payment.blade.php'));
        $this->assertMatchesRegularExpression(
            '/<div class="td-header__actions">\s*<a href="\{\{ route\(\'owner\.tenant\.pay-card\', \$tenant->id\) \}\}"[^>]*class="pf-btn pf-btn--outline"[\s\S]*?id="addInvoice"[\s\S]*?<\/button>\s*<\/div>/',
            $src
        );
        $css = file_get_contents(resource_path('views/owner/tenants/details/sidenav.blade.php'));
        $this->assertStringContainsString('.pf-btn--outline {', $css);
        $this->assertStringContainsString('.td-header__actions {', $css);
    }

    public function test_rail_hero_shows_the_qr_for_an_active_tenant_only(): void
    {
        $tenant = (object) ['id' => 7, 'first_name' => 'Ann', 'last_name' => 'Tenant', 'property_name' => 'Riverside',
            'unit_name' => 'A1', 'image' => '', 'status' => TENANT_STATUS_ACTIVE, 'user' => null, 'property' => null, 'unit' => null];

        $html = view('owner.tenants.details._hero', ['tenant' => $tenant])->render();
        $this->assertStringContainsString('class="td-rail__qr"', $html);
        $this->assertStringContainsString(route('owner.tenant.pay-card', 7), $html);

        $tenant->status = TENANT_STATUS_CLOSE;
        $this->assertStringNotContainsString('td-rail__qr', view('owner.tenants.details._hero', ['tenant' => $tenant])->render());
    }
}
