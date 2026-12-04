<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\MpesaAccount;
use App\Models\Property;
use Illuminate\Support\Collection;

/**
 * Which of an owner's OWN M-Pesa accounts receives a payment for a given property.
 * (Transaction-plan rent goes to the platform account and never comes through here.)
 *
 * Rule — specific beats all:
 *  1. Only ACTIVE accounts count.
 *  2. If an active account is scoped to the property, that account serves it.
 *  3. Otherwise the active "All properties" account serves it.
 *  4. No match → M-Pesa isn't available for that property.
 *
 * Settings refuse overlaps (two active accounts on one property, or two active All-properties
 * accounts), so this resolves to 0 or 1 account and the tenant never chooses. More than one can
 * only come from LEGACY data saved before scoping existed; then the tenant picks from the labelled
 * list until the owner re-saves their settings.
 *
 * The server always enforces this — a posted mpesa_account_id is honoured only when it is one of the
 * candidates (never an inactive account or one scoped to a different property).
 */
class MpesaAccountResolver
{
    /** @return Collection<int, MpesaAccount> */
    public function candidates(int $ownerId, ?int $propertyId): Collection
    {
        $active = MpesaAccount::with('properties:id')
            ->where('owner_user_id', $ownerId)
            ->where('status', ACTIVE)
            ->orderBy('id')
            ->get();

        if ($propertyId) {
            $scoped = $active->filter(fn (MpesaAccount $a) => ! $a->applies_to_all
                && $a->properties->contains('id', $propertyId));
            if ($scoped->isNotEmpty()) {
                return $scoped->values();
            }
        }

        return $active->filter(fn (MpesaAccount $a) => $a->applies_to_all)->values();
    }

    /** @return Collection<int, MpesaAccount> */
    public function forInvoice(Invoice $invoice): Collection
    {
        return $this->candidates((int) $invoice->owner_user_id, $invoice->property_id ? (int) $invoice->property_id : null);
    }

    /**
     * The account to charge: the only candidate, or — for legacy overlap only — the candidate the
     * tenant picked. Null when nothing covers the property, or an overlap with no valid pick.
     */
    public function resolve(int $ownerId, ?int $propertyId, ?int $requestedId = null): ?MpesaAccount
    {
        $candidates = $this->candidates($ownerId, $propertyId);
        if ($candidates->count() === 1) {
            return $candidates->first();
        }
        return $requestedId ? $candidates->firstWhere('id', $requestedId) : null;
    }

    public function resolveForInvoice(Invoice $invoice, ?int $requestedId = null): ?MpesaAccount
    {
        return $this->resolve((int) $invoice->owner_user_id, $invoice->property_id ? (int) $invoice->property_id : null, $requestedId);
    }

    /**
     * Per-property coverage for the owner's settings page.
     *
     * @return array{uncovered: Collection<int,string>, overlapping: Collection<int,string>}  property names
     */
    public function coverage(int $ownerId): array
    {
        $uncovered = collect();
        $overlapping = collect();
        $properties = Property::where('owner_user_id', $ownerId)->orderBy('name')->get(['id', 'name']);
        foreach ($properties as $p) {
            $n = $this->candidates($ownerId, (int) $p->id)->count();
            if ($n === 0) {
                $uncovered->push($p->name);
            } elseif ($n > 1) {
                $overlapping->push($p->name);
            }
        }
        return ['uncovered' => $uncovered, 'overlapping' => $overlapping];
    }

    /** "A, B, C and 2 more" — property names for one-line hints. */
    public static function shortList(Collection $names, int $max = 3): string
    {
        $shown = $names->take($max)->implode(', ');
        $rest = $names->count() - $max;
        return $rest > 0 ? __(':shown and :n more', ['shown' => $shown, 'n' => $rest]) : $shown;
    }

    /**
     * The settings save rule that keeps checkout picker-free. $rows are the ACTIVE accounts being
     * saved: [['all' => bool, 'property_ids' => int[], 'name' => string], ...].
     *
     * @param  array<int, array{all:bool, property_ids:array<int,int>, name:string}>  $rows
     * @param  array<int, string>  $propertyNames  id => name, for the message
     * @return string|null  the error to show, or null when the set is valid
     */
    public static function overlapError(array $rows, array $propertyNames): ?string
    {
        $allRows = array_values(array_filter($rows, fn ($r) => $r['all']));
        if (count($allRows) > 1) {
            return __('Only one active account can be used for All properties (:a and :b both are). Set one of them to specific properties, or switch one off.', [
                'a' => $allRows[0]['name'], 'b' => $allRows[1]['name'],
            ]);
        }

        $claimedBy = [];
        foreach ($rows as $r) {
            if ($r['all']) {
                continue;
            }
            foreach ($r['property_ids'] as $pid) {
                if (isset($claimedBy[$pid])) {
                    return __(':property is set on two active accounts (:a and :b). Each property can use only one account.', [
                        'property' => $propertyNames[$pid] ?? __('A property'),
                        'a' => $claimedBy[$pid], 'b' => $r['name'],
                    ]);
                }
                $claimedBy[$pid] = $r['name'];
            }
        }
        return null;
    }
}
