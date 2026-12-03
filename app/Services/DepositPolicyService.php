<?php

namespace App\Services;

use App\Models\Owner;
use App\Models\Property;
use App\Models\PropertyUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's ONE deposit policy (auto-booking G2). It is the single source of truth for unit
 * deposits: saving it writes the matching security_deposit_type/security_deposit into EVERY unit, and
 * the PropertyUnit `saving` hook re-applies it on any later save (unit form, property wizard, CSV
 * import, API) — so the unit level can never drift from the owner level.
 *
 * Every option maps onto the unit columns that already exist (no new resolution logic downstream —
 * DepositService::configuredDepositAmount already resolves a percentage against the rent):
 *   one_month  → PERCENTAGE 100        months N  → PERCENTAGE N×100
 *   percentage → PERCENTAGE value      fixed     → FIXED value          none → FIXED 0
 *
 * Existing TENANCIES are never touched — each keeps the deposit agreed at its approval.
 */
class DepositPolicyService
{
    public const ONE_MONTH  = 'one_month';
    public const MONTHS     = 'months';
    public const PERCENTAGE = 'percentage';
    public const FIXED      = 'fixed';
    public const NONE       = 'none';

    public const POLICIES = [self::ONE_MONTH, self::MONTHS, self::PERCENTAGE, self::FIXED, self::NONE];

    /**
     * Short-lived cache: owner_user_id → [fetched_at, policy|null]. The unit hook runs on every unit
     * save (a bulk import saves hundreds); the 30s TTL keeps a long-running queue worker from applying
     * a policy the owner has since changed.
     */
    private static array $cache = [];
    private const CACHE_TTL = 30;

    public static function flushCache(): void
    {
        self::$cache = [];
    }

    /** @return array{policy:string, value:?float}|null  null = no policy set (legacy per-unit deposits). */
    public function forOwner(int $ownerUserId): ?array
    {
        if (isset(self::$cache[$ownerUserId]) && (time() - self::$cache[$ownerUserId][0]) < self::CACHE_TTL) {
            return self::$cache[$ownerUserId][1];
        }
        $policy = null;
        try {
            if (Schema::hasTable('owners') && Schema::hasColumn('owners', 'deposit_policy')) {
                $row = Owner::where('user_id', $ownerUserId)->first(['deposit_policy', 'deposit_policy_value']);
                if ($row && in_array($row->deposit_policy, self::POLICIES, true)) {
                    $policy = ['policy' => $row->deposit_policy, 'value' => $row->deposit_policy_value !== null ? (float) $row->deposit_policy_value : null];
                }
            }
        } catch (\Throwable $e) {
            $policy = null; // never let a lookup break a unit save
        }
        self::$cache[$ownerUserId] = [time(), $policy];
        return $policy;
    }

    public function isSet(int $ownerUserId): bool
    {
        return $this->forOwner($ownerUserId) !== null;
    }

    /** Validate + normalise input. @return array{policy:string, value:?float} */
    public function normalise(string $policy, $value): array
    {
        if (! in_array($policy, self::POLICIES, true)) {
            throw new \InvalidArgumentException(__('Choose a deposit rule.'));
        }
        $v = is_numeric($value) ? round((float) $value, 2) : null;
        switch ($policy) {
            case self::MONTHS:
                if ($v === null || $v < 1 || $v > 12 || floor($v) != $v) {
                    throw new \InvalidArgumentException(__('Enter a whole number of months between 1 and 12.'));
                }
                return ['policy' => $policy, 'value' => $v];
            case self::PERCENTAGE:
                if ($v === null || $v <= 0 || $v > 1200) {
                    throw new \InvalidArgumentException(__('Enter a percentage of rent above 0.'));
                }
                return ['policy' => $policy, 'value' => $v];
            case self::FIXED:
                if ($v === null || $v <= 0) {
                    throw new \InvalidArgumentException(__('Enter a deposit amount above 0.'));
                }
                return ['policy' => $policy, 'value' => $v];
            default:
                return ['policy' => $policy, 'value' => null];
        }
    }

    /** The unit-column pair for a policy. @return array{0:int, 1:float}  [security_deposit_type, security_deposit] */
    public function unitTerms(string $policy, ?float $value): array
    {
        return match ($policy) {
            self::ONE_MONTH  => [TYPE_PERCENTAGE, 100.0],
            self::MONTHS     => [TYPE_PERCENTAGE, round((float) $value * 100, 2)],
            self::PERCENTAGE => [TYPE_PERCENTAGE, (float) $value],
            self::FIXED      => [TYPE_FIXED, (float) $value],
            default          => [TYPE_FIXED, 0.0],
        };
    }

    public function label(string $policy, ?float $value): string
    {
        $n = $value !== null ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') : '';
        return match ($policy) {
            self::ONE_MONTH  => __("One month's rent"),
            self::MONTHS     => __(':n months\' rent', ['n' => $n]),
            self::PERCENTAGE => __(':n% of rent', ['n' => $n]),
            self::FIXED      => __('Fixed :amount', ['amount' => $this->money((float) $value)]),
            default          => __('No deposit'),
        };
    }

    /** Human label for a unit's CURRENT stored deposit (for the "your units today" summary). */
    public function unitLabel(int $type, float $amount): string
    {
        if ($amount <= 0) {
            return __('No deposit');
        }
        if ($type === TYPE_PERCENTAGE) {
            if (fmod($amount, 100) == 0.0) {
                $m = (int) ($amount / 100);
                return $m === 1 ? __("One month's rent") : __(':n months\' rent', ['n' => $m]);
            }
            return __(':n% of rent', ['n' => rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.')]);
        }
        return __('Fixed :amount', ['amount' => $this->money($amount)]);
    }

    /**
     * A rent to use in the owner-facing worked examples: their most common unit rent, so the
     * example reads like their own building. Falls back to 20,000 when they have no rents yet.
     */
    public function exampleRent(int $ownerUserId): float
    {
        try {
            $rent = PropertyUnit::query()
                ->whereIn('property_id', Property::where('owner_user_id', $ownerUserId)->select('id'))
                ->where('general_rent', '>', 0)
                ->select('general_rent', DB::raw('COUNT(*) as n'))
                ->groupBy('general_rent')
                ->orderByDesc('n')->orderBy('general_rent')
                ->value('general_rent');
            return $rent ? (float) $rent : 20000.0;
        } catch (\Throwable $e) {
            return 20000.0;
        }
    }

    /** The owner's units (not soft-deleted) with the fields the summary/preview need. */
    private function ownerUnits(int $ownerUserId)
    {
        return PropertyUnit::query()
            ->whereIn('property_id', Property::where('owner_user_id', $ownerUserId)->select('id'))
            ->with('property:id,name')
            ->orderBy('property_id')->orderBy('id')
            ->get(['id', 'property_id', 'unit_name', 'general_rent', 'security_deposit_type', 'security_deposit']);
    }

    /** What the units carry today, grouped by rule (SQL-grouped — fine at thousands of units). @return array<int, array{label:string, count:int}> */
    public function currentSummary(int $ownerUserId): array
    {
        $groups = [];
        $rows = PropertyUnit::query()
            ->whereIn('property_id', Property::where('owner_user_id', $ownerUserId)->select('id'))
            ->select('security_deposit_type', 'security_deposit', DB::raw('COUNT(*) as n'))
            ->groupBy('security_deposit_type', 'security_deposit')
            ->get();
        foreach ($rows as $r) {
            $label = $this->unitLabel((int) $r->security_deposit_type, (float) $r->security_deposit);
            $groups[$label] = ($groups[$label] ?? 0) + (int) $r->n;
        }
        arsort($groups);
        $out = [];
        foreach ($groups as $label => $count) {
            $out[] = ['label' => $label, 'count' => $count];
        }
        return $out;
    }

    /** Most unit rows a preview returns — counts always cover every unit; the list is for a glance. */
    public const PREVIEW_ROW_CAP = 100;

    /**
     * What saving this policy would change (resolved KES amounts against each unit's rent). Counts
     * cover ALL units; `units` lists at most PREVIEW_ROW_CAP rows, changed ones first, so an owner with
     * thousands of units gets a quick answer instead of a wall of rows.
     *
     * @return array{total:int, changed:int, overwrites:int, mixed_rents:bool, shown:int, units:array<int, array>}
     */
    public function preview(int $ownerUserId, string $policy, ?float $value): array
    {
        [$type, $amount] = $this->unitTerms($policy, $value);
        $changedRows = [];
        $sameRows = [];
        $total = 0;
        $changed = 0;
        $overwrites = 0; // units that HAD a deposit that would now differ — the ones worth confirming
        $rents = [];
        foreach ($this->ownerUnits($ownerUserId) as $u) {
            $total++;
            $rent   = (float) $u->general_rent;
            $before = $this->resolve((int) $u->security_deposit_type, (float) $u->security_deposit, $rent);
            $after  = $this->resolve($type, $amount, $rent);
            $diff   = abs($before - $after) >= 0.01;
            $changed    += $diff ? 1 : 0;
            $overwrites += ($diff && $before > 0) ? 1 : 0;
            $rents[(string) $rent] = true;
            $row = [
                'unit' => $u->unit_name ?: ('#' . $u->id), 'property' => (string) optional($u->property)->name,
                'rent' => $rent, 'before' => $before, 'after' => $after, 'changed' => $diff,
            ];
            if ($diff && count($changedRows) < self::PREVIEW_ROW_CAP) {
                $changedRows[] = $row;
            } elseif (! $diff && count($sameRows) < self::PREVIEW_ROW_CAP) {
                $sameRows[] = $row;
            }
        }
        $rows = array_slice(array_merge($changedRows, $sameRows), 0, self::PREVIEW_ROW_CAP);

        return [
            'total' => $total, 'changed' => $changed, 'overwrites' => $overwrites,
            'mixed_rents' => count($rents) > 1, 'shown' => count($rows), 'units' => $rows,
        ];
    }

    private function resolve(int $type, float $amount, float $rent): float
    {
        if ($amount <= 0) {
            return 0.0;
        }
        return $type === TYPE_PERCENTAGE ? round($rent * $amount / 100, 2) : round($amount, 2);
    }

    /** Save the policy and write it into every unit the owner has. Returns how many units it touched. */
    public function apply(int $ownerUserId, string $policy, $value): int
    {
        $p = $this->normalise($policy, $value);
        [$type, $amount] = $this->unitTerms($p['policy'], $p['value']);

        $count = DB::transaction(function () use ($ownerUserId, $p, $type, $amount) {
            $owner = Owner::firstOrCreate(['user_id' => $ownerUserId]);
            $owner->deposit_policy        = $p['policy'];
            $owner->deposit_policy_value  = $p['value'];
            $owner->deposit_policy_set_at = now();
            $owner->save();

            // Query-builder update: bypasses the per-unit hook on purpose (same values, one statement).
            return PropertyUnit::query()
                ->whereIn('property_id', Property::where('owner_user_id', $ownerUserId)->select('id'))
                ->update(['security_deposit_type' => $type, 'security_deposit' => $amount, 'updated_at' => now()]);
        });

        self::$cache[$ownerUserId] = [time(), $p];
        return (int) $count;
    }

    /**
     * PropertyUnit `saving` hook: force the owner's policy onto the unit, whatever the form/import sent.
     * No policy set → leave the unit as given (legacy per-unit deposits). Never throws.
     */
    public function enforceOnUnit(PropertyUnit $unit): void
    {
        try {
            if (! $unit->property_id) {
                return;
            }
            $ownerUserId = (int) Property::where('id', $unit->property_id)->value('owner_user_id');
            if (! $ownerUserId) {
                return;
            }
            $p = $this->forOwner($ownerUserId);
            if (! $p) {
                return;
            }
            [$type, $amount] = $this->unitTerms($p['policy'], $p['value']);
            $unit->security_deposit_type = $type;
            $unit->security_deposit      = $amount;
        } catch (\Throwable $e) {
            // A failed lookup must never block saving a unit.
        }
    }

    private function money(float $amount): string
    {
        try {
            return (string) currencyPrice($amount);
        } catch (\Throwable $e) {
            return 'KES ' . number_format($amount, 2);
        }
    }
}
