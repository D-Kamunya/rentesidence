<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Services\PropertyPageService;
use App\Services\PropertyService;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * The owner's Vacancy Storefront SHARE HUB: their permanent, self-updating share link + QR for
 * "what vacancies do you have?" (owner-level), plus a per-property link + QR to post on each
 * building. Mirrors the OnboardingCardController QR pattern (SVG — no imagick/gd needed).
 *
 * It also surfaces the photo-upload nudge: vacant units with no photos won't sell, so each is
 * flagged with a one-tap jump to the property to add real pictures.
 */
class VacancyShareController extends Controller
{
    public function __construct(private PropertyService $propertyService)
    {
    }

    public function index()
    {
        $owner = auth()->user();
        $token = $owner->ensureStorefrontToken();

        // Live vacant units across the owner's properties, grouped by property. The owner's own view:
        // a website sign-up still waiting for its check sees their homes here, with a note that the
        // public doesn't yet (OwnerPublicCheck).
        $vacantByProperty = $this->propertyService->getVacantUnitsGroupedForOwner($owner->id, false);

        $properties = Property::where('owner_user_id', $owner->id)
            ->with(['propertyDetail', 'fileAttachThumbnail'])
            ->orderBy('id')
            ->get();

        $hiddenByProperty = PropertyUnit::whereHas('property', fn ($q) => $q->where('owner_user_id', $owner->id))
            ->whereDoesntHave('activeTenant')
            ->where('listing_hidden_until', '>', now())
            ->orderBy('id')->get()->groupBy('property_id');

        $page = app(PropertyPageService::class);
        $scans = $page->scansThisMonth($properties->pluck('id')->all());
        $strength = $page->strength($properties);

        $cards = $properties->map(function (Property $property) use ($vacantByProperty, $hiddenByProperty, $page, $scans, $strength) {
            $vacant        = $vacantByProperty->get($property->id) ?? collect();
            // Vacant units the owner hid ("taken") — still vacant in the books, off every listing.
            $hidden        = $hiddenByProperty->get($property->id) ?? collect();
            $missingPhotos = $vacant->filter(fn ($u) => $u->images->isEmpty());

            // Two photo levels: the BUILDING photo (property thumbnail) vs each UNIT's interior photos.
            $buildingPhoto = $property->thumbnail_image ?? '';
            $hasBuilding   = $buildingPhoto !== '' && ! str_contains($buildingPhoto, 'no-image');

            $url = route('storefront.property', $property->id);

            return (object) [
                'property'            => $property,
                'vacant_count'        => $vacant->count(),
                'listed_units'        => $vacant,
                'hidden_units'        => $hidden,
                'missing_photos'      => $missingPhotos->count(),
                'has_building_photo'  => $hasBuilding,
                'url'                 => $url,
                // The QR (like the poster) carries the short code, so its scans are counted; Copy and
                // Preview keep the direct link.
                'qr'                  => $this->qr($page->shortUrl($property)),
                'scans'               => $scans[$property->id] ?? 0,
                'strength'            => $strength[$property->id],
            ];
        });

        $ownerUrl = $token ? route('storefront.owner', $token) : null;

        return view('owner.storefront.share', [
            'ownerUrl'          => $ownerUrl,
            'ownerQr'           => $ownerUrl ? $this->qr($ownerUrl) : null,
            'tokenMissing'      => $token === null,
            'cards'             => $cards,
            'totalVacant'       => $vacantByProperty->sum(fn ($u) => $u->count()),
            'totalMissingPhoto' => $cards->sum('missing_photos'),
            // Buildings (with a live vacancy) that still have no exterior/building photo.
            'totalMissingBuilding' => $cards->filter(fn ($c) => $c->vacant_count > 0 && ! $c->has_building_photo)->count(),
            'appName'           => getOption('app_name') ?: 'Centresidence',
            'awaitingCheck'     => ! app(\App\Services\OwnerPublicCheck::class)->isPublic((int) $owner->id),
        ]);
    }

    /**
     * A printable A-frame poster carrying a big QR — the owner prints it and posts it on the
     * property wall / at the gate. No property id = the whole-portfolio link; with one = that
     * building's storefront. The QR is permanent, so it's print-once-post-forever.
     */
    public function poster($propertyId = null)
    {
        $owner = auth()->user();

        if ($propertyId) {
            $property = Property::where('owner_user_id', $owner->id)->findOrFail($propertyId);
            $url      = app(PropertyPageService::class)->shortUrl($property);
            $title    = $property->name;
            $subtitle = __('Scan to see :property: homes available and how to apply', ['property' => $property->name]);
        } else {
            $token = $owner->ensureStorefrontToken();
            abort_if($token === null, 404);
            $property = null;
            $name     = trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? ''));
            $url      = route('storefront.owner', $token);
            $title    = $name !== '' ? $name : (getOption('app_name') ?: 'Centresidence');
            $subtitle = __('Scan to see our available homes');
        }

        $qr = \App\Support\BrandedQr::svg($url, 520); // H: the CS mark sits over the centre

        // Before it goes on a wall: say what the page behind the code still needs (never blocks printing).
        $page = app(PropertyPageService::class);
        $thin = $property
            ? collect([$page->strength([$property])[$property->id]])->reject(fn ($s) => $s['strong'])->first()
            : null;
        $thinCount = $property ? 0 : $page->thinPages((int) $owner->id)->count();

        return view('owner.storefront.poster', [
            'thin'      => $thin,
            'thinCount' => $thinCount,
            'qrSvg'    => $qr,
            'url'      => $url,
            'title'    => $title,
            'subtitle' => $subtitle,
            'property' => $property,
            'appName'  => getOption('app_name') ?: 'Centresidence',
        ]);
    }

    /**
     * "Taken? Hide" (action=hide) keeps one vacant unit off every public listing for
     * PropertyUnit::LISTING_HIDE_DAYS days, after which it relists by itself; "Show again"
     * (action=show) lists it now. Only the unit's own owner can do this (IDOR guard).
     */
    public function unitListing(\Illuminate\Http\Request $request, int $unit)
    {
        $request->validate(['action' => 'required|in:hide,show']);

        $row = PropertyUnit::whereKey($unit)
            ->whereHas('property', fn ($q) => $q->where('owner_user_id', auth()->id()))
            ->first();
        abort_if(! $row, 404);

        $hide = $request->input('action') === 'hide';
        // A plain UPDATE: no model save, so the unit's saving hooks (deposit policy) don't re-run.
        PropertyUnit::whereKey($row->id)->update([
            'listing_hidden_until' => $hide ? now()->addDays(PropertyUnit::LISTING_HIDE_DAYS) : null,
        ]);

        return redirect()->route('owner.vacancy.share')->with('success', $hide
            ? __(':unit is hidden from your listings until :date. Show it again any time.', ['unit' => $row->unit_name, 'date' => now()->addDays(PropertyUnit::LISTING_HIDE_DAYS)->format('j M')])
            : __(':unit is back on your listings.', ['unit' => $row->unit_name]));
    }

    /** The owner's editor for what their property's public page says. */
    public function pageEdit(int $property, PropertyPageService $page)
    {
        $row = Property::where('owner_user_id', auth()->id())->findOrFail($property);

        return view('owner.storefront.page-edit', [
            'property'  => $row,
            'options'   => $page->featureOptions(),
            'selected'  => (array) json_decode((string) $row->features, true),
            'caretaker' => $page->caretaker($row),
            'ownerPhone' => trim((string) auth()->user()->contact_number),
            'ownerWhatsapp' => (bool) $page->whatsappNumber(auth()->user()->contact_number),
            'caretakerWhatsapp' => (bool) $page->whatsappNumber($page->caretaker($row)?->contact_number),
            'url'       => route('storefront.property', $row->id),
        ]);
    }

    public function pageUpdate(\Illuminate\Http\Request $request, int $property, PropertyPageService $page)
    {
        $row = Property::where('owner_user_id', auth()->id())->findOrFail($property);
        $data = $request->validate([
            'description'    => 'nullable|string|max:1500',
            'features'       => 'nullable|array',
            'features.*'     => 'string|in:' . implode(',', array_keys($page->featureOptions())),
            'features_other' => 'nullable|string|max:300',
            'house_rules'    => 'nullable|string|max:2000',
            'public_contact' => 'required|in:' . implode(',', PropertyPageService::CONTACTS),
        ]);
        $page->save($row, $data);

        return redirect()->route('owner.vacancy.page.edit', $row->id)->with('success', __('Your property page is updated.'));
    }

    private function qr(string $url): string
    {
        return \App\Support\BrandedQr::svg($url, 220);
    }
}
