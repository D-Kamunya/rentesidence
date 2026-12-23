<?php

namespace Tests\Feature\Owner;

use App\Http\Controllers\Storefront\VacancyStorefrontController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The property's digital twin (twin-page spec, 2026-12-05): the property is the headline, occupancy
 * is only ever an aggregate, and bedroom/rent facts come from AVAILABLE units alone.
 */
class PropertyTwinPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.twin_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'twin_sqlite']);
        DB::purge('twin_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('contact_number')->nullable(); $t->tinyInteger('role')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('properties', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('name'); $t->text('description')->nullable(); $t->unsignedBigInteger('thumbnail_image_id')->nullable(); $t->unsignedBigInteger('maintainer_id')->nullable(); $t->text('features')->nullable(); $t->string('features_other')->nullable(); $t->text('house_rules')->nullable(); $t->string('public_contact', 12)->default('owner'); $t->string('public_code', 12)->nullable()->unique(); $t->tinyInteger('status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_details', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('city_id')->nullable(); $t->string('state_id')->nullable(); $t->text('address')->nullable(); $t->text('map_link')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_units', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->string('unit_name')->nullable(); $t->integer('bedroom')->nullable(); $t->decimal('general_rent', 14, 2)->default(0); $t->timestamp('listing_hidden_until')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('property_unit_images', function ($t) { $t->id(); $t->unsignedBigInteger('unit_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('file_managers', function ($t) { $t->id(); $t->string('origin_type')->nullable(); $t->unsignedBigInteger('origin_id')->nullable(); $t->string('folder_name')->nullable(); $t->string('file_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('unit_id')->nullable(); $t->tinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('house_hunt_applications', function ($t) { $t->id(); $t->unsignedBigInteger('property_unit_id'); $t->tinyInteger('status')->default(2); $t->timestamp('hold_expires_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('information', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('name'); $t->string('distance')->nullable(); $t->string('additional_information')->nullable(); $t->string('contact_number')->nullable(); $t->softDeletes(); $t->timestamps(); });

        Schema::create('property_page_scans', function ($t) { $t->id(); $t->unsignedBigInteger('property_id'); $t->date('day'); $t->unsignedInteger('scans')->default(0); $t->timestamps(); $t->unique(['property_id', 'day']); });

        DB::table('users')->insert(['id' => 10, 'first_name' => 'Ann', 'last_name' => 'Owner', 'contact_number' => '0712 345 678', 'role' => USER_ROLE_OWNER]);
        DB::table('users')->insert(['id' => 30, 'first_name' => 'Joe', 'last_name' => 'Care', 'contact_number' => '0733 000 111', 'role' => USER_ROLE_MAINTAINER]);
        DB::table('users')->insert(['id' => 20, 'first_name' => 'Ben', 'last_name' => 'Other', 'contact_number' => '0799 999 999', 'role' => USER_ROLE_OWNER]);
        DB::table('properties')->insert(['id' => 1, 'owner_user_id' => 10, 'name' => 'Riverside', 'description' => 'Quiet court near the river.']);
        DB::table('property_details')->insert(['property_id' => 1, 'city_id' => 'nairobi', 'address' => '12 River Road']);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A1', 'bedroom' => 1, 'general_rent' => 15000],
            ['id' => 2, 'property_id' => 1, 'unit_name' => 'A2', 'bedroom' => 2, 'general_rent' => 22000],
            ['id' => 3, 'property_id' => 1, 'unit_name' => 'PH', 'bedroom' => 5, 'general_rent' => 90000], // occupied
        ]);
        DB::table('tenants')->insert(['unit_id' => 3, 'status' => TENANT_STATUS_ACTIVE]);
        DB::table('information')->insert([
            ['property_id' => 1, 'owner_user_id' => 10, 'name' => 'City Hospital', 'distance' => '400m', 'contact_number' => '020 111 222'],
            ['property_id' => 2, 'owner_user_id' => 20, 'name' => 'Someone else\'s police post', 'distance' => null, 'contact_number' => null],
            ['property_id' => 1, 'owner_user_id' => 20, 'name' => 'Planted by another owner', 'distance' => null, 'contact_number' => null],
        ]);
    }

    private function twin(): array
    {
        return app(VacancyStorefrontController::class)->property(1)->getData();
    }

    public function test_the_property_is_the_headline_and_occupancy_is_only_an_aggregate(): void
    {
        $d = $this->twin();
        $this->assertSame('Riverside', $d['headline']);
        $this->assertSame(3, $d['twin']['homes']);
        $this->assertSame(2, $d['twin']['available']);
        $this->assertSame('1–2 bed', $d['twin']['bedRange']); // the occupied 5-bed never shows
        // The two extra figures are clear, distinct facts; rent comes from available units only.
        $this->assertSame([['value' => '1–2 bed', 'label' => 'Homes open now'], ['value' => 'KES 15,000', 'label' => 'Monthly rent from']], $d['twin']['stats']);
        $this->assertSame('Quiet court near the river.', $d['twin']['about']);
        $this->assertStringContainsString('google.com/maps/search', $d['twin']['directions']);
        $this->assertSame(['City Hospital'], $d['twin']['nearby']->pluck('name')->all());
    }

    public function test_a_full_or_hidden_property_still_has_a_page(): void
    {
        DB::table('property_units')->whereIn('id', [1, 2])->update(['listing_hidden_until' => now()->addDays(3)]);
        $d = $this->twin();
        $this->assertSame(0, $d['twin']['available']);
        $this->assertNull($d['twin']['bedRange']);
        $labels = array_column($d['twin']['stats'], 'label');
        $this->assertSame($labels, array_unique($labels)); // never the same card twice
        $this->assertSame(3, $d['twin']['homes']);
    }

    public function test_directions_fall_back_to_a_web_map_link_only(): void
    {
        DB::table('property_details')->update(['address' => null, 'map_link' => 'javascript:alert(1)']);
        $this->assertNull($this->twin()['twin']['directions']);
        DB::table('property_details')->update(['map_link' => 'https://maps.example/x']);
        $this->assertSame('https://maps.example/x', $this->twin()['twin']['directions']);
    }

    // ── Page details the owner controls ───────────────────────────────────────────────────────

    private function save(array $in, int $as = 10, int $property = 1)
    {
        $this->actingAs(\App\Models\User::find($as));
        return app(\App\Http\Controllers\Owner\VacancyShareController::class)->pageUpdate(
            \Illuminate\Http\Request::create('/x', 'POST', $in), $property, app(\App\Services\PropertyPageService::class));
    }

    public function test_features_and_rules_appear_once_the_owner_saves_them(): void
    {
        $this->assertSame([], $this->twin()['twin']['features']);
        $this->save(['features' => ['cctv', 'borehole'], 'features_other' => 'Rooftop, ', 'house_rules' => "No loud music\r\n\r\nPets by arrangement", 'public_contact' => 'owner']);
        $t = $this->twin()['twin'];
        $this->assertSame(['Borehole', 'CCTV', 'Rooftop'], $t['features']);
        $this->assertSame(['No loud music', 'Pets by arrangement'], $t['rules']);
    }

    public function test_the_contact_follows_the_owners_choice_exactly(): void
    {
        $c = $this->twin()['twin']['contact']; // default: the owner
        $this->assertSame('Landlord', $c['label']);
        $this->assertStringContainsString('wa.me/254712345678', $c['whatsapp']);

        $this->save(['public_contact' => 'none']);
        $this->assertNull($this->twin()['twin']['contact']);

        // Caretaker chosen but none assigned → nobody; never silently the owner.
        $this->save(['public_contact' => 'caretaker']);
        $this->assertNull($this->twin()['twin']['contact']);

        DB::table('properties')->where('id', 1)->update(['maintainer_id' => 30]);
        $c = $this->twin()['twin']['contact'];
        $this->assertSame('Caretaker', $c['label']);
        $this->assertSame('0733 000 111', $c['phone']);
    }

    public function test_unknown_features_and_contact_choices_are_refused(): void
    {
        foreach ([['features' => ['helipad'], 'public_contact' => 'owner'], ['public_contact' => 'everyone']] as $bad) {
            try {
                $this->save($bad);
                $this->fail('Expected a validation error');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_an_owner_cannot_edit_another_owners_page(): void
    {
        try {
            $this->save(['public_contact' => 'none'], 20);
            $this->fail('Expected not found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $this->assertSame('owner', DB::table('properties')->where('id', 1)->value('public_contact'));
        }
    }

    public function test_the_page_editor_stays_open_while_paused(): void
    {
        $this->assertTrue(\App\Http\Middleware\EnforceOwnerStanding::allowed('owner.vacancy.page.update'));
    }

    // ── The printed QR: short code + scan count ───────────────────────────────────────────────

    private function scan(string $code, string $agent = 'Mozilla/5.0 (iPhone)')
    {
        $req = \Illuminate\Http\Request::create('/p/' . $code, 'GET', [], [], [], ['HTTP_USER_AGENT' => $agent]);
        return app(VacancyStorefrontController::class)->short($req, $code, app(\App\Services\PropertyPageService::class));
    }

    private function code(): string
    {
        return app(\App\Services\PropertyPageService::class)->code(\App\Models\Property::find(1));
    }

    public function test_a_property_code_is_minted_once_and_never_changes(): void
    {
        $code = $this->code();
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{7}$/', $code);
        $this->assertSame($code, $this->code());
        $this->assertStringEndsWith('/p/' . $code, app(\App\Services\PropertyPageService::class)->shortUrl(\App\Models\Property::find(1)));
    }

    public function test_scans_are_counted_per_day_and_redirect_to_the_page(): void
    {
        $code = $this->code();
        $res = $this->scan($code);
        $this->scan(strtolower($code)); // typed from a plate

        $this->assertSame(302, $res->getStatusCode());
        $this->assertStringEndsWith('/vacancies/p/1', $res->headers->get('Location'));
        $this->assertSame(1, DB::table('property_page_scans')->count());
        $this->assertSame([1 => 2], app(\App\Services\PropertyPageService::class)->scansThisMonth([1]));
    }

    public function test_the_owner_and_bots_are_not_counted(): void
    {
        $code = $this->code();
        $this->scan($code, 'facebookexternalhit/1.1');
        $this->actingAs(\App\Models\User::find(10));
        $this->scan($code);
        $this->assertSame([], app(\App\Services\PropertyPageService::class)->scansThisMonth([1]));
    }

    public function test_an_unknown_code_is_not_found(): void
    {
        try {
            $this->scan('ZZZZZZZ');
            $this->fail('Expected a 404');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    // ── The all-properties page: one shared contact card ──────────────────────────────────────

    private function shared(): ?array
    {
        return app(\App\Services\PropertyPageService::class)->sharedContact(\App\Models\Property::where('owner_user_id', 10)->get(), 10);
    }

    public function test_the_shared_contact_shows_only_when_no_property_chose_otherwise(): void
    {
        DB::table('properties')->insert(['id' => 2, 'owner_user_id' => 10, 'name' => 'Hillview']);
        $this->assertSame('0712 345 678', $this->shared()['phone']);

        foreach (['none', 'caretaker'] as $choice) {
            DB::table('properties')->where('id', 2)->update(['public_contact' => $choice]);
            $this->assertNull($this->shared(), "hidden or redirected on one property ($choice) keeps the shared card off");
        }
    }

    public function test_nearby_places_without_a_photo_get_a_matching_cover(): void
    {
        $p = app(\App\Services\PropertyPageService::class);
        $this->assertSame('health', $p->nearbyKind('City Hospital'));
        $this->assertSame('safety', $p->nearbyKind('Central Police Post'));
        $this->assertSame('school', $p->nearbyKind('Hill Academy'));
        $this->assertSame('place', $p->nearbyKind('The old fig tree'));
    }

    public function test_whatsapp_is_offered_only_for_a_usable_number(): void
    {
        $p = app(\App\Services\PropertyPageService::class);
        foreach (['0712 345 678', '0112345678', '254712345678', '+254 712-345-678', '712345678'] as $ok) {
            $this->assertStringStartsWith('254', (string) $p->whatsappNumber($ok), $ok);
        }
        $this->assertSame('447911123456', $p->whatsappNumber('+44 7911 123456'));
        foreach (['071438900589798', '12345', '020 111 222', '+254 812 345 678', 'call me', '', null] as $bad) {
            $this->assertNull($p->whatsappNumber($bad), (string) $bad);
        }

        DB::table('users')->where('id', 10)->update(['contact_number' => '071438900589798']);
        $c = $this->twin()['twin']['contact'];
        $this->assertNull($c['whatsapp']);            // no broken WhatsApp button…
        $this->assertSame('071438900589798', $c['tel']); // …Call still shows
    }

    // ── Page strength ─────────────────────────────────────────────────────────────────────────

    private function strength(int $id = 1): array
    {
        return app(\App\Services\PropertyPageService::class)->strength(\App\Models\Property::where('id', $id)->get())[$id];
    }

    public function test_page_strength_grows_with_what_the_owner_adds(): void
    {
        DB::table('properties')->update(['description' => 'short']);
        $s = $this->strength();
        $this->assertSame(10, $s['percent']);                 // only the working contact
        $this->assertFalse($s['strong']);
        $this->assertContains('Add nearby places (1 of 3)', array_column($s['missing'], 'label'));

        DB::table('properties')->where('id', 1)->update([
            'description' => 'A quiet, well-kept court two minutes from the river road.',
            'features' => json_encode(['cctv', 'parking', 'lift']), 'house_rules' => 'No loud music',
        ]);
        DB::table('information')->insert([['property_id' => 1, 'owner_user_id' => 10, 'name' => 'School'], ['property_id' => 1, 'owner_user_id' => 10, 'name' => 'Market']]);
        $s = $this->strength();
        $this->assertSame(65, $s['percent']);
        $this->assertSame(['Add a building photo', 'Photograph your vacant units'], array_column($s['missing'], 'label')); // biggest first

        // Photos on every vacant unit tips it over the line.
        DB::table('property_unit_images')->insert([['unit_id' => 1], ['unit_id' => 2]]);
        $this->assertTrue($this->strength()['strong']);
    }

    public function test_hiding_contacts_counts_as_a_choice_but_a_broken_number_does_not(): void
    {
        DB::table('users')->where('id', 10)->update(['contact_number' => '12345']);
        $this->assertContains('Fix who people can contact', array_column($this->strength()['missing'], 'label'));

        DB::table('properties')->where('id', 1)->update(['public_contact' => 'none']);
        $this->assertNotContains('Fix who people can contact', array_column($this->strength()['missing'], 'label'));
    }

    public function test_only_live_thin_pages_are_prompted(): void
    {
        DB::table('properties')->insert([
            ['id' => 5, 'owner_user_id' => 10, 'name' => 'No units yet'],
            ['id' => 6, 'owner_user_id' => 20, 'name' => 'Not mine'],
        ]);
        DB::table('property_units')->insert(['id' => 60, 'property_id' => 6]);
        $thin = app(\App\Services\PropertyPageService::class)->thinPages(10);
        $this->assertSame(['Riverside'], $thin->pluck('name')->all());
    }

    // ── All-properties page: each property's summary band (2026-12-10) ─────────────────────────

    public function test_the_all_properties_band_gets_its_facts_from_available_homes_only(): void
    {
        Schema::table('users', fn ($t) => $t->string('storefront_token')->nullable());
        DB::table('users')->where('id', 10)->update(['storefront_token' => 'tok-ann']);

        $info = app(VacancyStorefrontController::class)->owner('tok-ann')->getData()['propertyInfo'][1];

        $this->assertSame(3, $info['homes']);                // every home counts toward the total…
        $this->assertSame('1–2 bed', $info['beds']);          // …but the occupied 5-bed penthouse is never advertised
        $this->assertEquals(15000, $info['rentFrom']);
    }

    public function test_public_unit_labels_never_print_zero_or_na(): void
    {
        $f = \App\Support\UnitFeatures::class;
        $this->assertSame('Bedsitter', $f::bedLabel(0));      // the unit form: "0 = bedsitter / studio"
        $this->assertSame('2 bed', $f::bedLabel(2));
        $this->assertNull($f::bedLabel(null));
        $this->assertNull($f::bathLabel(0));
        $this->assertNull($f::bathLabel(null));
        $this->assertSame('1 bath', $f::bathLabel(1));
        $this->assertFalse($f::hasRent(0));
        $this->assertFalse($f::hasRent(null));
        $this->assertTrue($f::hasRent(15000));
    }

    public function test_bedsitters_count_in_the_bedroom_range_and_an_unset_count_does_not(): void
    {
        Schema::table('users', fn ($t) => $t->string('storefront_token')->nullable());
        DB::table('users')->where('id', 10)->update(['storefront_token' => 'tok-ann']);
        $beds = fn () => app(VacancyStorefrontController::class)->owner('tok-ann')->getData()['propertyInfo'][1]['beds'];

        DB::table('property_units')->where('id', 1)->update(['bedroom' => 0]);
        $this->assertSame('Bedsitter–2 bed', $beds());

        DB::table('property_units')->where('id', 2)->update(['bedroom' => 0]);
        $this->assertSame('Bedsitter', $beds());

        DB::table('property_units')->whereIn('id', [1, 2])->update(['bedroom' => null]);
        $this->assertNull($beds());                          // unknown is never shown as a bedsitter
    }

    public function test_the_public_unit_cards_say_rent_on_request_and_bedsitter_instead_of_zeros(): void
    {
        Schema::table('users', fn ($t) => $t->string('storefront_token')->nullable());
        DB::table('users')->where('id', 10)->update(['storefront_token' => 'tok-ann']);
        DB::table('property_units')->where('id', 1)->update(['bedroom' => 0, 'general_rent' => 0]);
        // Bare public layout (the real one needs the whole site's settings tables) + the locale lookup.
        Schema::create('languages', function ($t) { $t->id(); $t->string('name'); $t->string('code'); $t->string('default')->nullable(); $t->softDeletes(); $t->timestamps(); });
        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => (string) ACTIVE]);
        \Illuminate\Support\Facades\View::getFinder()->prependLocation(base_path('tests/Feature/Tenant/pay-card-views'));

        $html = $this->get(route('storefront.owner', 'tok-ann'))->assertOk()->getContent();

        $this->assertStringContainsString('Rent on request', $html);
        $this->assertStringContainsString('Bedsitter', $html);
        $this->assertStringContainsString('KES 22,000', $html);   // the priced unit still shows its rent
        $this->assertDoesNotMatchRegularExpression('/KES 0\b/', $html);
        $this->assertDoesNotMatchRegularExpression('/>\s*0 (bed|bath)\b/', $html);
        $this->assertStringNotContainsString('N/A', $html);
    }

    private function storefrontHtml(string $route, $param): string
    {
        if (! Schema::hasColumn('users', 'storefront_token')) {
            Schema::table('users', fn ($t) => $t->string('storefront_token')->nullable());
        }
        DB::table('users')->where('id', 10)->update(['storefront_token' => 'tok-ann']);
        if (! Schema::hasTable('languages')) {
            Schema::create('languages', function ($t) { $t->id(); $t->string('name'); $t->string('code'); $t->string('default')->nullable(); $t->softDeletes(); $t->timestamps(); });
            DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => (string) ACTIVE]);
        }
        \Illuminate\Support\Facades\View::getFinder()->prependLocation(base_path('tests/Feature/Tenant/pay-card-views'));

        return $this->get(route($route, $param))->assertOk()->getContent();
    }

    private function addVacantUnits(int $n): void
    {
        foreach (range(1, $n) as $i) {
            DB::table('property_units')->insert(['property_id' => 1, 'unit_name' => 'B' . $i, 'bedroom' => 2, 'general_rent' => 20000]);
        }
    }

    // User, 2026-12-23: a "View property" button above a full unit list read as "the units are behind this".
    public function test_the_all_properties_page_previews_three_homes_and_ends_in_one_way_in(): void
    {
        $this->addVacantUnits(3);                            // 5 vacant: A1, A2, B1..B3
        $html = $this->storefrontHtml('storefront.owner', 'tok-ann');

        $this->assertSame(3, substr_count($html, 'class="sf-card"'));
        $this->assertStringContainsString('See all 5 available homes at Riverside', $html);
        $this->assertStringContainsString('href="' . route('storefront.property', 1) . '#available"', $html);
        $this->assertStringNotContainsString('View property', $html);   // no second button up top
        $this->assertSame(1, substr_count($html, 'class="tw-btn sf-propgroup__all"'));
    }

    public function test_a_property_with_few_homes_shows_them_all_and_still_links_to_its_page(): void
    {
        $html = $this->storefrontHtml('storefront.owner', 'tok-ann'); // 2 vacant

        $this->assertSame(2, substr_count($html, 'class="sf-card"'));
        $this->assertStringContainsString('More about Riverside', $html);
        $this->assertStringNotContainsString('See all', $html);
        $this->assertStringContainsString('href="' . route('storefront.property', 1) . '#available"', $html);
    }

    public function test_the_property_page_itself_still_lists_every_home(): void
    {
        $this->addVacantUnits(3);
        $html = $this->storefrontHtml('storefront.property', 1);

        $this->assertSame(5, substr_count($html, 'class="sf-card"'));
        $this->assertStringContainsString('id="available"', $html);
        $this->assertStringNotContainsString('class="tw-btn sf-propgroup__all"', $html);
    }

    private function band(array $info): string
    {
        return view('storefront.partials.twin-property-summary', ['name' => 'Riverside', 'info' => $info + [
            'about' => null, 'features' => [], 'contact' => null, 'homes' => 3, 'beds' => null, 'rentFrom' => null,
        ]])->render();
    }

    public function test_the_band_shows_the_facts_and_leaves_the_way_in_to_after_the_homes(): void
    {
        $html = $this->band(['beds' => '1–2 bed', 'rentFrom' => 15000.0, 'about' => 'Quiet court near the river.']);

        $this->assertSame(3, substr_count($html, 'class="sf-propsum__fact"'));
        $this->assertStringContainsString('1–2 bed', $html);
        $this->assertStringContainsString('KES 15,000', $html);
        $this->assertStringContainsString('Quiet court near the river.', $html);
        $this->assertStringNotContainsString('href=', $html);   // the one way in sits after the unit preview
        $this->assertStringNotContainsString('24/7', $html); // no stand-in needed with three real facts
    }

    public function test_a_thin_property_still_gets_a_full_band_and_never_a_zero_rent(): void
    {
        $html = $this->band([]); // owner wrote nothing, no bedrooms, no rent

        $this->assertStringContainsString('Riverside has 3 homes.', $html);
        $this->assertStringContainsString('Apply online', $html);   // honest stand-in tops the strip up
        $this->assertSame(2, substr_count($html, 'class="sf-propsum__fact"'));
        $this->assertStringNotContainsString('KES 0', $html);
    }

    // ── Dashboard card: compact + collapsible, but the count and the weakest page always show ───────

    private function renderCard(int $asOwner = 10): string
    {
        $this->actingAs(\App\Models\User::find($asOwner));

        return view('owner.partials.page-strength-card')->render();
    }

    public function test_the_dashboard_card_shows_the_three_weakest_and_folds_the_rest(): void
    {
        foreach ([7 => 'Bare One', 8 => 'Bare Two', 9 => 'Bare Three'] as $id => $name) {
            DB::table('properties')->insert(['id' => $id, 'owner_user_id' => 10, 'name' => $name]);
            DB::table('property_units')->insert(['property_id' => $id, 'unit_name' => 'U' . $id]);
        }
        DB::table('properties')->insert(['id' => 6, 'owner_user_id' => 20, 'name' => 'Not mine']);
        DB::table('property_units')->insert(['property_id' => 6, 'unit_name' => 'X']);

        $thin = app(\App\Services\PropertyPageService::class)->thinPages(10);
        $html = $this->renderCard();

        $this->assertStringContainsString('4 property pages need a little more', $html);
        $this->assertSame(4, substr_count($html, 'class="pgs-row"'), 'every thin page is in the card');
        $this->assertSame(1, substr_count($html, 'hidden data-pgs-extra'), 'only pages past the weakest 3 are folded');
        $this->assertStringContainsString('Show all 4 pages', $html);
        $this->assertStringContainsString('id="pgsToggle"', $html);
        // The collapsed band still names the weakest page and its next step.
        $this->assertMatchesRegularExpression('/pgs-card__nudge.*?<strong>' . preg_quote(e($thin->first()['name']), '/') . '<\/strong>/s', $html);
        $this->assertStringContainsString(e($thin->first()['missing'][0]['label']), $html);
        // Weakest first: the folded row is the strongest of the four.
        $this->assertMatchesRegularExpression('/hidden data-pgs-extra\s*>\s*<a[^>]*>' . preg_quote(e($thin->last()['name']), '/') . ' ↗/', $html);
        // Never another owner's property.
        $this->assertStringNotContainsString('Not mine', $html);
    }

    public function test_the_dashboard_card_has_no_show_all_with_three_or_fewer(): void
    {
        $html = $this->renderCard();
        $this->assertStringContainsString('1 property page needs a little more', $html);
        $this->assertStringNotContainsString('id="pgsMore"', $html);
        $this->assertStringNotContainsString('hidden data-pgs-extra', $html);
    }

    public function test_no_card_once_nothing_is_thin(): void
    {
        $this->assertSame('', trim($this->renderCard(20)));
    }

    // ── Paused owners can keep enriching their page; nearby places stay the owner's own ───────

    public function test_photos_and_nearby_places_stay_open_while_paused(): void
    {
        foreach (['owner.property.unit-image.store', 'owner.property.unit-image.category', 'owner.property.unit-image.caption',
                  'owner.property.thumbnailImage.update', 'owner.information.store'] as $route) {
            $this->assertTrue(\App\Http\Middleware\EnforceOwnerStanding::allowed($route), $route);
        }
        // …but not the rest of property management.
        $this->assertFalse(\App\Http\Middleware\EnforceOwnerStanding::allowed('owner.property.unit.store'));
    }

    public function test_an_owner_cannot_add_a_nearby_place_to_another_owners_property(): void
    {
        DB::table('properties')->insert(['id' => 6, 'owner_user_id' => 20, 'name' => 'Not mine']);
        $this->actingAs(\App\Models\User::find(10));
        $svc = app(\App\Services\InformationService::class);

        $res = $svc->store(\Illuminate\Http\Request::create('/x', 'POST', ['property_id' => 6, 'name' => 'Spam', 'distance' => '1m']));
        $this->assertFalse((bool) $res->getData(true)['status']);
        $this->assertSame(0, DB::table('information')->where('name', 'Spam')->count());

        $res = $svc->store(\Illuminate\Http\Request::create('/x', 'POST', ['property_id' => 1, 'name' => 'Clinic', 'distance' => '2km']));
        $this->assertTrue((bool) $res->getData(true)['status']);
    }

    public function test_the_page_ignores_nearby_places_planted_by_someone_else(): void
    {
        $names = $this->twin()['twin']['nearby']->pluck('name')->all();
        $this->assertSame(['City Hospital'], $names);
    }
}
