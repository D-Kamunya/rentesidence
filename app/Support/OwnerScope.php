<?php

namespace App\Support;

use App\Models\Property;
use App\Models\PropertyUnit;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * One place for "does this id belong to the caller's owner account?" (access-leak sweep, 2026-12-06).
 *
 * Every owner write that takes a property / unit id from the request must prove it server-side;
 * a posted id is never trusted. Units carry no owner_user_id, so they are scoped through their
 * property. All checks fail closed: an unknown id and another owner's id look the same (404).
 */
final class OwnerScope
{
    /** The owner account the logged-in user acts for (an owner is their own; staff/tenants carry owner_user_id). */
    public static function ownerId(): int
    {
        $user = auth()->user();
        if (! $user) {
            return 0;
        }

        return (int) ((int) $user->role === USER_ROLE_OWNER ? $user->id : $user->owner_user_id);
    }

    /**
     * Narrow a query on a property/unit-bearing table to what the logged-in user may touch:
     * owner → their whole account; tenant → their own unit; maintainer → their assigned
     * properties. Columns are passed in because tables name them differently.
     */
    public static function forRole($query, string $ownerCol, string $propertyCol, string $unitCol)
    {
        $user = auth()->user();
        $query->where($ownerCol, self::ownerId());
        if ($user && (int) $user->role === USER_ROLE_TENANT) {
            $query->where($unitCol, $user->tenant?->unit_id ?? 0);
        } elseif ($user && (int) $user->role === USER_ROLE_MAINTAINER) {
            $query->whereIn($propertyCol, $user->maintainer?->properties?->pluck('id')->all() ?? []);
        }

        return $query;
    }

    public static function ownsProperty($propertyId, ?int $ownerId = null): bool
    {
        if (! is_numeric($propertyId)) {
            return false;
        }

        return Property::where('owner_user_id', $ownerId ?? self::ownerId())->whereKey((int) $propertyId)->exists();
    }

    /** A unit of the owner's — and, when $propertyId is given, of that exact property. */
    public static function unitOrFail($unitId, ?int $ownerId = null, $propertyId = null): PropertyUnit
    {
        $ownerId ??= self::ownerId();
        $unit = is_numeric($unitId)
            ? PropertyUnit::whereKey((int) $unitId)
                ->when($propertyId !== null, fn ($q) => $q->where('property_id', (int) $propertyId))
                ->whereHas('property', fn ($q) => $q->where('owner_user_id', $ownerId))
                ->first()
            : null;

        if (! $unit) {
            throw (new ModelNotFoundException())->setModel(PropertyUnit::class, [$unitId]);
        }

        return $unit;
    }

    /**
     * Guard a posted (property_id, unit_id) pair: the property must be the owner's and the unit,
     * when given, must sit in that property. Empty values ("all" / none chosen) pass untouched.
     */
    public static function assertPlacement($propertyId, $unitId = null, ?int $ownerId = null): void
    {
        $ownerId ??= self::ownerId();
        $hasProperty = $propertyId !== null && $propertyId !== '' && $propertyId !== 'All';
        $hasUnit = $unitId !== null && $unitId !== '' && $unitId !== 'All';

        if ($hasProperty && ! self::ownsProperty($propertyId, $ownerId)) {
            throw (new ModelNotFoundException())->setModel(Property::class, [$propertyId]);
        }
        if ($hasUnit) {
            self::unitOrFail($unitId, $ownerId, $hasProperty ? $propertyId : null);
        }
    }
}
