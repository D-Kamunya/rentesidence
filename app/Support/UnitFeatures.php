<?php

namespace App\Support;

/**
 * A unit's amenities, condition and parking as tap choices (queue 2026-12-09 #2).
 *
 * Storage is unchanged and display-ready: property_units.amenities is a comma list of labels (the
 * storefront and House Hunt split it on commas), condition and parking are plain labels. So old
 * free-text values keep working: whatever matches a choice gets ticked, the rest stays as "Other".
 */
class UnitFeatures
{
    /** Unit-level amenities (property-wide ones like CCTV or a borehole live on the property page). */
    public static function amenityOptions(): array
    {
        return [
            'wifi'           => __('Wi-Fi'),
            'furnished'      => __('Furnished'),
            'ensuite'        => __('En-suite bedroom'),
            'hot_shower'     => __('Hot shower'),
            'wardrobes'      => __('Built-in wardrobes'),
            'fitted_kitchen' => __('Fitted kitchen'),
            'balcony'        => __('Balcony'),
            'tiled'          => __('Tiled floors'),
            'token_meter'    => __('Own electricity meter'),
            'water_meter'    => __('Own water meter'),
            'ac'             => __('Air conditioning'),
            'dsq'            => __('DSQ'),
            'garden'         => __('Private garden'),
            'pets'           => __('Pets allowed'),
        ];
    }

    /** Old free-text spellings that mean a checklist item (lower-case, punctuation-free). */
    private const ALIASES = [
        'wifi' => 'wifi', 'wi fi' => 'wifi', 'internet' => 'wifi',
        'ac' => 'ac', 'aircon' => 'ac', 'air con' => 'ac', 'air conditioner' => 'ac',
        'ensuite' => 'ensuite', 'en suite' => 'ensuite', 'master ensuite' => 'ensuite',
        'hot water' => 'hot_shower', 'water heater' => 'hot_shower', 'instant shower' => 'hot_shower',
        'wardrobe' => 'wardrobes', 'wardrobes' => 'wardrobes', 'closet' => 'wardrobes',
        'balconies' => 'balcony', 'tiles' => 'tiled', 'tiled floor' => 'tiled',
        'token meter' => 'token_meter', 'prepaid meter' => 'token_meter', 'kplc token' => 'token_meter', 'tokens' => 'token_meter',
        'servant quarter' => 'dsq', 'sq' => 'dsq', 'garden' => 'garden', 'yard' => 'garden', 'pet friendly' => 'pets',
    ];

    /** Values that mean "nothing" (seeded/demo data and owners typed these). */
    private const EMPTY = ['n/a', 'na', 'none', 'nil', '-', '--', 'no'];

    public static function conditionOptions(): array
    {
        return [__('New'), __('Newly renovated'), __('Good'), __('Fair'), __('Needs repair')];
    }

    public static function parkingOptions(): array
    {
        // Each reads on its own: the public pages show the value as-is.
        return [__('No parking'), __('Street parking'), __('Shared compound parking'), __('1 private parking slot'), __('2+ private parking slots')];
    }

    /**
     * An old free-text condition/parking value → one of the choices, or null when it says nothing
     * usable (test data like "OK" for parking). Exact matches win; otherwise a few plain-word rules.
     * Saving always goes through this, so only real choices are ever stored from now on.
     */
    public static function matchChoice(string $kind, ?string $value): ?string
    {
        $value = self::cleanChoice($value);
        if ($value === null) {
            return null;
        }
        $choices = $kind === 'parking' ? self::parkingOptions() : self::conditionOptions();
        foreach ($choices as $c) {
            if (mb_strtolower($c) === mb_strtolower($value)) {
                return $c;
            }
        }
        // Old labels before 2026-12-09 ("1 private slot") and plain-word spellings.
        $v = ' ' . self::norm($value) . ' ';
        $rules = $kind === 'parking'
            ? [
                '/ (street|road|roadside|outside) /'                => 1, // Street parking
                '/ (shared|compound|common|open) /'                 => 2,
                '/ ([2-9]|two|three|double|2\+?) /'                => 4,
                '/ (1|one|single|private|own|slot|garage|car|covered) /' => 3,
              ]
            : [
                '/ (renovated|renovation|refurbished|newly) /'      => 1,
                '/ (new|brand) /'                                   => 0,
                '/ (repair|repairs|bad|poor|broken|damaged|old) /'  => 4,
                '/ (fair|average|decent) /'                         => 3,
                '/ (good|great|excellent|clean|ok|okay|fine) /'     => 2,
              ];
        foreach ($rules as $re => $i) {
            if (preg_match($re, $v)) {
                return $choices[$i];
            }
        }

        return null;
    }

    /**
     * Split a stored amenities string into ticked keys + the leftover "other" text.
     *
     * @return array{keys: list<string>, other: string}
     */
    public static function split(?string $stored): array
    {
        $options = self::amenityOptions();
        $byLabel = [];
        foreach ($options as $key => $label) {
            $byLabel[self::norm($label)] = $key;
            $byLabel[self::norm($key)] = $key;
        }

        $keys = [];
        $other = [];
        foreach (explode(',', (string) $stored) as $part) {
            $part = trim($part);
            $n = self::norm($part);
            if ($n === '' || in_array(mb_strtolower($part), self::EMPTY, true)) {
                continue;
            }
            $key = $byLabel[$n] ?? self::ALIASES[$n] ?? null;
            if ($key) {
                $keys[$key] = true;
            } else {
                $other[] = $part;
            }
        }

        // Keep the checklist order, whatever order the text had.
        $keys = array_values(array_filter(array_keys($options), fn ($k) => isset($keys[$k])));

        return ['keys' => $keys, 'other' => implode(', ', array_unique($other))];
    }

    /** Ticked keys (unknown ones dropped) + "other" text → the stored comma list, or null if empty. */
    public static function compose($keys, ?string $other): ?string
    {
        $options = self::amenityOptions();
        $labels = [];
        foreach ((array) $keys as $key) {
            if (is_string($key) && isset($options[$key])) {
                $labels[$options[$key]] = true;
            }
        }
        foreach (explode(',', (string) $other) as $part) {
            $part = trim(strip_tags($part));
            if ($part !== '' && ! in_array(mb_strtolower($part), self::EMPTY, true)) {
                $labels[mb_substr($part, 0, 60)] = true;
            }
        }

        // Checklist order first, then the owner's own words.
        $ordered = array_merge(
            array_values(array_filter($options, fn ($l) => isset($labels[$l]))),
            array_values(array_diff(array_keys($labels), $options))
        );

        return $ordered ? mb_substr(implode(', ', $ordered), 0, 1000) : null;
    }

    /** A single-choice value (condition/parking) is blank when it only says "nothing". */
    public static function cleanChoice(?string $value): ?string
    {
        $value = trim((string) $value);
        return ($value === '' || in_array(mb_strtolower($value), self::EMPTY, true)) ? null : mb_substr($value, 0, 191);
    }

    // ── Public labels (storefront + house-hunt cards): never print "0", "N/A" or "KES 0" ────────

    /** "Bedsitter" for 0 (the unit form's own meaning), ":n bed" otherwise, null when not set. */
    public static function bedLabel($bedroom): ?string
    {
        if ($bedroom === null || $bedroom === '') {
            return null;
        }

        return (int) $bedroom === 0 ? __('Bedsitter') : __(':count bed', ['count' => (int) $bedroom]);
    }

    /** ":n bath", or null for none / not set (we don't guess "shared"). */
    public static function bathLabel($bath): ?string
    {
        return (int) $bath > 0 ? __(':count bath', ['count' => (int) $bath]) : null;
    }

    /** Whether a unit has a real advertised rent; otherwise the page says "Rent on request". */
    public static function hasRent($rent): bool
    {
        return (float) $rent > 0;
    }

    private static function norm(string $s): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s)));
    }
}
