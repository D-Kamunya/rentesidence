<?php

namespace App\Services;

use App\Models\AcademyModule;
use App\Models\Affiliate;
use App\Models\AffiliateAcademyProgress;
use App\Models\Lead;
use Illuminate\Support\Collection;

/**
 * ONE source of truth for what an affiliate's training has opened.
 *
 *   - Nothing yet  → academy, notifications, support.
 *   - STARTED      → the first few modules are done: dashboard + their own leads, up to leadLimit().
 *   - CERTIFIED    → everything (marketplace, marketing tools, referrals, withdrawals, no lead limit).
 *
 * Commission is earned from the first conversion either way; certification is what lets them withdraw it.
 * Both numbers are admin settings; 0 opening modules restores the old rule (everything waits for
 * certification; people already working leads keep them). Certification itself is the sticky affiliates.academy_status, see AcademyController.
 */
class AcademyAccess
{
    public function starterCount(): int
    {
        return max(0, (int) getOption('affiliate_starter_modules', 3));
    }

    /** Leads an affiliate may add before certification. */
    public function leadLimit(): int
    {
        return max(0, (int) getOption('affiliate_starter_leads', 3));
    }

    public function isCertified(?Affiliate $affiliate): bool
    {
        return $affiliate !== null && $affiliate->academy_status === 'completed';
    }

    public function modules(): Collection
    {
        return AcademyModule::where('is_active', true)->orderBy('module_order')->orderBy('id')->get();
    }

    /** Modules from $modules this affiliate hasn't passed yet, in order. */
    public function remaining(Affiliate $affiliate, Collection $modules): Collection
    {
        $done = AffiliateAcademyProgress::where('affiliate_id', $affiliate->id)->whereNotNull('completed_at')->pluck('module_id');

        return $modules->whereNotIn('id', $done)->values();
    }

    /**
     * Are the dashboard and leads open? Someone who already HAS leads keeps access even if the opening
     * modules are later changed or reordered: nobody loses landlords they're already talking to.
     */
    public function hasStarted(?Affiliate $affiliate): bool
    {
        if (! $affiliate) {
            return false;
        }
        if ($this->isCertified($affiliate)) {
            return true;
        }
        $starters = $this->modules()->take($this->starterCount());

        return ($starters->isNotEmpty() && $this->remaining($affiliate, $starters)->isEmpty())
            || $this->leadsUsed($affiliate) > 0;
    }

    /** Every lead counts, whatever became of it: the limit is on practice before training, not on open leads. */
    public function leadsUsed(Affiliate $affiliate): int
    {
        return Lead::where('affiliate_id', $affiliate->user_id)->count(); // leads key on the USER id
    }

    /** How many more leads they may add; null = no limit. */
    public function leadsLeft(?Affiliate $affiliate): ?int
    {
        if (! $affiliate || $this->isCertified($affiliate) || AcademyModule::count() === 0) {
            return null;
        }

        return max(0, $this->leadLimit() - $this->leadsUsed($affiliate));
    }
}
