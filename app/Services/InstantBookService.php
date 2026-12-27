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
            $payment['url'] = $this->url('owner.setting.gateway.index');
            if (empty($rail['saved'])) {
                // Nothing saved yet → the quick inline Till/Paybill form.
                $payment['inline'] = 'mpesa';
                $payment['cta'] = __('Set up M-Pesa');
            } else {
                // Saved but switched off → it's a switch in Settings, not a second setup.
                $payment['cta'] = __('Open Settings');
            }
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

        // A website sign-up waiting for its check: shown only then, so nobody else sees a new line.
        if (! app(OwnerPublicCheck::class)->isPublic($ownerId)) {
            $checks[] = $this->check('public_check', __('Checked by our team'), false, true,
                __('Every new landlord is checked before strangers can book and pay. Usually within a few hours; nothing for you to do.'),
                null, null) + ['waiting' => true]; // ours to do, not the owner's: shown as waiting, not as a mistake
        }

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
     * Can this owner receive the move-in payment? Mirrors what checkout actually needs, and says
     * WHICH account (or exactly what's off) so the owner can confirm it at a glance.
     *  - Transaction plan → the platform collection account (`platform` = true; their own M-Pesa,
     *    if saved, isn't used on this plan).
     *  - Otherwise → their M-Pesa gateway switched ON + at least one Till/Paybill entry set Active
     *    (both are switches on Settings → Gateway).
     *
     * @return array{ok:bool, hint:string, platform:bool, account:?string}
     */
    public function paymentRail(int $ownerId, ?int $propertyId = null): array
    {
        try {
            // SAME source checkout uses to route the money (latest active package row — a lapsed plan
            // still routes by it), so this check can never disagree with where the payment goes.
            $plan = app(\App\Centresidence\Services\PaymentModeService::class)->currentMode($ownerId);
            $accounts = Schema::hasTable('mpesa_accounts')
                ? \App\Models\MpesaAccount::where('owner_user_id', $ownerId)->orderByDesc('status')->orderBy('id')->get()
                : collect();

            if ($plan === 'transaction') {
                $ok = (bool) getOption('centresidence_rent_mpesa_account_id');
                $own = $accounts->isNotEmpty()
                    ? ' ' . __('(Your own M-Pesa — :acc — isn\'t used on the Transaction plan.)', ['acc' => self::accountLabel($accounts->first())])
                    : '';
                return ['ok' => $ok, 'platform' => true, 'account' => null, 'hint' => ($ok
                    ? __('Transaction plan: payments go to your Centresidence wallet.')
                    : __('Transaction plan: payment collection isn\'t switched on yet — please contact support.')) . $own];
            }

            $gatewayOn = Schema::hasTable('gateways') && \App\Models\Gateway::where('owner_user_id', $ownerId)
                ->where('slug', 'mpesa')->where('status', ACTIVE)->exists();
            $active = $accounts->firstWhere('status', ACTIVE);

            // Per property: the account checkout will actually use for it (MpesaAccountResolver —
            // specific beats All properties). A property no active account covers can't take M-Pesa.
            if ($gatewayOn && $active && $propertyId) {
                $acc = app(MpesaAccountResolver::class)->resolve($ownerId, $propertyId);
                if (! $acc) {
                    $name = optional(Property::find($propertyId))->name ?: __('this property');
                    return ['ok' => false, 'platform' => false, 'account' => null, 'saved' => true,
                        'hint' => __('No active M-Pesa account covers :property. In Settings → Gateway → M-Pesa, set an account to All properties or add :property to one.', ['property' => $name])];
                }
                $label = $acc->payingToLabel();
                return ['ok' => true, 'platform' => false, 'account' => $label,
                    'hint' => __('Payments go straight to your M-Pesa: :acc.', ['acc' => $label])];
            }
            if ($gatewayOn && $active) {
                $label = self::accountLabel($active);
                $uncovered = app(MpesaAccountResolver::class)->coverage($ownerId)['uncovered'];
                $gap = $uncovered->isNotEmpty()
                    ? ' ' . __('No account covers :list yet, so instant booking can\'t be switched on there.', ['list' => MpesaAccountResolver::shortList($uncovered)])
                    : '';
                return ['ok' => true, 'platform' => false, 'account' => $label,
                    'hint' => ($accounts->where('status', ACTIVE)->count() > 1
                        ? __('Payments go straight to your M-Pesa accounts, each for the properties you set.')
                        : __('Payments go straight to your M-Pesa: :acc.', ['acc' => $label])) . $gap];
            }
            if ($accounts->isEmpty()) {
                $hint = __('Add your M-Pesa Till or Paybill so tenants can pay you.');
            } elseif (! $active) {
                $hint = __('Your M-Pesa (:acc) is saved but switched off. Turn it on in Settings → Gateway.', ['acc' => self::accountLabel($accounts->first())]);
            } else {
                $hint = __('Your M-Pesa (:acc) is saved, but M-Pesa payments are switched off. Turn M-Pesa on in Settings → Gateway.', ['acc' => self::accountLabel($active)]);
            }
            return ['ok' => false, 'platform' => false, 'account' => null, 'hint' => $hint, 'saved' => $accounts->isNotEmpty()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'platform' => false, 'account' => null, 'hint' => __('We couldn’t check your payment setup.')];
        }
    }

    /** "Till 5203988" / "Paybill 400200 · Acc 1234" — what the owner typed, read back to them. */
    public static function accountLabel($a): string
    {
        if (! $a) {
            return '';
        }
        return $a instanceof \App\Models\MpesaAccount ? $a->payingToLabel() : '';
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
        if ($on && ! ($rail = $this->paymentRail($ownerId, $propertyId))['ok']) {
            throw new \RuntimeException($rail['hint']);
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
    /**
     * Should the public pages ADVERTISE instant booking for this property? The property's switch is
     * on AND its owner isn't paused (a paused owner never auto-books, so promising it would be false).
     */
    public static function advertised(int $propertyId): bool
    {
        $p = Property::query()->where('id', $propertyId)->first(['id', 'owner_user_id', 'instant_book']);
        return $p && $p->instant_book && ! app(OwnerStandingService::class)->isPaused((int) $p->owner_user_id)
            && app(OwnerPublicCheck::class)->isPublic((int) $p->owner_user_id);
    }

    public function attempt(HouseHuntApplication $app): array
    {
        try {
            $unit = PropertyUnit::with('property')->find($app->property_unit_id);
            $property = $unit?->property;
            if (! $property || ! $property->instant_book) {
                return ['booked' => false, 'reason' => null];
            }
            $ownerId = (int) $property->owner_user_id;

            // Not checked yet (website sign-up): never take a stranger's move-in money (OwnerPublicCheck).
            if (! app(OwnerPublicCheck::class)->isPublic($ownerId)) {
                return ['booked' => false, 'reason' => __('Your account is waiting for our team\'s check; instant booking starts after it.')];
            }

            // A paused owner never auto-books — not even with agreement credits left. The application
            // waits as PENDING (locked) and the owner books it by hand after renewing.
            if (app(OwnerStandingService::class)->isPaused($ownerId)) {
                return $this->manual(__('your account is paused'));
            }

            $ready = $this->readiness($ownerId);
            if (! $ready['ready']) {
                $missing = collect($ready['checks'])->where('required', true)->where('ok', false)->pluck('label')->implode(', ');
                return $this->manual(__('instant booking is paused — setup incomplete: :missing', ['missing' => $missing]));
            }
            $rail = $this->paymentRail($ownerId, (int) $property->id);
            if (! $rail['ok']) {
                return $this->manual($rail['hint']);
            }
            if ((float) $unit->general_rent <= 0) {
                return $this->manual(__('this unit has no rent set'));
            }
            if (! $this->agreementsCanSend($ownerId)) {
                return $this->manual(__('you are out of agreements this month — top up to keep instant booking running'));
            }
            // Soft hold: the owner is waiting for someone they added to confirm this unit. Only the owner
            // may decide to give it to someone else (approving warns them), never an automatic booking.
            if (app(AccountClaimService::class)->heldClaimForUnit((int) $unit->id, $ownerId)) {
                return $this->manual(__('this unit is waiting for a tenant you added to confirm'));
            }

            // ACCOUNT-TAKEOVER GUARD: only book onto an account the applicant PROVED is theirs: they were
            // logged into it and applied with its email, or they confirmed through the link sent to the
            // account's own email and phone (account_confirmed_at). A guest whose email OR phone belongs to
            // an account waits for that confirmation (AccountClaimService); it books itself once confirmed.
            if ($app->user_id) {
                $u = User::find($app->user_id);
                if (! $u || (! $app->account_confirmed_at && strcasecmp((string) $u->email, (string) $app->email) !== 0)) {
                    return $this->manual(__('the applicant applied with an email that is not their account email'));
                }
            } elseif (app(AccountClaimService::class)->matchAccounts($app->email, $app->contact_number)->isNotEmpty()) {
                return $this->manual(__('the applicant already has an account, so they must confirm it’s them before booking'));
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
