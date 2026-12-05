<?php

namespace Tests\Feature\Owner;

use App\Http\Middleware\EnforceOwnerStanding;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\PausedLockUi;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Paused-account polish (2026-12-04): the UI lock mirrors the server guard, reductive actions stay
 * open, the owner can't write platform settings, invoice prefix + neutral line description.
 */
class PausedPolishTest extends TestCase
{
    private function hits(array $sources, string $path): bool
    {
        foreach ($sources as $src) {
            if (preg_match('#' . str_replace('#', '\#', $src) . '#', $path)) {
                return true;
            }
        }
        return false;
    }

    public function test_the_ui_lock_covers_exactly_what_the_server_refuses(): void
    {
        $cfg = PausedLockUi::config();

        // blocked writes are greyed out …
        $this->assertTrue($this->hits($cfg['forms'], '/' . ltrim(parse_url(route('owner.invoice.store'), PHP_URL_PATH), '/')));
        $this->assertTrue($this->hits($cfg['forms'], parse_url(route('sms-mail.sms.send'), PHP_URL_PATH)));
        // … money-settling and never-locked ones are not
        $this->assertFalse($this->hits($cfg['forms'], parse_url(route('owner.wallet.withdraw'), PHP_URL_PATH)));
        $this->assertFalse($this->hits($cfg['forms'], parse_url(route('owner.invoice.payment.status'), PHP_URL_PATH)));
        $this->assertFalse($this->hits($cfg['forms'], parse_url(route('owner.ticket.reply'), PHP_URL_PATH)));
        // entry pages
        $this->assertTrue($this->hits($cfg['entries'], parse_url(route('owner.property.add'), PHP_URL_PATH)));
        $this->assertTrue($this->hits($cfg['entries'], parse_url(route('owner.tenant.create'), PHP_URL_PATH)));
        $this->assertFalse($this->hits($cfg['entries'], parse_url(route('owner.tenant.index'), PHP_URL_PATH)));
    }

    public function test_route_parameters_become_wildcards(): void
    {
        $re = PausedLockUi::pathRegex('owner/property/unit/{id}/edit');
        $this->assertSame(1, preg_match('#' . $re . '#', '/owner/property/unit/42/edit'));
        $this->assertSame(1, preg_match('#' . $re . '#', '/sub/owner/property/unit/42/edit')); // sub-folder install
        $this->assertSame(0, preg_match('#' . $re . '#', '/owner/property/unit/42/edit/more'));
    }

    /**
     * Regression 2026-12-05: "Send Agreement" was greyed out but still opened its modal. Bootstrap 5
     * delegates data-bs-toggle with a CAPTURE listener on document, registered before our guard, so a
     * document-level guard ran second. The guard must sit on window capture (always first).
     */
    public function test_the_ui_guard_runs_before_bootstraps_modal_toggle(): void
    {
        $src = file_get_contents(resource_path('views/owner/partials/paused-lock.blade.php'));

        $this->assertStringContainsString("window.addEventListener('click'", $src);
        $this->assertStringContainsString("window.addEventListener('submit'", $src);
        $this->assertStringNotContainsString("document.addEventListener('click'", $src);
        $this->assertContains('#sendAgreementModal', PausedLockUi::config()['modals']);
    }

    public function test_taking_things_away_stays_open_while_paused(): void
    {
        foreach (['owner.property.unit.delete', 'owner.property.destroy', 'owner.tenant.delete', 'owner.products.destroy',
                     'owner.tax.mri.filed', 'owner.invoice.send.notification'] as $name) {
            $this->assertTrue(EnforceOwnerStanding::allowed($name), $name);
        }
        foreach (['owner.property.unit.store', 'owner.tenant.store', 'owner.invoice.store', 'owner.tax.mri.settings'] as $name) {
            $this->assertFalse(EnforceOwnerStanding::allowed($name), $name);
        }
    }

    public function test_owners_cannot_write_platform_settings_or_env(): void
    {
        foreach (['owner.setting.general-setting.update', 'owner.setting.general-setting-env.update',
                     'owner.setting.general-setting', 'owner.setting.smtp.setting', 'owner.setting.color-setting', 'owner.cache.clear'] as $name) {
            $this->assertFalse(Route::has($name), $name);
        }
        // nothing under /owner may reach the old global writers
        foreach (Route::getRoutes() as $r) {
            if (str_starts_with($r->uri(), 'owner/')) {
                $this->assertNotContains($r->getActionMethod(), ['generalSettingUpdate', 'generalSettingEnvUpdate', 'migrateSeed', 'storageLink'], $r->uri());
            }
        }
    }

    public function test_default_prefix_is_made_from_the_business_name(): void
    {
        $this->assertSame('SH', ownerInvoicePrefixFromName('Selman Heights'));
        $this->assertSame('ZMA', ownerInvoicePrefixFromName('ZM Appartments'));
        $this->assertSame('SP', ownerInvoicePrefixFromName('Sentar Properties Ltd'));
        $this->assertSame('ZAC', ownerInvoicePrefixFromName('Zack'));
        $this->assertSame('INV', ownerInvoicePrefixFromName(''));
        $this->assertSame('ACME2', ownerInvoicePrefixClean(' acme-2 '));
    }

    public function test_a_blank_line_note_reads_billed_for_the_period(): void
    {
        $inv = new Invoice();
        $inv->billing_period = '2026-12-01';
        $this->assertSame('Billed for December 2026', InvoiceItem::descriptionOr('  ', $inv));
        $this->assertSame('Water — meter 4', InvoiceItem::descriptionOr('Water — meter 4', $inv));

        $manual = new Invoice();
        $manual->month = 'November';
        $manual->created_at = now()->setDate(2026, 11, 20);
        $this->assertSame('Billed for November 2026', InvoiceItem::descriptionOr(null, $manual));
        $this->assertSame('Billed charge', InvoiceItem::descriptionOr('', null));
    }

    public function test_only_active_paid_subscription_tiers_can_be_bought(): void
    {
        $pkg = fn (array $a) => new \App\Models\Package($a + ['status' => ACTIVE, 'is_trail' => 0, 'pricing_model' => 'subscription', 'monthly_price' => 4000, 'yearly_price' => 40000]);

        $this->assertTrue(\App\Models\Package::isPurchasable($pkg([])));
        $this->assertFalse(\App\Models\Package::isPurchasable($pkg(['is_trail' => ACTIVE, 'monthly_price' => 0, 'yearly_price' => 0])), 'trial');
        $this->assertFalse(\App\Models\Package::isPurchasable($pkg(['pricing_model' => 'free', 'monthly_price' => 0, 'yearly_price' => 0])), 'free');
        $this->assertFalse(\App\Models\Package::isPurchasable($pkg(['pricing_model' => 'transaction'])), 'transaction');
        $this->assertFalse(\App\Models\Package::isPurchasable($pkg(['status' => 0])), 'inactive');
        $this->assertFalse(\App\Models\Package::isPurchasable(null));
    }
}
