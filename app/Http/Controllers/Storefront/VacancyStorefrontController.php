<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Models\VacancyNotifyRequest;
use App\Services\PropertyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * The public, shareable VACANCY STOREFRONT — Layer 1 of the vacancy-resolution funnel.
 *
 * It is House Hunt SCOPED, not a rebuild: the same vacancy definition (a unit with no active
 * tenant) and the same apply flow (tenant.house-hunt.application.submit), wrapped in a
 * share/QR surface and given two lenses:
 *   - OWNER   (/vacancies/o/{token}) — every vacancy across one owner's properties.
 *   - PROPERTY (/vacancies/p/{id})   — just one building (what a QR scanner standing there wants).
 *
 * The URL is permanent and the page renders LIVE state, so an owner posts the QR once and it is
 * self-updating: vacancies show (real photos + terms); none → a "notify me" funnel that converts
 * the prospect to a free standalone-tenant account and/or a House Watch area alert.
 */
class VacancyStorefrontController extends Controller
{
    public function __construct(private PropertyService $propertyService)
    {
    }

    /** Owner-scope: all of one owner's vacancies, resolved by their permanent share token. */
    public function owner(string $token)
    {
        abort_unless(Schema::hasColumn('users', 'storefront_token'), 404);

        $owner = User::where('storefront_token', $token)
            ->where('role', USER_ROLE_OWNER)
            ->whereNull('deleted_at')
            ->first();

        abort_if(! $owner, 404);
        $preview = $this->previewOrHide((int) $owner->id);

        // A paused owner's vacancies stay on show and keep taking applications (they wait for the
        // owner's renewal) — the QR on the wall never goes dark (twin/placard sitting, 2026-12-05).
        $grouped = $this->propertyService->getVacantUnitsGroupedForOwner($owner->id, ! $preview);

        $groups = $grouped->map(fn ($units) => (object) [
            'property' => $units->first()->property,
            'units'    => $units,
        ])->values();

        // The same specifics as each property page, plus one shared contact card at the bottom.
        $page = app(\App\Services\PropertyPageService::class);
        $shared = $page->sharedContact(Property::where('owner_user_id', $owner->id)->get(), (int) $owner->id);
        $propertyInfo = $groups->mapWithKeys(fn ($g) => [$g->property->id => [
            'about'    => \Illuminate\Support\Str::limit(trim((string) $g->property->description), 220) ?: null,
            'features' => array_slice($page->features($g->property), 0, 6),
            'homes'    => \App\Models\PropertyUnit::where('property_id', $g->property->id)->count(),
            // Facts from the AVAILABLE units only (same rule as the property page).
            'beds'     => $this->bedRange($g->units),
            'rentFrom' => $this->rentFrom($g->units),
            // Only when there's no shared card: this property's own choice.
            'contact'  => $shared ? null : $page->contact($g->property),
        ]])->all();

        return view('storefront.show', [
            'ownerPreview'   => $preview,
            'scope'          => 'owner',
            'propertyInfo'   => $propertyInfo,
            'sharedContact'  => $shared,
            'ownerName'      => $this->ownerName($owner),
            'propertyName'   => null,
            'location'       => null,
            'headline'       => __('Homes available to rent'),
            'subheadline'    => __('Live vacancies across every property — browse and apply online in minutes.'),
            'groups'         => $groups,
            'totalUnits'     => $groups->sum(fn ($g) => $g->units->count()),
            'notifyScope'    => [
                'scope_type'          => 'owner',
                'scope_owner_user_id' => $owner->id,
                'scope_property_id'   => null,
            ],
            'areaPrefill'    => [
                'area_city'  => null,
                'area_state' => null,
            ],
        ]);
    }

    /**
     * The printed QR's address (/p/{code}): count the scan, send them to the property page. One level
     * of indirection on purpose, so a plate on a wall can be re-pointed without reprinting. The owner
     * opening their own code, and obvious bots, aren't counted.
     */
    public function short(Request $request, string $code, \App\Services\PropertyPageService $page)
    {
        abort_unless(Schema::hasColumn('properties', 'public_code'), 404);
        $property = Property::where('public_code', strtoupper($code))->first();
        abort_if(! $property, 404);
        $this->previewOrHide((int) $property->owner_user_id);

        $isOwner = auth()->check() && (int) auth()->id() === (int) $property->owner_user_id;
        $isBot = (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit/i', (string) $request->userAgent());
        if (! $isOwner && ! $isBot) {
            $page->recordScan((int) $property->id);
        }

        // 302: never cached as permanent, so re-pointing takes effect at once.
        return redirect()->route('storefront.property', $property->id, 302);
    }

    /** Property-scope: one building. Does NOT 404 on no vacancies — the QR must stay live. */
    public function property($propertyId)
    {
        $property = Property::with(['propertyDetail', 'fileAttachThumbnail'])->find($propertyId);

        abort_if(! $property, 404);
        $preview = $this->previewOrHide((int) $property->owner_user_id);

        $units = $this->propertyService->getVacantUnitsForProperty($property->id, ! $preview);

        $groups = collect();
        if ($units->isNotEmpty()) {
            $groups->push((object) [
                'property' => $property,
                'units'    => $units,
            ]);
        }

        $owner    = User::find($property->owner_user_id);
        $location = $this->propertyLocation($property);

        return view('storefront.show', [
            'ownerPreview'   => $preview,
            'scope'          => 'property',
            'ownerName'      => $owner ? $this->ownerName($owner) : __('the owner'),
            'propertyName'   => $property->name,
            'location'       => $location,
            // The property's digital twin: the building is the headline, vacancies are one section.
            'headline'       => $property->name,
            'subheadline'    => __('See what\'s available, what\'s around and how to apply.'),
            'twin'           => $this->twin($property, $units),
            'groups'         => $groups,
            'totalUnits'     => $units->count(),
            'notifyScope'    => [
                'scope_type'          => 'property',
                'scope_owner_user_id' => $property->owner_user_id,
                'scope_property_id'   => $property->id,
            ],
            'areaPrefill'    => [
                'area_city'  => optional($property->propertyDetail)->city_id,
                'area_state' => optional($property->propertyDetail)->state_id,
            ],
        ]);
    }

    /**
     * Capture a "notify me" prospect (empty state) or a House Watch area alert. A normal form POST
     * (works without JS) → redirect back to the storefront with a flash that offers the free-tenant
     * signup, prefilled with their email. Degrades to a plain thank-you if the table isn't migrated.
     */
    public function notify(Request $request)
    {
        $validated = $request->validate([
            'name'                => 'nullable|string|max:120',
            'email'               => 'nullable|email|max:150|required_without:contact_number',
            'contact_number'      => 'nullable|string|max:30|required_without:email',
            'area_city'           => 'nullable|string|max:120',
            'area_state'          => 'nullable|string|max:120',
            'scope_type'          => 'nullable|in:owner,property,general',
            'scope_owner_user_id' => 'nullable|integer',
            'scope_property_id'   => 'nullable|integer',
            'return_url'          => 'nullable|string|max:255',
        ], [
            'email.required_without'          => __('Please give us an email or a phone number so we can reach you.'),
            'contact_number.required_without' => __('Please give us an email or a phone number so we can reach you.'),
        ]);

        // Never trust the posted scope ids: the owner of a property capture comes from the property
        // itself, and an owner capture must name a real owner. Otherwise it's a plain area watch.
        $scopeType = $validated['scope_type'] ?? 'general';
        $scopeOwnerId = null;
        $scopePropertyId = null;
        if (! empty($validated['scope_property_id'])
            && ($scopedProperty = Property::find($validated['scope_property_id']))) {
            $scopeType = 'property';
            $scopePropertyId = $scopedProperty->id;
            $scopeOwnerId = $scopedProperty->owner_user_id;
        } elseif ($scopeType === 'owner' && ! empty($validated['scope_owner_user_id'])
            && User::where('id', $validated['scope_owner_user_id'])->where('role', USER_ROLE_OWNER)->exists()) {
            $scopeOwnerId = (int) $validated['scope_owner_user_id'];
        } else {
            $scopeType = 'general';
        }

        if (Schema::hasTable('vacancy_notify_requests')) {
            VacancyNotifyRequest::create([
                'name'                => $validated['name'] ?? null,
                'email'               => $validated['email'] ?? null,
                'contact_number'      => $validated['contact_number'] ?? null,
                'scope_type'          => $scopeType,
                'scope_owner_user_id' => $scopeOwnerId,
                'scope_property_id'   => $scopePropertyId,
                'area_city'           => $validated['area_city'] ?? null,
                'area_state'          => $validated['area_state'] ?? null,
            ]);
        }

        $back = $this->safeReturnUrl($validated['return_url'] ?? null);

        return redirect($back)
            ->with('storefront_notified', true)
            ->with('notify_email', $validated['email'] ?? null);
    }

    /**
     * Public facts for the property's twin page (twin-page spec, 2026-12-05). PUBLIC-SAFE ONLY:
     * occupancy is an aggregate, rents/bedrooms come from AVAILABLE units alone, and nothing says who
     * lives where or who has paid. Shown on every plan and standing — the page never goes dark.
     */
    private function twin(Property $property, $units): array
    {
        $thumb = trim($property->thumbnail_image ?? '');
        $detail = $property->propertyDetail;

        $bedRange = $this->bedRange($units);

        $address = trim((string) optional($detail)->address);
        $directions = null;
        if ($address !== '') {
            $query = implode(', ', array_filter([$property->name, $address, optional($detail)->city_id]));
            $directions = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query);
        } elseif (preg_match('#^https?://#i', (string) optional($detail)->map_link)) {
            $directions = $detail->map_link;
        }

        $nearby = Schema::hasTable('information')
            ? \App\Models\Information::with('fileAttach')->where('property_id', $property->id)
                ->where('owner_user_id', $property->owner_user_id)->orderBy('id')->limit(30)->get()
            : collect();

        $features = app(\App\Services\PropertyPageService::class)->features($property);

        return [
            'stats'      => $this->stats($units, $bedRange, count($features), $nearby->count()),
            'photo'      => ($thumb !== '' && ! str_contains($thumb, 'no-image')) ? $thumb : null,
            'homes'      => \App\Models\PropertyUnit::where('property_id', $property->id)->count(),
            'available'  => $units->count(),
            'bedRange'   => $bedRange,
            'about'      => trim((string) $property->description) ?: null,
            'address'    => $address ?: null,
            'location'   => $this->propertyLocation($property),
            'directions' => $directions,
            'nearby'     => $nearby,
            'features'   => $features,
            'rules'      => app(\App\Services\PropertyPageService::class)->rules($property),
            'contact'    => app(\App\Services\PropertyPageService::class)->contact($property),
        ];
    }

    /**
     * The two extra figures beside "Homes" and "Available now". Each says one clear thing and none
     * can repeat: the first two facts we actually have, topped up from distinct stand-ins.
     *
     * @return list<array{value:string, label:string}>
     */
    /** "2-bed" or "1–3 bed" across the given (available) units; null when none has a bedroom count. */
    private function bedRange($units): ?string
    {
        // 0 = bedsitter (the unit form's own meaning); a missing value is skipped, never read as 0.
        $beds = $units->pluck('bedroom')->reject(fn ($b) => $b === null || $b === '')->map(fn ($b) => (int) $b);
        if ($beds->isEmpty()) {
            return null;
        }
        [$min, $max] = [$beds->min(), $beds->max()];
        if ($max === 0) {
            return __('Bedsitter');
        }
        if ($min === $max) {
            return __(':count-bed', ['count' => $min]);
        }

        return $min === 0
            ? __('Bedsitter–:max bed', ['max' => $max])
            : __(':min–:max bed', ['min' => $min, 'max' => $max]);
    }

    /** The lowest monthly rent among the given (available) units; null when none is priced. */
    private function rentFrom($units): ?float
    {
        return $units->pluck('general_rent')->map(fn ($r) => (float) $r)->filter(fn ($r) => $r > 0)->min();
    }

    private function stats($units, ?string $bedRange, int $features, int $nearby): array
    {
        $rent = $this->rentFrom($units);

        $facts = array_filter([
            $bedRange ? ['value' => $bedRange, 'label' => __('Homes open now')] : null,
            $rent ? ['value' => 'KES ' . number_format($rent), 'label' => __('Monthly rent from')] : null,
            $features ? ['value' => (string) $features, 'label' => trans_choice('Feature|Features', $features)] : null,
            $nearby ? ['value' => (string) $nearby, 'label' => trans_choice('Place nearby|Places nearby', $nearby)] : null,
            $units->isNotEmpty()
                ? ['value' => '24/7', 'label' => __('Apply online')]
                : ['value' => __('Alerts'), 'label' => __('When a home opens')],
            ['value' => __('Live'), 'label' => __('Always up to date')],
        ]);

        return array_slice(array_values($facts), 0, 2);
    }

    private function ownerName(User $owner): string
    {
        $name = trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? ''));
        return $name !== '' ? $name : __('the owner');
    }

    private function propertyLocation(Property $property): ?string
    {
        $detail = $property->propertyDetail;
        if (! $detail) {
            return null;
        }
        $parts = array_filter([
            $detail->city_id ? ucfirst(strtolower($detail->city_id)) : null,
            $detail->state_id ? ucfirst(strtolower($detail->state_id)) : null,
        ]);
        return $parts ? implode(', ', $parts) : null;
    }

    /** Only ever redirect back to one of our own storefront pages (no open redirect). */
    private function safeReturnUrl(?string $url): string
    {
        if ($url) {
            $path = parse_url($url, PHP_URL_PATH) ?: '';
            if (str_starts_with($path, '/vacancies/')) {
                return $path;
            }
        }
        return route('house.hunt');
    }

    /**
     * A website sign-up still waiting for its check (OwnerPublicCheck): their pages don't exist for the
     * public yet (404, like any page that isn't there). The owner themselves still sees their own page,
     * marked as a private preview. Returns true for that preview, false for a normal public view.
     */
    private function previewOrHide(int $ownerUserId): bool
    {
        if (app(\App\Services\OwnerPublicCheck::class)->isPublic($ownerUserId)) {
            return false;
        }
        abort_unless(auth()->check() && (int) auth()->id() === $ownerUserId, 404);

        return true;
    }
}
