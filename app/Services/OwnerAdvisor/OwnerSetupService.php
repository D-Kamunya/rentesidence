<?php

namespace App\Services\OwnerAdvisor;

use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;

/**
 * The owner "get set up" checklist — a live, real-progress teacher that lets a new owner self-onboard
 * to collecting rent, so our on-site help becomes a choice, not a requirement. Each step's done/not-done
 * is computed from the owner's ACTUAL data (never a manual tick), with a button to the action. Fully
 * guarded so a bare install degrades to "no checklist", never an error.
 */
class OwnerSetupService
{
    /**
     * @return array{steps:array<int,array{key:string,label:string,done:bool,cta_label:string,cta_url:string}>,done:int,total:int,complete:bool}
     */
    public function checklist(int $userId): array
    {
        $steps = [];

        try {
            $propertyIds = Property::where('owner_user_id', $userId)->pluck('id');
            $hasProperty = $propertyIds->isNotEmpty();
            $hasUnit     = $hasProperty && PropertyUnit::whereIn('property_id', $propertyIds)->exists();
            $hasTenant   = Tenant::where('owner_user_id', $userId)->exists();
            $hasRecurring = Schema::hasTable('invoice_recurring_settings')
                && \App\Models\InvoiceRecurringSetting::where('owner_user_id', $userId)->exists();
            $unbilled = Schema::hasTable('invoice_recurring_settings') && Schema::hasColumn('property_units', 'rent_type')
                ? \App\Services\InvoiceRecurringService::unbilledTenants($userId)
                : collect();
            // Loaded SMS credits — a value step (SMS is the earliest/most reliable usage rail).
            $hasSms = Schema::hasTable('owner_credit_transactions')
                && \App\Models\OwnerCreditTransaction::where('owner_user_id', $userId)->where('bucket', 'sms')->exists();

            // "How you get paid" — plan-aware. On Transaction mode rent lands in the in-app wallet
            // (owner withdraws to their phone), so there's nothing to set — the step is satisfied.
            // On Free/Subscription rent is paid straight to the owner's OWN M-Pesa Till/Paybill, so
            // until they add and activate one, rent cannot be collected — this is the step that was
            // missing from onboarding, and it's gated as core so it can't be skipped.
            $plan = (Schema::hasTable('owner_packages') && function_exists('ownerCurrentPackage'))
                ? (optional(ownerCurrentPackage($userId))->pricing_model ?: 'free')
                : 'free';
            if ($plan === 'transaction') {
                $hasPayout  = true;
                $payoutStep = $this->step('getpaid', __('Confirm how you get paid'), true, __('View wallet'), $this->url('owner.wallet.index'));
            } else {
                $hasAccount = Schema::hasTable('mpesa_accounts')
                    && \App\Models\MpesaAccount::where('owner_user_id', $userId)->where('status', ACTIVE)->exists();
                // Accounts can be scoped to specific properties ("Use for"), so an active account alone
                // isn't enough: a property no account covers can't be paid by M-Pesa.
                $uncovered  = $hasAccount ? app(\App\Services\MpesaAccountResolver::class)->coverage($userId)['uncovered'] : collect();
                $hasPayout  = $hasAccount && $uncovered->isEmpty();
                $payoutLabel = $hasAccount && $uncovered->isNotEmpty()
                    ? __('Cover every property with M-Pesa (not yet: :list)', ['list' => \App\Services\MpesaAccountResolver::shortList($uncovered)])
                    : __('Set up how you get paid (M-Pesa Till/Paybill)');
                $payoutStep = $this->step('getpaid', $payoutLabel, (bool) $hasPayout, __('Set up here'), $this->url('owner.setting.gateway'));
                // Rendered as an inline Till/Paybill form right on the checklist (not a jump to the
                // full settings screen) — this is the onboarding wall most owners stall at.
                $payoutStep['inline'] = 'mpesa';
                $payoutStep['partial'] = $hasAccount && ! $hasPayout; // has M-Pesa, but not for every property
            }

            // Deposit rule — part of every move-in (deposit + first rent), so it's a core step. Choosing
            // "No deposit" also completes it: what matters is that the owner decided.
            $depositStep = $this->step('deposit', __('Choose your deposit rule'),
                app(\App\Services\DepositPolicyService::class)->isSet($userId), __('Set it here'), $this->url('owner.booking.index'));
            $depositStep['inline'] = 'deposit';

            $steps = [
                $this->step('property', __('Add your first property'), $hasProperty, __('Add property'), $this->url('owner.property.allProperty')),
                $this->step('units', __('Add units to your property'), $hasUnit, __('Add units'), $this->url('owner.property.allUnit')),
                $depositStep,
                $this->step('tenant', __('Add your first tenant'), $hasTenant, __('Add tenant'), $this->url('owner.tenant.index')),
                $payoutStep,
                // Recurring turns on automatically with each tenant, so this ticks itself — kept as a
                // visible milestone. But a tenant on a unit with no rent type is never billed: then the
                // step names them and points at the units page, instead of looking done or vague.
                $unbilled->isNotEmpty()
                    ? $this->step('recurring', __('Rent isn\'t billed automatically for :list: set their unit\'s rent type', ['list' => self::names($unbilled)]), false, __('Set rent type'), $this->url('owner.property.allUnit'))
                    : $this->step('recurring', __('Turn on automatic rent invoices'), (bool) $hasRecurring, __('Set up rent'), $this->url('owner.invoice.recurring-setting.index')),
                $this->step('sms', __('Load SMS credits to reach your tenants'), (bool) $hasSms, __('Load SMS'), $this->url('owner.sms.credits.index')),
            ];
        } catch (\Throwable $e) {
            $steps = [];
        }

        // The checklist auto-hides once the CORE setup is done (property → units → tenant →
        // recurring). SMS is a promoted bonus step shown during setup, but it never blocks
        // completion — ongoing SMS adoption is the Upgrade Advisor's job, not a permanent nag.
        $coreKeys  = ['property', 'units', 'deposit', 'tenant', 'getpaid', 'recurring'];
        $coreSteps = array_filter($steps, fn ($s) => in_array($s['key'], $coreKeys, true));
        $coreDone  = count(array_filter($coreSteps, fn ($s) => $s['done']));

        $done  = count(array_filter($steps, fn ($s) => $s['done']));
        $total = count($steps);

        return [
            'steps'    => $steps,
            'done'     => $done,
            'total'    => $total,
            'complete' => count($coreSteps) > 0 && $coreDone === count($coreSteps),
        ];
    }

    private function step(string $key, string $label, bool $done, string $ctaLabel, string $ctaUrl): array
    {
        return ['key' => $key, 'label' => $label, 'done' => $done, 'cta_label' => $ctaLabel, 'cta_url' => $ctaUrl];
    }

    /** "Amina", "Amina and Felix", "Amina, Felix and 3 more". */
    private static function names(\Illuminate\Support\Collection $tenants): string
    {
        $names = $tenants->pluck('name')->values();
        if ($names->count() <= 2) {
            return $names->join(__(' and '));
        }

        return __(':first, :second and :n more', ['first' => $names[0], 'second' => $names[1], 'n' => $names->count() - 2]);
    }

    private function url(string $name): string
    {
        return \Illuminate\Support\Facades\Route::has($name) ? route($name) : url('/');
    }
}
