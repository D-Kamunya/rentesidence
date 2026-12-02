<?php

namespace App\Services;

use App\Models\HouseHuntApplication;
use App\Models\Owner;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\User;
use App\Services\Agreement\AgreementService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Instant book (auto-booking G2): an application on an instant-book property is approved WITHOUT the
 * owner's click, and drives the SAME pipeline as a manual approval — agreement (mandatory) → move-in
 * payment (mandatory) → active. Payment is what secures the unit.
 *
 * Two layers of safety:
 *  1. READINESS — the owner can only switch it on once the required checklist passes (a way to be
 *     paid, a deposit policy, an agreement template + agreements available).
 *  2. PER BOOKING — every check is re-run on each application; ANYTHING off (a broken rail, credits
 *     out, an adverse screening, an existing account behind the email, the phone already holding a
 *     unit, …) leaves the application PENDING for the owner, who is told why. An applicant is never lost.
 */
class InstantBookService
{
    public const ADVERSE_BANDS = ['poor', 'high_risk'];

    /**
     * The readiness checklist.
     *
     * @return array{ready:bool, checks:array<int, array{key:string,label:string,ok:bool,required:bool,hint:string,url:?string,cta:?string}>}
     */
    public function readiness(int $ownerId): array
    {
        $checks = [];

        $rail = $this->paymentRail($ownerId);
        $payment = $this->check('payment', __('A way to receive the move-in payment'), $rail['ok'], true, $rail['hint'], null, null);
        // Only the owner's OWN M-Pesa is theirs to fix — offer the same inline Till/Paybill form as the
        // dashboard. On the Transaction plan the payment goes to the platform account (nothing to set).
        if (! $rail['ok'] && ! $rail['platform']) {
            $payment['inline'] = 'mpesa';
            $payment['url'] = $this->url('owner.setting.gateway.index');
            $payment['cta'] = __('Set up M-Pesa');
        }
        $checks[] = $payment;

        $policy = app(DepositPolicyService::class)->forOwner($ownerId);
        $checks[] = $this->check('deposit', __('Your deposit rule'), (bool) $policy, true,
            $policy ? app(DepositPolicyService::class)->label($policy['policy'], $policy['value'])
                    : __('Choose it above.'),
            null, null);

        $agr = $this->agreementState($ownerId);
        $checks[] = $this->check('agreement', __('A tenancy agreement'), $agr['template'], true,
            $agr['template'] ? __('Tenants sign it before they pay.') : __('Add your tenancy agreement — instant bookings are always signed.'),
            $agr['template'] ? null : $this->url('owner.agreement.templates'), __('Set up agreement'));

        $checks[] = $this->check('agreement_credits', __('Agreements left to send'), $agr['allowed'], false,
            $agr['allowed'] ? __('Each booking uses one.') : __('You’re out for this month — bookings will wait for you until you top up.'),
            $agr['allowed'] ? null : $this->url('owner.agreement.index'), __('Top up'));

        $owner = $this->owner($ownerId);
        $screenOn = (bool) optional($owner)->instant_book_screening;
        $checks[] = $this->check('screening', __('Screen each booking'), $screenOn, false,
            $screenOn ? __('On — a poor result waits for your review.') : __('Optional — switch it on under Options.'),
            null, null);

        $user = User::find($ownerId);
        $checks[] = $this->check('phone', __('Your phone number'), ! empty(optional($user)->contact_number), false,
            __('So we can text you about new bookings.'), $this->url('profile'), __('Add phone'));

        $ready = collect($checks)->where('required', true)->every(fn ($c) => $c['ok']);

        return ['ready' => $ready, 'checks' => $checks];
    }

    /** Can an agreement be sent for this owner right now (addon + template + allowance)? */
    public function agreementsCanSend(int $ownerId): bool
    {
        $s = $this->agreementState($ownerId);
        return $s['template'] && $s['allowed'];
    }

    /**
     * Can this owner receive the move-in payment? Transaction plan → the platform's collection account
     * (`platform` = true: nothing the owner can set); otherwise their own active M-Pesa Till/Paybill.
     *
     * @return array{ok:bool, hint:string, platform:bool}
     */
    public function paymentRail(int $ownerId): array
    {
        try {
            $plan = function_exists('ownerCurrentPackage') ? (optional(ownerCurrentPackage($ownerId))->pricing_model ?: 'free') : 'free';
            if ($plan === 'transaction') {
                $ok = (bool) getOption('centresidence_rent_mpesa_account_id');
                return ['ok' => $ok, 'platform' => true, 'hint' => $ok
                    ? __('Payments go to your Centresidence wallet.')
                    : __('Payments for your plan aren’t available right now — please contact support.')];
            }
            $ok = Schema::hasTable('mpesa_accounts')
                && \App\Models\MpesaAccount::where('owner_user_id', $ownerId)->where('status', ACTIVE)->exists();
            return ['ok' => $ok, 'platform' => false, 'hint' => $ok
                ? __('Payments go straight to your M-Pesa.')
                : __('Add your M-Pesa Till or Paybill so tenants can pay you.')];
        } catch (\Throwable $e) {
            return ['ok' => false, 'platform' => false, 'hint' => __('We couldn’t check your payment setup.')];
        }
    }

    /** @return array{template:bool, allowed:bool} */
    private function agreementState(int $ownerId): array
    {
        try {
            $svc = app(AgreementService::class);
            if (isAddonInstalled('PROTYAGREEMENT') < 1) {
                return ['template' => false, 'allowed' => false];
            }
            $template = $svc->templatesFor($ownerId)->isNotEmpty();
            $allowed  = (bool) ($svc->sendEligibility($ownerId)['allowed'] ?? false);
            return ['template' => $template, 'allowed' => $allowed];
        } catch (\Throwable $e) {
            return ['template' => false, 'allowed' => false];
        }
    }

    /** Switch a property on/off. Turning ON requires a ready checklist. */
    public function setForProperty(int $ownerId, int $propertyId, bool $on): Property
    {
        $property = Property::where('owner_user_id', $ownerId)->findOrFail($propertyId);
        if ($on && ! $this->readiness($ownerId)['ready']) {
            throw new \RuntimeException(__('Finish the required setup steps before turning on instant booking.'));
        }
        $property->instant_book = $on;
        $property->save();
        return $property;
    }

    public function saveOptions(int $ownerId, bool $screening, string $firstMonth): void
    {
        $owner = Owner::firstOrCreate(['user_id' => $ownerId]);
        $owner->instant_book_screening   = $screening;
        $owner->instant_book_first_month = $firstMonth === 'full' ? 'full' : 'prorate';
        $owner->save();
    }

    /**
     * Try to instant-book a freshly submitted application.
     *
     * @return array{booked:bool, reason:?string}  reason = why it was left for the owner (null when
     *         booked, or when the property isn't on instant book at all).
     */
    public function attempt(HouseHuntApplication $app): array
    {
        try {
            $unit = PropertyUnit::with('property')->find($app->property_unit_id);
            $property = $unit?->property;
            if (! $property || ! $property->instant_book) {
                return ['booked' => false, 'reason' => null];
            }
            $ownerId = (int) $property->owner_user_id;

            $ready = $this->readiness($ownerId);
            if (! $ready['ready']) {
                $missing = collect($ready['checks'])->where('required', true)->where('ok', false)->pluck('label')->implode(', ');
                return $this->manual(__('instant booking is paused — setup incomplete: :missing', ['missing' => $missing]));
            }
            if ((float) $unit->general_rent <= 0) {
                return $this->manual(__('this unit has no rent set'));
            }
            if (! $this->agreementsCanSend($ownerId)) {
                return $this->manual(__('you are out of agreements this month — top up to keep instant booking running'));
            }

            // ACCOUNT-TAKEOVER GUARD: approval reuses an existing account matched by email and updates
            // its phone — the phone the signing code goes to. Without the owner's eyes, only reuse an
            // account the applicant is LOGGED INTO (and whose email they applied with).
            if ($app->user_id) {
                $u = User::find($app->user_id);
                if (! $u || strcasecmp((string) $u->email, (string) $app->email) !== 0) {
                    return $this->manual(__('the applicant applied with an email that is not their account email'));
                }
            } elseif (User::where('email', $app->email)->exists()) {
                return $this->manual(__('an account already exists for :email — confirm it is really them', ['email' => $app->email]));
            }

            // ONE LIVE HOLD PER PHONE — nobody squats several units at once.
            if (HouseHuntApplication::where('contact_number', $app->contact_number)
                ->where('id', '!=', $app->id)->holdingUnit()->exists()) {
                return $this->manual(__('this phone number is already holding another unit'));
            }

            $owner = $this->owner($ownerId);
            $pipeline = app(TenantApplicationService::class);

            if ($owner && $owner->instant_book_screening) {
                try {
                    $s = $pipeline->screen($ownerId, $app);
                } catch (\Throwable $e) {
                    return $this->manual(__('the screening could not run (:reason)', ['reason' => $e->getMessage()]));
                }
                $band = optional($s['lookup'])->score_band;
                if ($s['status'] === 'ok' && in_array($band, self::ADVERSE_BANDS, true)) {
                    return $this->manual(__('the screening result needs your review'));
                }
            }

            $pipeline->approve($ownerId, $app->id, [
                'unit_id'               => $unit->id,
                // The applicant's chosen move-in day (validated: today … +90 days), else today.
                'lease_start_date'      => ($app->preferred_move_in && $app->preferred_move_in->gte(today()))
                    ? $app->preferred_move_in->toDateString() : now()->toDateString(),
                'lease_end_date'        => null,
                'general_rent'          => (float) $unit->general_rent,
                'due_date'              => (int) ($unit->monthly_due_day ?: 5),
                'security_deposit_type' => (int) $unit->security_deposit_type,
                'security_deposit'      => (float) $unit->security_deposit,
                'late_fee_type'         => (int) $unit->late_fee_type,
                'late_fee'              => (float) $unit->late_fee,
                'incident_receipt'      => (float) ($unit->incident_receipt ?? 0),
            ], true, null, true, (string) (optional($owner)->instant_book_first_month ?: 'prorate'));

            return ['booked' => true, 'reason' => null];
        } catch (\Throwable $e) {
            Log::warning('Instant book fell back to manual', ['application_id' => $app->id, 'error' => $e->getMessage()]);
            return $this->manual($e->getMessage());
        }
    }

    /** @return array{booked:bool, reason:string} */
    private function manual(string $reason): array
    {
        return ['booked' => false, 'reason' => $reason];
    }

    private function owner(int $ownerId): ?Owner
    {
        try {
            return Owner::where('user_id', $ownerId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function check(string $key, string $label, bool $ok, bool $required, string $hint, ?string $url, ?string $cta): array
    {
        return compact('key', 'label', 'ok', 'required', 'hint', 'url', 'cta');
    }

    private function url(string $route): ?string
    {
        try {
            return route($route);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
