<?php

namespace App\Services;

use App\Models\Information;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a property's public page shows about features, rules and who to contact. */
class PropertyPageService
{
    public const CONTACT_OWNER = 'owner';
    public const CONTACT_CARETAKER = 'caretaker';
    public const CONTACT_NONE = 'none';
    public const CONTACTS = [self::CONTACT_OWNER, self::CONTACT_CARETAKER, self::CONTACT_NONE];

    /** No 0/O/1/I/L: a code may be read out loud or typed from a plate. */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /**
     * The URL a printed QR carries: /p/{code}. Minted on first use and then permanent. Falls back to
     * the long page URL if the column isn't migrated yet.
     */
    public function shortUrl(Property $property): string
    {
        $code = $this->code($property);
        return $code ? route('storefront.short', $code) : route('storefront.property', $property->id);
    }

    public function code(Property $property): ?string
    {
        if (! Schema::hasColumn('properties', 'public_code')) {
            return null;
        }
        if (! empty($property->public_code)) {
            return $property->public_code;
        }
        for ($try = 0; $try < 5; $try++) {
            $code = '';
            for ($i = 0; $i < 7; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            if (! Property::withTrashed()->where('public_code', $code)->exists()) {
                // Only fills an empty slot, so two requests can't replace a code already printed.
                Property::whereKey($property->id)->whereNull('public_code')->update(['public_code' => $code]);
                $property->public_code = Property::whereKey($property->id)->value('public_code');
                return $property->public_code;
            }
        }
        return null;
    }

    /** One more scan today. Counts only: nothing about the person is stored. */
    public function recordScan(int $propertyId): void
    {
        try {
            if (! Schema::hasTable('property_page_scans')) {
                return;
            }
            $day = now()->toDateString();
            DB::table('property_page_scans')->insertOrIgnore(
                ['property_id' => $propertyId, 'day' => $day, 'scans' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('property_page_scans')->where('property_id', $propertyId)->where('day', $day)
                ->increment('scans', 1, ['updated_at' => now()]);
        } catch (\Throwable $e) {
            report($e); // counting never breaks the page someone just scanned
        }
    }

    /** @return array<int,int> property id => scans since the 1st of this month */
    public function scansThisMonth(array $propertyIds): array
    {
        if (! $propertyIds || ! Schema::hasTable('property_page_scans')) {
            return [];
        }
        return DB::table('property_page_scans')->whereIn('property_id', $propertyIds)
            ->where('day', '>=', now()->startOfMonth()->toDateString())
            ->groupBy('property_id')->selectRaw('property_id, SUM(scans) as n')
            ->pluck('n', 'property_id')->map(fn ($n) => (int) $n)->all();
    }

    /** Below this a page counts as thin: the owner is prompted (dashboard, after saving, before printing). */
    public const STRONG = 70;
    private const ABOUT_MIN = 40;
    private const NEARBY_TARGET = 3;

    /**
     * "Page strength" per property: what the public page still needs, each item linking to where it's
     * fixed. Weights add up to 100. Queries are batched so a large portfolio stays cheap.
     *
     * @return array<int, array{percent:int, strong:bool, missing:list<array{label:string, url:string}>}>
     */
    public function strength($properties): array
    {
        $properties = collect($properties);
        $ids = $properties->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $units = PropertyUnit::whereIn('property_id', $ids)->with(['images', 'activeTenant'])->get()->groupBy('property_id');
        $nearby = Schema::hasTable('information')
            ? Information::whereIn('property_id', $ids)
                ->whereIn('owner_user_id', $properties->pluck('owner_user_id')->unique()->all())->groupBy('property_id')->selectRaw('property_id, COUNT(*) as n')->pluck('n', 'property_id')
            : collect();

        $out = [];
        foreach ($properties as $p) {
            $mine = $units->get($p->id) ?? collect();
            $vacant = $mine->reject(fn ($u) => $u->activeTenant);
            $unitPhotos = $mine->contains(fn ($u) => $u->images->isNotEmpty())
                && ! $vacant->contains(fn ($u) => $u->images->isEmpty());
            $thumb = trim((string) $p->thumbnail_image);
            $n = (int) ($nearby[$p->id] ?? 0);
            $choice = $p->public_contact ?: self::CONTACT_OWNER;
            // Hiding contacts is a deliberate, complete choice; otherwise the number must work.
            $contactOk = $choice === self::CONTACT_NONE || ! empty($this->contact($p)['whatsapp']);

            $edit = route('owner.vacancy.page.edit', $p->id);
            $photos = route('owner.property.photos', $p->id);
            $items = [
                [20, $thumb !== '' && ! str_contains($thumb, 'no-image'), __('Add a building photo'), $photos],
                [15, $unitPhotos, __('Photograph your vacant units'), $photos],
                [15, mb_strlen(trim((string) $p->description)) >= self::ABOUT_MIN, __('Describe the property'), $edit],
                [15, count($this->features($p)) >= 3, __('Tick at least 3 features'), $edit],
                [10, count($this->rules($p)) >= 1, __('Add house rules'), $edit],
                [15, $n >= self::NEARBY_TARGET, __('Add nearby places (:n of :target)', ['n' => min($n, self::NEARBY_TARGET), 'target' => self::NEARBY_TARGET]), route('owner.information.index')],
                [10, $contactOk, __('Fix who people can contact'), $edit],
            ];

            // Biggest gaps first (stable for equal weights).
            usort($items, fn ($a, $b) => $b[0] <=> $a[0]);

            $percent = 0;
            $missing = [];
            foreach ($items as [$weight, $done, $label, $url]) {
                if ($done) {
                    $percent += $weight;
                } else {
                    $missing[] = ['label' => $label, 'url' => $url];
                }
            }
            $out[$p->id] = ['percent' => $percent, 'strong' => $percent >= self::STRONG, 'missing' => $missing];
        }

        return $out;
    }

    /** The owner's live properties whose page is still thin, weakest first. */
    public function thinPages(int $ownerId): \Illuminate\Support\Collection
    {
        // "Published" = it has units and isn't deactivated. (The draft status isn't reliable: finished
        // properties that are live on the public pages can still carry it.)
        $properties = Property::with('fileAttachThumbnail')->where('owner_user_id', $ownerId)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', PROPERTY_STATUS_DEACTIVATE))
            ->whereHas('propertyUnits')
            ->get();
        $strength = $this->strength($properties);

        return $properties
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name] + $strength[$p->id])
            ->reject(fn ($row) => $row['strong'])
            ->sortBy('percent')
            ->values();
    }

    /** The fixed checklist. Keys are stored; labels can be reworded freely. */
    public function featureOptions(): array
    {
        return [
            'water_247'      => __('24/7 water'),
            'borehole'       => __('Borehole'),
            'backup_power'   => __('Backup power'),
            'prepaid_tokens' => __('Prepaid electricity tokens'),
            'parking'        => __('Parking'),
            'cctv'           => __('CCTV'),
            'gated'          => __('Gated compound'),
            'guard'          => __('Security guard'),
            'lift'           => __('Lift'),
            'wifi_ready'     => __('Wi-Fi ready'),
            'garbage'        => __('Garbage collection'),
            'balcony'        => __('Balconies'),
        ];
    }

    /** @return list<string> labels: ticked checklist items, then the owner's "other" entries */
    public function features(Property $property): array
    {
        $options = $this->featureOptions();
        $ticked = array_values(array_filter(array_map(
            fn ($k) => $options[$k] ?? null,
            (array) json_decode((string) $property->features, true)
        )));
        $other = array_values(array_filter(array_map('trim', explode(',', (string) $property->features_other))));

        return array_merge($ticked, $other);
    }

    /** Icon key for a feature label (checklist items have their own icon; "other" gets a tick). */
    public function featureKey(string $label): string
    {
        $key = array_search($label, $this->featureOptions(), true);
        return $key === false ? 'other' : $key;
    }

    /** Rough category of a nearby place, used for its picture when the owner added no photo. */
    public function nearbyKind(string $name): string
    {
        foreach ([
            'health'    => 'hospital|clinic|pharmac|chemist|medical|health|dispensary',
            'safety'    => 'police|fire|security',
            'school'    => 'school|college|university|academy|kindergarten|nursery',
            'shopping'  => 'market|shop|mall|super|store|kiosk|bank|atm',
            'transport' => 'bus|stage|station|matatu|road|highway|airport|railway|taxi',
            'worship'   => 'church|mosque|temple|chapel|cathedral',
        ] as $kind => $words) {
            if (preg_match('/(' . $words . ')/i', $name)) {
                return $kind;
            }
        }
        return 'place';
    }

    /**
     * The one contact card for the all-properties page. Shown ONLY when every one of the owner's
     * properties publishes the owner's own number: if they hid it (or chose a caretaker) anywhere,
     * the shared card stays off and each property shows its own choice instead.
     */
    public function sharedContact($properties, int $ownerId): ?array
    {
        if ($properties->isEmpty() || $properties->contains(fn ($p) => ($p->public_contact ?: self::CONTACT_OWNER) !== self::CONTACT_OWNER)) {
            return null;
        }
        return $this->card(User::find($ownerId), __('Landlord'), __('your homes'));
    }

    /** @return list<string> one rule per line */
    public function rules(Property $property): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $property->house_rules))));
    }

    /** The assigned caretaker, only if they have a phone to show. */
    public function caretaker(Property $property): ?User
    {
        $user = $property->maintainer_id ? User::find($property->maintainer_id) : null;
        return $user && trim((string) $user->contact_number) !== '' ? $user : null;
    }

    /**
     * Who the public page offers to call, or null. The owner's choice is honoured exactly — also while
     * paused. A "caretaker" choice with no reachable caretaker shows nobody (never silently the owner:
     * they chose not to publish their own number).
     *
     * @return array{label:string, name:string, phone:string, tel:string, whatsapp:string}|null
     */
    public function contact(Property $property): ?array
    {
        $choice = $property->public_contact ?: self::CONTACT_OWNER;
        $user = match ($choice) {
            self::CONTACT_OWNER     => User::find($property->owner_user_id),
            self::CONTACT_CARETAKER => $this->caretaker($property),
            default                 => null,
        };
        return $this->card($user, $choice === self::CONTACT_CARETAKER ? __('Caretaker') : __('Landlord'), (string) $property->name);
    }

    /** @return array{label:string, name:string, phone:string, tel:string, whatsapp:string}|null */
    private function card(?User $user, string $label, string $subject): ?array
    {
        $phone = trim((string) $user?->contact_number);
        if ($phone === '') {
            return null;
        }
        $wa = $this->whatsappNumber($phone);

        return [
            'label'    => $label,
            'name'     => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
            'phone'    => $phone,
            'tel'      => preg_replace('/[^0-9+]/', '', $phone),
            // No WhatsApp button for a number WhatsApp couldn't open; Call still shows.
            'whatsapp' => $wa ? 'https://wa.me/' . $wa . '?text=' . rawurlencode(__('Hello, I saw :property and I\'d like to ask about it.', ['property' => $subject])) : null,
        ];
    }

    /**
     * The number in wa.me form, or null when it isn't a usable mobile number. Accepts Kenyan mobiles
     * (07…/01…, 254…, +254…) and any other international number written with a leading "+".
     * (Kenya default — see the international-scope list.)
     */
    public function whatsappNumber(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if (! preg_match('/^\+?[\d\s\-().]+$/', $phone)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $phone);
        if (preg_match('/^(?:0|254)?([17]\d{8})$/', $digits, $m)) {
            return '254' . $m[1];
        }
        if (str_starts_with($phone, '+') && ! str_starts_with($digits, '254') && preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            return $digits;
        }
        return null;
    }

    public function save(Property $property, array $data): void
    {
        $keys = array_values(array_intersect(array_keys($this->featureOptions()), (array) ($data['features'] ?? [])));
        // A plain UPDATE: only page fields, no model hooks.
        Property::whereKey($property->id)->update([
            'description'    => $data['description'] ?? null,
            'features'       => $keys ? json_encode($keys) : null,
            'features_other' => $data['features_other'] ?? null,
            'house_rules'    => $data['house_rules'] ?? null,
            'public_contact' => $data['public_contact'],
        ]);
    }
}
