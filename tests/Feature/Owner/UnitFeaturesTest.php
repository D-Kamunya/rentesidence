<?php

namespace Tests\Feature\Owner;

use App\Http\Controllers\Owner\PropertyController;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\User;
use App\Services\PropertyService;
use App\Support\UnitFeatures;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Unit amenities as a tap checklist + condition/parking pickers (queue 2026-12-09 #2).
 * Storage stays a display-ready comma list, so the storefront / House Hunt chips are unchanged.
 */
class UnitFeaturesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.uf_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'uf_sqlite']);
        DB::purge('uf_sqlite');
        \Illuminate\Database\Eloquent\Model::unguard();

        $mk = function (string $table, array $cols) {
            Schema::create($table, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    $t->text($c)->nullable();
                }
                $t->softDeletes();
                $t->timestamps();
            });
        };
        $mk('users', ['first_name', 'email', 'role', 'owner_user_id', 'status']);
        $mk('properties', ['owner_user_id', 'name', 'number_of_unit', 'unit_type', 'usage', 'status', 'thumbnail_image_id']);
        $mk('property_units', ['property_id', 'unit_name', 'general_rent', 'bedroom', 'bath', 'kitchen', 'square_feet', 'amenities',
            'condition', 'parking', 'description', 'security_deposit_type', 'security_deposit', 'late_fee_type', 'late_fee',
            'incident_receipt', 'rent_type', 'monthly_due_day', 'yearly_due_day', 'lease_start_date', 'lease_end_date', 'lease_payment_due_date', 'usage']);
        $mk('property_unit_images', ['unit_id', 'folder_name', 'file_name']);
        $mk('tenants', ['user_id', 'owner_user_id', 'property_id', 'unit_id', 'status']);
        $mk('invoice_recurring_settings', ['owner_user_id', 'property_unit_id', 'amount']);
        $mk('file_managers', ['origin_type', 'origin_id', 'folder_name', 'file_name']);
        $mk('invoice_types', ['owner_user_id', 'name', 'tax', 'status']);
        $mk('invoice_recurring_setting_items', ['invoice_recurring_setting_id', 'invoice_type_id', 'amount']);

        DB::table('users')->insert([
            ['id' => 10, 'first_name' => 'Ann', 'email' => 'a@x.test', 'role' => USER_ROLE_OWNER],
            ['id' => 20, 'first_name' => 'Ben', 'email' => 'b@x.test', 'role' => USER_ROLE_OWNER],
        ]);
        DB::table('properties')->insert([
            ['id' => 1, 'owner_user_id' => 10, 'name' => 'Ann Court', 'number_of_unit' => 2],
            ['id' => 2, 'owner_user_id' => 20, 'name' => 'Ben Towers', 'number_of_unit' => 1],
        ]);
        DB::table('property_units')->insert([
            ['id' => 1, 'property_id' => 1, 'unit_name' => 'A1', 'amenities' => 'WiFi, AC, Parking', 'condition' => 'GOOD', 'parking' => 'N/A', 'square_feet' => 'N/A'],
            ['id' => 2, 'property_id' => 1, 'unit_name' => 'A2', 'amenities' => null, 'condition' => 'Brand new paint', 'parking' => 'OK', 'square_feet' => '450'],
            ['id' => 3, 'property_id' => 2, 'unit_name' => 'B1', 'amenities' => 'Balcony', 'condition' => null, 'parking' => null, 'square_feet' => null],
        ]);
        $this->actingAs(User::find(10));
    }

    // ── The split / compose rules ─────────────────────────────────────

    public function test_old_free_text_is_recognised_and_the_rest_stays_as_other(): void
    {
        $this->assertSame(['keys' => ['wifi', 'ac'], 'other' => 'Parking'], UnitFeatures::split('WiFi, AC, Parking'));
        $this->assertSame(['keys' => ['wifi', 'balcony'], 'other' => 'gym access'], UnitFeatures::split('Balcony, gym access, Wi-Fi'));
        $this->assertSame(['keys' => [], 'other' => ''], UnitFeatures::split('N/A'));
        $this->assertSame(['keys' => [], 'other' => ''], UnitFeatures::split(null));
    }

    public function test_compose_keeps_checklist_order_drops_unknown_keys_and_nothing_words(): void
    {
        $this->assertSame('Wi-Fi, Balcony, gym access', UnitFeatures::compose(['balcony', 'wifi', 'hacker'], 'gym access, n/a, '));
        $this->assertNull(UnitFeatures::compose([], ' , none'));
        $this->assertSame('Wi-Fi', UnitFeatures::compose(['wifi', 'wifi'], 'Wi-Fi')); // no duplicates
        $this->assertSame('x', UnitFeatures::compose('not-an-array', '<b>x</b>'));      // tags stripped, bad keys ignored
        // Round trip: what compose writes, split reads back the same.
        $this->assertSame(['keys' => ['wifi', 'balcony'], 'other' => 'gym access'], UnitFeatures::split(UnitFeatures::compose(['wifi', 'balcony'], 'gym access')));
    }

    public function test_old_condition_and_parking_text_maps_to_a_choice_or_nothing(): void
    {
        $this->assertSame('Good', UnitFeatures::matchChoice('condition', 'GOOD'));
        $this->assertSame('New', UnitFeatures::matchChoice('condition', 'Brand new paint'));
        $this->assertSame('Newly renovated', UnitFeatures::matchChoice('condition', 'renovated 2025'));
        $this->assertSame('Needs repair', UnitFeatures::matchChoice('condition', 'needs repairs'));
        $this->assertNull(UnitFeatures::matchChoice('condition', 'xyz'));
        $this->assertSame('1 private parking slot', UnitFeatures::matchChoice('parking', '1 car'));
        $this->assertSame('1 private parking slot', UnitFeatures::matchChoice('parking', '1 private slot')); // old label
        $this->assertSame('2+ private parking slots', UnitFeatures::matchChoice('parking', '2 cars'));
        $this->assertSame('Street parking', UnitFeatures::matchChoice('parking', 'street'));
        $this->assertNull(UnitFeatures::matchChoice('parking', 'OK'));   // test data, means nothing
        $this->assertNull(UnitFeatures::matchChoice('parking', 'N/A'));
    }

    public function test_condition_and_parking_nothing_words_save_as_empty(): void
    {
        $this->assertNull(UnitFeatures::cleanChoice('N/A'));
        $this->assertNull(UnitFeatures::cleanChoice('  '));
        $this->assertSame('No parking', UnitFeatures::cleanChoice('No parking')); // a real choice, kept
        $this->assertSame('Street parking', UnitFeatures::cleanChoice(' Street parking '));
    }

    // ── Saving: wizard (unitStore) and the All Units modal (unitEdit) ─

    public function test_wizard_save_turns_ticks_and_other_into_the_stored_list(): void
    {
        $res = app(PropertyService::class)->unitStore(new Request(['property_id' => 1, 'unit_type' => PROPERTY_UNIT_TYPE_MULTIPLE, 'multiple' => [
            'id' => [1, 2], 'unit_name' => ['A1', 'A2'], 'bedroom' => [1, 2], 'bath' => [1, 1], 'kitchen' => [1, 1],
            // Unit 2 ticked nothing, so it has no amenity_keys entry at all (that's how browsers post it).
            'amenity_keys' => [0 => ['wifi', 'balcony']],
            'amenities_other' => ['gym access', ''],
            'condition' => ['Good', 'junk'], 'parking' => ['Street parking', 'OK'],
        ]]));
        $this->assertTrue($res->getData(true)['status'], json_encode($res->getData(true)));

        $u1 = DB::table('property_units')->find(1);
        $this->assertSame('Wi-Fi, Balcony, gym access', $u1->amenities);
        $this->assertSame('Good', $u1->condition);
        $this->assertSame('Street parking', $u1->parking);
        $u2 = DB::table('property_units')->find(2);
        $this->assertNull($u2->amenities);
        $this->assertNull($u2->condition); // only real choices are stored
        $this->assertNull($u2->parking);
    }

    public function test_a_form_without_the_checklist_still_saves_plain_text(): void
    {
        app(PropertyService::class)->unitStore(new Request(['property_id' => 1, 'unit_type' => PROPERTY_UNIT_TYPE_MULTIPLE, 'multiple' => [
            'id' => [1, 2], 'unit_name' => ['A1', 'A2'], 'amenities' => ['Solar water', null],
        ]]));
        $this->assertSame('Solar water', DB::table('property_units')->where('id', 1)->value('amenities'));
    }

    public function test_modal_save_composes_the_list_too(): void
    {
        $res = app(PropertyService::class)->unitEdit(new Request(['property_id' => 1, 'unit_id' => 1, 'unit_name' => 'A1', 'general_rent' => 1,
            'rent_type' => PROPERTY_UNIT_RENT_TYPE_MONTHLY, 'monthly_due_day' => 1,
            'amenity_keys' => ['dsq', 'furnished'], 'amenities_other' => '', 'condition' => 'Fair', 'parking' => 'none']));
        $this->assertTrue($res->getData(true)['status'], json_encode($res->getData(true)));
        $u = DB::table('property_units')->find(1);
        $this->assertSame('Furnished, DSQ', $u->amenities);
        $this->assertSame('Fair', $u->condition);
        $this->assertNull($u->parking);
    }

    public function test_edit_modal_payload_carries_the_split_and_stays_owner_only(): void
    {
        $data = app(PropertyController::class)->unitDetails(1)->getData(true)['data'];
        $this->assertSame(['keys' => ['wifi', 'ac'], 'other' => 'Parking'], $data['amenities']);
        $this->assertSame(['condition' => 'Good', 'parking' => null], $data['choices']); // GOOD → Good, N/A → none

        // Owner B's unit: refused, as before (access-leak vigilance).
        $other = app(PropertyService::class)->getUnitById(3);
        $this->assertFalse($other->getData(true)['status']);
    }

    // ── Rendering ─────────────────────────────────────────────────────

    public function test_wizard_unit_step_renders_ticks_pickers_and_copy_bar(): void
    {
        $property = Property::find(1);
        $html = view('owner.property.partial.render-unit', [
            'property' => $property,
            'propertyUnits' => PropertyUnit::where('property_id', 1)->get(),
        ])->render();

        // Unit 1: WiFi + AC ticked from the old text, "Parking" left in Other, GOOD → Good picked.
        $this->assertMatchesRegularExpression('/name="multiple\[amenity_keys\]\[0\]\[\]" value="wifi" data-uf-key="wifi"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="multiple\[amenity_keys\]\[0\]\[\]" value="ac" data-uf-key="ac"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="multiple\[amenity_keys\]\[0\]\[\]" value="balcony" data-uf-key="balcony"\s+checked/', $html);
        $this->assertStringContainsString('value="Parking" placeholder="Other, separated by commas', $html);
        $this->assertStringContainsString('<option value="Good" selected>Good</option>', $html);
        // Unit 2: "Brand new paint" maps to New; parking "OK" was test data → nothing picked, never an "OK" option.
        $this->assertStringContainsString('<option value="New" selected>New</option>', $html);
        $this->assertStringNotContainsString('value="OK"', $html);
        $this->assertStringNotContainsString('value="Brand new paint"', $html);
        // "N/A" size shows empty; two units → the copy bar; the checklist style is printed once.
        $this->assertStringNotContainsString('value="N/A"', $html);
        $this->assertStringContainsString('js-unit-copy-first', $html);
        $this->assertSame(1, substr_count($html, '.uf-chips {'));
    }

    public function test_a_new_unit_starts_with_sensible_defaults(): void
    {
        DB::table('properties')->where('id', 1)->update(['number_of_unit' => 3]);
        $html = view('owner.property.partial.render-unit', [
            'property' => Property::find(1),
            'propertyUnits' => PropertyUnit::where('property_id', 1)->get(),
        ])->render();
        // Third card is new: named "Unit 3", 1 bed / 1 bath / 1 kitchen.
        $this->assertStringContainsString('value="Unit 3"', $html);
        $this->assertSame(3, substr_count($html, 'name="multiple[bedroom][]"'));
        $this->assertMatchesRegularExpression('/name="multiple\[kitchen\]\[\]"[^>]*\s+value="1"/', $html);
    }
}
