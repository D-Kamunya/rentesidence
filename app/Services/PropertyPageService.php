<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;

/** What a property's public page shows about features, rules and who to contact. */
class PropertyPageService
{
    public const CONTACT_OWNER = 'owner';
    public const CONTACT_CARETAKER = 'caretaker';
    public const CONTACT_NONE = 'none';
    public const CONTACTS = [self::CONTACT_OWNER, self::CONTACT_CARETAKER, self::CONTACT_NONE];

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
        $phone = trim((string) $user?->contact_number);
        if ($phone === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $phone);
        // Local format → international for wa.me (Kenya default; see the international-scope list).
        $intl = str_starts_with($digits, '0') ? '254' . substr($digits, 1) : $digits;

        return [
            'label'    => $choice === self::CONTACT_CARETAKER ? __('Caretaker') : __('Landlord'),
            'name'     => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
            'phone'    => $phone,
            'tel'      => preg_replace('/[^0-9+]/', '', $phone),
            'whatsapp' => 'https://wa.me/' . $intl . '?text=' . rawurlencode(__('Hello, I saw :property and I\'d like to ask about it.', ['property' => $property->name])),
        ];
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
