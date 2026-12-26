<?php

namespace App\Services\Subscription;

use App\Models\OwnerPackage;
use App\Models\Package;
use Carbon\CarbonInterface;

/** What buying $target right now means for this owner: what it costs and which dates it covers. */
final class PlanChangeQuote
{
    public const NEW        = 'new';         // no live paid plan: full price, from today
    public const RENEW      = 'renew';       // same plan: full price, continues from the current end
    public const RENEW_INTO = 'renew_into';  // cheaper/equal plan inside the renewal window: full price, starts at the current end
    public const UPGRADE    = 'upgrade';     // dearer plan: pay the difference for the days left (renewal date kept)
    public const AT_RENEWAL = 'at_renewal';  // cheaper/equal plan before the renewal window: nothing to pay now
    public const GIFT       = 'gift';        // admin-assigned plan, no money: never counted as paid days (on the order's change_type only)

    public function __construct(
        public readonly string $kind,
        public readonly Package $target,
        public readonly int $durationType,
        public readonly float $fullPrice,        // the target's list price for the chosen billing period
        public readonly float $credit,           // value of the unused days on the current plan (upgrade)
        public readonly float $charge,           // what is paid now
        public readonly ?CarbonInterface $startsAt,
        public readonly ?CarbonInterface $endsAt,
        public readonly ?OwnerPackage $current = null,
        public readonly float $daysLeft = 0.0,
        public readonly ?CarbonInterface $renewalOpensAt = null,
        public readonly ?float $coveredPrice = null,  // the new plan's price for exactly the period bought (upgrade)
    ) {
    }

    public function isPayableNow(): bool
    {
        return $this->kind !== self::AT_RENEWAL;
    }

    /** Whole days left on the current plan, for display. */
    public function wholeDaysLeft(): int
    {
        return (int) ceil($this->daysLeft);
    }
}
