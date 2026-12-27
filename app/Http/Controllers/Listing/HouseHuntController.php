<?php
namespace App\Http\Controllers\Listing;

use App\Http\Controllers\Controller;
use App\Services\PropertyService;
use App\Services\Listing\ListingService;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\PropertyDetail;
use App\Models\HouseHuntApplication;
use App\Http\Requests\HouseApplicationRequest;
use App\Models\User;
use App\Mail\Concerns\SendsCsMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Traits\ResponseTrait;
use Exception;

class HouseHuntController extends Controller
{
    use ResponseTrait;
    use SendsCsMail;

    public function index(Request $request)
    {
        // ── 1. Build listings collection ──────────────────────────────────────

        $rentals = app(PropertyService::class)->getEmptyUnitsGroupedByProperty();
        $sales   = app(ListingService::class)->getAllActive($request);

        $listings = collect();

        // Properties with instant booking on — one lookup for the whole page (shown as a chip).
        // ($rentals is a paginator — collect() of it would give its JSON parts, so take its items.)
        $rentalItems = method_exists($rentals, 'items') ? $rentals->items() : $rentals;
        $instantIds = \App\Models\Property::whereIn('id', collect($rentalItems)->pluck('property_id')->filter()->all() ?: [0])
            ->where('instant_book', true)
            ->whereNotIn('owner_user_id', \App\Services\OwnerStandingService::pausedOwnerIdsQuery())
            ->pluck('id')->flip();

        foreach ($rentals as $property) {
            // Rent range is already available from the grouped query via
            // getEmptyUnitsGroupedByProperty — no second per-property query needed.
            // We store the raw min/max so we can format here without extra DB hits.
            $minRent = (float) ($property->min_rent ?? 0);
            $maxRent = (float) ($property->max_rent ?? 0);

            $rentRange = null;
            if ($minRent > 0 || $maxRent > 0) {
                $rentRange = $minRent == $maxRent
                    ? currencyPrice($minRent) . ' / month'
                    : currencyPrice($minRent) . ' – ' . currencyPrice($maxRent) . ' / month';
            }

            $listings->push((object) [
                'id'      => $property->property_id,
                'name'    => $property->property_name,
                'address' => $property->city . ', ' . $property->state,
                'city'    => ucfirst(strtolower($property->city)),
                'state'   => ucfirst(strtolower($property->state)),
                'country' => $property->country,
                'image'   => $property->thumbnail_url ?? asset('assets/images/property.png'),
                'price'   => $rentRange,
                'units'   => $property->empty_units_count,
                'agent'   => $property->owner_first_name . ' ' . $property->owner_last_name,
                'slug'    => $property->property_id,
                'type'    => 'rental',
                'instant' => $instantIds->has($property->property_id),
            ]);
        }

        foreach ($sales as $sale) {
            $listings->push((object) [
                'id'      => $sale->id,
                'name'    => $sale->name,
                'address' => $sale->address,
                'city'    => ucfirst(strtolower($sale->city)),
                'state'   => ucfirst(strtolower($sale->state)),
                'country' => $sale->country,
                'image'   => assetUrl($sale->folder_name . '/' . $sale->file_name),
                'price'   => (float) $sale->price,
                'units'   => null,
                'agent'   => $sale->owner->name ?? '',
                'slug'    => $sale->slug,
                'type'    => 'sale',
            ]);
        }

        // ── 2. Filter in-memory (only the final $listings collection) ─────────
        if ($request->filled('type'))  $listings = $listings->where('type', $request->type);
        if ($request->filled('city'))  $listings = $listings->where('city',  ucfirst(strtolower($request->city)));
        if ($request->filled('state')) $listings = $listings->where('state', ucfirst(strtolower($request->state)));

        if ($request->input('type') === 'sale' && ($request->filled('min_price') || $request->filled('max_price'))) {
            $min = (float) $request->input('min_price', 0);
            $max = $request->filled('max_price') ? (float) $request->input('max_price') : INF;
            $listings = $listings->filter(fn($item) => (float) $item->price >= $min && (float) $item->price <= $max);
        }

        // ── 3. Dropdown options ────────────────────────────────────────────────
        $base   = $request->filled('type') ? $listings->where('type', $request->type) : $listings;
        $states = $base->pluck('state')->filter()->unique()->values();
        $cities = $base->pluck('city')->filter()->unique()->values();

        // ── 4. Paginate the in-memory collection ───────────────────────────────
        $perPage     = 12;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $pageItems   = $listings->values()->slice(($currentPage - 1) * $perPage, $perPage);

        $listings = new LengthAwarePaginator(
            $pageItems,
            $listings->count(),   // total before slicing
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('listing.frontend.house-hunt.househunt', compact('listings', 'states', 'cities'));
    }

    // ── Dropdown AJAX endpoints ────────────────────────────────────────────────
    // These now hit the DB directly instead of rebuilding the full listings collection.

    public function getFiltersByType(Request $request)
    {
        $type = $request->input('type');

        // Rentals: query property_details joined to properties with vacant units
        $rentalStates = DB::table('property_details')
            ->join('properties', 'property_details.property_id', '=', 'properties.id')
            ->join('property_units', 'properties.id', '=', 'property_units.property_id')
            ->leftJoin('tenants', fn($j) =>
                $j->on('property_units.id', '=', 'tenants.unit_id')
                  ->where('tenants.status', DB::raw(TENANT_STATUS_ACTIVE))
            )
            ->whereNull('tenants.id')
            ->where(fn ($q) => PropertyUnit::whereListable($q))
            ->whereNotNull('property_details.state_id')
            ->distinct()
            ->pluck('property_details.state_id')
            ->map(fn($s) => ucfirst(strtolower($s)))
            ->unique()
            ->values();

        $saleStates = DB::table('listings')
            ->where('status', 1)
            ->whereNotNull('state')
            ->distinct()
            ->pluck('state')
            ->map(fn($s) => ucfirst(strtolower($s)))
            ->unique()
            ->values();

        $states = match ($type) {
            'rental' => $rentalStates,
            'sale'   => $saleStates,
            default  => $rentalStates->merge($saleStates)->unique()->values(),
        };

        return response()->json(['states' => $states->values(), 'cities' => []]);
    }

    public function getCitiesByState(Request $request)
    {
        $state = $request->input('state');
        $type  = $request->input('type');

        $rentalCities = collect();
        $saleCities   = collect();

        if (!$type || $type === 'rental') {
            $rentalCities = DB::table('property_details')
                ->join('properties', 'property_details.property_id', '=', 'properties.id')
                ->join('property_units', 'properties.id', '=', 'property_units.property_id')
                ->leftJoin('tenants', fn($j) =>
                    $j->on('property_units.id', '=', 'tenants.unit_id')
                      ->where('tenants.status', DB::raw(TENANT_STATUS_ACTIVE))
                )
                ->whereNull('tenants.id')
                ->where(fn ($q) => PropertyUnit::whereListable($q))
                ->when($state, fn($q) =>
                    $q->whereRaw('LOWER(property_details.state_id) = ?', [strtolower($state)])
                )
                ->whereNotNull('property_details.city_id')
                ->distinct()
                ->pluck('property_details.city_id')
                ->map(fn($c) => ucfirst(strtolower($c)))
                ->unique()
                ->values();
        }

        if (!$type || $type === 'sale') {
            $saleCities = DB::table('listings')
                ->where('status', 1)
                ->when($state, fn($q) =>
                    $q->whereRaw('LOWER(state) = ?', [strtolower($state)])
                )
                ->whereNotNull('city')
                ->distinct()
                ->pluck('city')
                ->map(fn($c) => ucfirst(strtolower($c)))
                ->unique()
                ->values();
        }

        $cities = $rentalCities->merge($saleCities)->unique()->values();

        return response()->json($cities);
    }

    // ── View property ──────────────────────────────────────────────────────────

    public function viewProperty($propertyId)
    {
        // Eager-load images + property.owner so the blade never triggers N+1
        // (the unit card reads $unit->property?->owner?->profile_photo for the avatar).
        $units = PropertyUnit::query()
            ->with(['images', 'property.owner', 'holdingApplication'])
            ->where('property_id', $propertyId)
            ->whereDoesntHave('activeTenant')
            ->listable()
            ->orderBy('id')
            ->get();

        // A paused owner's homes stay on show and keep taking applications (they wait, locked, for
        // the owner's renewal) — the page never goes dark (twin/placard sitting, 2026-12-05).
        if ($units->isEmpty()) {
            abort(404, 'Property not found or has no vacant units.');
        }

        $property = app(PropertyService::class)->getPublicDetailsById($propertyId);

        return view('listing.frontend.house-hunt.view', compact('property', 'units'));
    }

    // ── Application store ─────────────────────────────────────────

    /** Listing pages a sign-in may return to (with the form reopened): never anywhere else (no open redirect). */
    public const APPLY_RETURN_PATH = '#^/(house-hunt/view/\d+|vacancies/o/[A-Za-z0-9]{20,64}|vacancies/p/\d+)$#';

    /**
     * "Already have a Centresidence account? Sign in to apply." Remembers the listing and unit, sends them to
     * sign in, and LoginController brings a tenant back with the form open and filled from their own account.
     */
    public function signInToApply(Request $request)
    {
        $from = (string) $request->query('from', '');
        $unit = (int) $request->query('unit', 0);
        $back = preg_match(self::APPLY_RETURN_PATH, $from)
            ? url($from) . ($unit > 0 ? '?apply=' . $unit : '')
            : url('/house-hunt');

        if (auth()->check()) {
            return redirect()->to($back);
        }
        session()->put('url.intended', $back);

        return redirect()->route('login');
    }

    public function applicationStore(HouseApplicationRequest $request)
    {
        // Signed in: the application carries the account's OWN name, email and phone (the account is the person's;
        // what was typed is not used). A field the account doesn't have yet keeps what was typed.
        if (auth()->check()) {
            $me = auth()->user();
            $request->merge(array_filter([
                'first_name'     => $me->first_name,
                'last_name'      => $me->last_name,
                'email'          => $me->email,
                'contact_number' => $me->contact_number,
            ], fn ($v) => trim((string) $v) !== ''));
        }
        DB::beginTransaction();
        try {
            $existing = HouseHuntApplication::where('property_unit_id', $request->property_unit_id)
                ->where(function ($q) use ($request) {
                    $q->where('email', $request->email);
                    if (auth()->check()) $q->orWhere('user_id', auth()->id());
                })
                ->where('status', HOUSE_HUNT_APPLICATION_PENDING)
                ->first();

            if ($existing) {
                return $this->error([], 'You have already applied for this unit.');
            }

            // A paused owner still receives applications: they wait (locked, identities hidden) until
            // the owner renews. Instant booking is skipped. The applicant is never told about billing.
            $unitOwnerId = (int) \App\Models\PropertyUnit::join('properties', 'properties.id', '=', 'property_units.property_id')
                ->where('property_units.id', $request->property_unit_id)->value('properties.owner_user_id');
            $ownerPaused = $unitOwnerId && app(\App\Services\OwnerStandingService::class)->isPaused($unitOwnerId);

            // A website sign-up still waiting for its check: their homes aren't public, so they can't
            // take applications either, however the request was made (OwnerPublicCheck).
            if ($unitOwnerId && ! app(\App\Services\OwnerPublicCheck::class)->isPublic($unitOwnerId)) {
                DB::rollBack();
                return $this->error([], __('This home is no longer available. Ask to be notified when homes open up here.'));
            }

            // The owner marked this unit taken (hidden from listings) — e.g. filled offline.
            if (\App\Models\PropertyUnit::whereKey($request->property_unit_id)->where('listing_hidden_until', '>', now())->exists()) {
                DB::rollBack();
                return $this->error([], __('This home is no longer available. Ask to be notified when homes open up here.'));
            }

            // Reserved: an approved applicant is signing for this unit — no new applications
            // until that hold lapses (then it relists on its own).
            if (HouseHuntApplication::where('property_unit_id', $request->property_unit_id)->holdingUnit()->exists()) {
                return $this->error([], __('This unit is reserved for an approved applicant. Ask to be notified if it becomes available again.'));
            }

            $application = HouseHuntApplication::create([
                'property_unit_id'     => $request->property_unit_id,
                'user_id'              => auth()->id() ?? null,
                'first_name'           => $request->first_name,
                'last_name'            => $request->last_name,
                'email'                => $request->email,
                'job'                  => $request->job,
                'age'                  => $request->age,
                'contact_number'       => $request->contact_number,
                'family_member'        => $request->family_member,
                'permanent_address'    => $request->permanent_address,
                'permanent_country_id' => $request->permanent_country_id,
                'permanent_state_id'   => $request->permanent_state_id,
                'permanent_city_id'    => $request->permanent_city_id,
                'permanent_zip_code'   => $request->permanent_zip_code,
                'preferred_move_in'    => $request->preferred_move_in ?: null,
                // Internal only (placard economics) — never shown to the owner per applicant.
                'source'               => in_array($request->input('source'), ['storefront', 'house_hunt'], true) ? $request->input('source') : null,
                'similar_homes_opt_in' => $request->boolean('similar_homes_opt_in'),
            ]);

            DB::commit();

            // Claim with consent: a guest whose email or phone belongs to an account is never linked to it
            // silently. Its holder gets a "Was this you?" link on the account's OWN email and phone; the
            // owner sees the application waiting for it. The applicant sees the same reply as anyone
            // (no hint that an account exists).
            if (auth()->guest() && $unitOwnerId) {
                try {
                    $claims  = app(\App\Services\AccountClaimService::class);
                    $matches = $claims->matchAccounts($application->email, $application->contact_number);
                    if ($matches->count() === 1 && ! $claims->notLinkableReason($matches->first(), $unitOwnerId)) {
                        $claims->requestForApplication($application, $matches->first(), $unitOwnerId);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Account confirmation request failed', ['application_id' => $application->id, 'error' => $e->getMessage()]);
                }
            }

            // Guests are offered a free account on the success screen (never created for them).
            $join = auth()->guest() ? ['join_url' => route('tenant.join', ['for' => 'moving', 'email' => $application->email])] : [];

            if ($ownerPaused) {
                $this->notifyOwnerOfApplication($application, null, true);
                return $this->success(['id' => $application->id] + $join, __(APPLICATION_SENT_SUCCESSFULLY));
            }

            // Instant book: on an instant-book property the application approves itself and drives
            // the same sign → pay → active pipeline. Anything off leaves it PENDING for the owner,
            // with the reason in their notification — never a lost applicant.
            $instant = app(\App\Services\InstantBookService::class)->attempt($application);

            if ($instant['booked']) {
                $this->notifyOwnerOfInstantBooking($application);
                return $this->success(['id' => $application->id] + $join, __('You are approved! Check your email and SMS: sign your tenancy agreement, then pay the move-in amount to secure the unit. It is reserved for you meanwhile.'));
            }

            // Tell the owner a tenant applied — otherwise the application sits unseen behind a nav
            // badge. In-app + email are free; never let a notification failure break the submit.
            $this->notifyOwnerOfApplication($application, $instant['reason']);

            return $this->success(['id' => $application->id] + $join, __(APPLICATION_SENT_SUCCESSFULLY));
        } catch (Exception $e) {
            DB::rollBack();
            return $this->error([], getErrorMessage($e, $e->getMessage()));
        }
    }

    /** Owner told an instant booking went through (in-app + email free; SMS from their credits). */
    private function notifyOwnerOfInstantBooking(HouseHuntApplication $application): void
    {
        try {
            $unit  = PropertyUnit::with('property')->find($application->property_unit_id);
            $owner = $unit && $unit->property ? User::find($unit->property->owner_user_id) : null;
            if (! $owner) {
                return;
            }
            $applicant = trim($application->first_name . ' ' . $application->last_name);
            $unitLabel = $unit->unit_name ?? ('Unit ' . $unit->id);
            $propName  = $unit->property->name ?? '';
            $url       = route('owner.tenant.applications.index');
            $body      = __(':applicant booked :unit at :property instantly. The agreement is out for signing; the tenancy activates when they pay the move-in invoice.', [
                'applicant' => $applicant, 'unit' => $unitLabel, 'property' => $propName,
            ]);

            $systemSenderId = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $owner->id);
            addNotification(__('Instant booking'), $body, $url, null, $owner->id, $systemSenderId);

            $this->sendCs([$owner->email], __('New instant booking for :unit', ['unit' => $unitLabel]), [
                'eyebrow' => __('Instant booking'),
                'title'   => __(':applicant booked :unit', ['applicant' => $applicant, 'unit' => $unitLabel]),
                'blocks'  => [
                    ['type' => 'text', 'html' => e($body)],
                    ['type' => 'text', 'html' => __('Contact: :email · :phone', ['email' => e($application->email), 'phone' => e($application->contact_number)])],
                    ['type' => 'button', 'label' => __('View the booking'), 'url' => $url],
                ],
                'footnote' => __('Nothing to do — you can still drop it from Tenants → Tenant Applications before it is paid.'),
            ]);

            app(\App\Services\TenantApplicationService::class)->smsOwner((int) $owner->id,
                __(':app: :applicant booked :unit at :property instantly (:phone). Activates once they sign and pay.', [
                    'app' => getOption('app_name') ?: 'Centresidence', 'applicant' => $applicant,
                    'unit' => $unitLabel, 'property' => $propName, 'phone' => $application->contact_number,
                ]));
        } catch (\Throwable $e) {
            Log::channel('sms-mail')->info('Instant-booking owner notify failed: ' . $e->getMessage());
        }
    }

    /**
     * Notify the property owner (in-app + email) that a new tenant application arrived. $instantReason
     * = why an instant-book property's application was left for them to review (null otherwise).
     */
    private function notifyOwnerOfApplication(HouseHuntApplication $application, ?string $instantReason = null, bool $locked = false): void
    {
        try {
            $unit = PropertyUnit::with('property')->find($application->property_unit_id);
            $owner = $unit && $unit->property ? User::find($unit->property->owner_user_id) : null;
            if (! $owner) {
                return;
            }
            if ($locked) {
                $this->notifyPausedOwnerOfApplication($owner, $unit);
                return;
            }

            $applicant = trim($application->first_name . ' ' . $application->last_name);
            $unitLabel = $unit->unit_name ?? ('Unit ' . $unit->id);
            $propName  = $unit->property->name ?? '';
            $url       = route('owner.tenant.applications.index');

            // In-app bell inner-joins on sender_id, so a null sender is never shown — use a system admin.
            $systemSenderId = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $owner->id);
            $why = $instantReason ? ' ' . __('Instant booking did not go through: :reason — please review it.', ['reason' => $instantReason]) : '';
            addNotification(
                __('New tenant application'),
                __(':applicant applied for :unit at :property.', ['applicant' => $applicant, 'unit' => $unitLabel, 'property' => $propName]) . $why,
                $url,
                null,
                $owner->id,
                $systemSenderId
            );

            $this->sendCs([$owner->email], __('A tenant applied for your vacancy'), [
                'eyebrow' => __('New application'),
                'title'   => __('A tenant applied for your vacancy'),
                'blocks'  => [
                    ['type' => 'text', 'html' => __(':applicant applied for <strong>:unit</strong> at <strong>:property</strong>.', ['applicant' => e($applicant), 'unit' => e($unitLabel), 'property' => e($propName)])],
                    ['type' => 'text', 'html' => __('Contact: :email · :phone', ['email' => e($application->email), 'phone' => e($application->contact_number)])],
                    ...($instantReason ? [['type' => 'text', 'html' => e(__('Instant booking did not go through: :reason — please review it.', ['reason' => $instantReason]))]] : []),
                    ['type' => 'button', 'label' => __('Review the application'), 'url' => $url],
                ],
                'footnote' => __('Review applicants in your dashboard under Tenants → Tenant Applications.'),
            ]);

            // SMS from the owner's own SMS credits (1 credit) — skipped free when they have none.
            app(\App\Services\TenantApplicationService::class)->smsOwner((int) $owner->id,
                __(':app: :applicant applied for :unit at :property (:phone). Review under Tenants → Tenant Applications.', [
                    'app' => getOption('app_name') ?: 'Centresidence', 'applicant' => $applicant,
                    'unit' => $unitLabel, 'property' => $propName, 'phone' => $application->contact_number,
                ]));
        } catch (\Throwable $e) {
            Log::channel('sms-mail')->info('House-hunt owner notify failed: ' . $e->getMessage());
        }
    }

    /**
     * A paused owner hears about EVERY applicant at once (so nobody waits in silence), but never who
     * they are: no name, email or phone in the bell, the email or the SMS. Renewing unlocks them.
     */
    private function notifyPausedOwnerOfApplication(User $owner, PropertyUnit $unit): void
    {
        $unitLabel = $unit->unit_name ?? ('Unit ' . $unit->id);
        $propName  = $unit->property->name ?? '';
        $renewUrl  = route('owner.subscription.index', ['current_plan' => 'no']);
        $title     = __('New applicant for :unit at :property', ['unit' => $unitLabel, 'property' => $propName]);
        $body      = __('Someone applied for :unit at :property. Your account is paused, so their details are kept safe for you: renew to see who they are and book them in one click.', ['unit' => $unitLabel, 'property' => $propName]);

        $systemSenderId = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $owner->id);
        addNotification($title, $body, $renewUrl, null, $owner->id, $systemSenderId);

        $this->sendCs([$owner->email], $title, [
            'eyebrow' => __('New application'),
            'title'   => $title,
            'blocks'  => [
                ['type' => 'text', 'html' => e($body)],
                ['type' => 'button', 'label' => __('Renew or switch plan'), 'url' => $renewUrl],
            ],
            'footnote' => __('Your homes stay on show while your account is paused, and applications wait for you.'),
        ]);

        app(\App\Services\TenantApplicationService::class)->smsOwner((int) $owner->id,
            __(':app: someone applied for :unit at :property. Renew to see who and book them.', [
                'app' => getOption('app_name') ?: 'Centresidence', 'unit' => $unitLabel, 'property' => $propName,
            ]));
    }
}
