<?php

namespace Tests\Feature\Legal;

use App\Models\Setting;
use Database\Seeders\PolicyContentSeeder;
use Database\Seeders\PolicyPublicText;
use Database\Seeders\TermsConditionsSeeder;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** No drafting note or [placeholder] reaches a public policy page, on a new site or a live one. */
class PolicyPublicTextTest extends TestCase
{
    /** What the live policies held before 2026-12-26 (the old drafts' exact fragments). */
    private const OLD_TERMS = '<p><em>Effective date: [to be set on publication]. Version 1.0 (draft — pending legal review).</em></p><p>These Terms govern the Platform operated by [Company Legal Name], a company registered in the Republic of Kenya [registration no. / address] ("Centresidence", "we").</p>';
    private const OLD_PRIVACY = '<p><em>Effective date: [to be set on publication]. Version 1.0 (draft — pending legal / data-protection review).</em></p><p>This Privacy Policy explains how the Platform, operated by [Company Legal Name], a company registered in the Republic of Kenya [registration no. / registered address] ("Centresidence"), collects data.</p><p>Contact us at info@x.test or [Company address / Data Protection Officer contact].</p>';
    private const OLD_COOKIE = '<p><em>Effective date: [to be set on publication]. Version 1.0 (draft — pending legal review).</em></p><p>We keep this to the essentials — we do not use cookies to build advertising profiles or sell your data.</p><ul><li><strong>Analytics</strong> — where enabled, limited, privacy-respecting usage measurement to help us understand and improve how the Platform is used. [Adjust or remove this line to match the analytics actually deployed.]</li></ul>';

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function ($t) {
                $t->id();
                $t->string('option_key')->nullable();
                $t->longText('option_value')->nullable();
                $t->timestamps();
            });
        }
        Setting::query()->delete();
        config(['settings' => []]);
    }

    private static function assertPublic(string $html, string $what): void
    {
        self::assertDoesNotMatchRegularExpression('/\[[A-Z][^\]]*\]/', $html, "{$what}: a [placeholder] shows");
        self::assertStringNotContainsString('Effective date', $html, $what);
        self::assertStringNotContainsString('pending legal', $html, $what);
        self::assertStringNotContainsString('build advertising profiles', $html, $what);
    }

    public function test_a_new_site_gets_policies_with_nothing_internal_in_them(): void
    {
        (new TermsConditionsSeeder())->run();
        (new PolicyContentSeeder())->run();

        foreach (['terms_conditions', 'privacy_policy', 'cookie_policy'] as $key) {
            $this->assertNotEmpty(getOption($key));
            self::assertPublic(getOption($key), $key);
        }
        $this->assertStringContainsString('Meta (Facebook) Pixel', getOption('cookie_policy'));
    }

    public function test_a_live_site_already_seeded_is_tidied_and_keeps_its_terms_version(): void
    {
        foreach (['terms_conditions_seed_v1' => '1', 'privacy_policy_seed_v1' => '1', 'cookie_policy_seed_v1' => '1', 'terms_version' => '1.0',
                  'terms_conditions' => self::OLD_TERMS, 'privacy_policy' => self::OLD_PRIVACY, 'cookie_policy' => self::OLD_COOKIE] as $k => $v) {
            setOption($k, $v);
        }

        (new TermsConditionsSeeder())->run();
        (new PolicyContentSeeder())->run();

        foreach (['terms_conditions', 'privacy_policy', 'cookie_policy'] as $key) {
            self::assertPublic(getOption($key), $key);
        }
        $this->assertStringContainsString('Platform operated by Centresidence ("Centresidence"', getOption('terms_conditions'));
        $this->assertStringContainsString('Contact us at info@x.test.</p>', getOption('privacy_policy'));
        $this->assertStringContainsString('Meta (Facebook) Pixel', getOption('cookie_policy'));
        $this->assertSame('1.0', getOption('terms_version')); // wording tidy, not a new agreement: nobody is re-asked
    }

    public function test_text_an_admin_has_rewritten_is_left_exactly_as_it_is(): void
    {
        setOption('privacy_policy_seed_v1', '1');
        setOption('privacy_policy', '<p>Operated by Acme Ltd [our own bracket note].</p>');

        PolicyPublicText::tidyStored(['privacy_policy'], 'Centresidence');

        $this->assertSame('<p>Operated by Acme Ltd [our own bracket note].</p>', getOption('privacy_policy'));
    }
}
