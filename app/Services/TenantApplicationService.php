<?php

namespace App\Services;

use App\Jobs\SendSmsJob;
use App\Mail\Concerns\SendsCsMail;
use App\Models\Agreement;
use App\Models\EmailTemplate;
use App\Models\HouseHuntApplication;
use App\Models\Invoice;
use App\Models\PropertyUnit;
use App\Models\Tenant;
use App\Models\TenantDetails;
use App\Models\User;
use App\Services\Agreement\AgreementService;
use App\Services\Screening\ScreeningLookupService;
use App\Services\Sms\SmsCreditsService;
use App\Services\SmsMail\MailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The application → tenancy pipeline (vacancy sitting, run F). Screening and agreement e-sign
 * sit INSIDE convert-or-drop:
 *
 *   PENDING ──[screen: owner-clicked, metered, cached]──► approve
 *      approve + "require signed agreement" ─► AWAITING_SIGNATURE  (user + DRAFT tenant, agreement
 *                                              sent, unit Reserved until hold_expires_at)
 *          tenant signs ─► activate(): unit re-checked → ACTIVE, application ACCEPTED, rent recurring on
 *          tenant declines ─► owner told → resend or drop
 *          owner "Activate now" ─► activate() (e.g. a paper agreement)
 *      approve without agreement ─► ACTIVE immediately (the original behaviour)
 *   drop ─► reject notice + remove; a DRAFT tenancy and an account WE created are cleaned up,
 *           a pre-existing person is never deleted.
 *
 * MONEY SAFETY: a DRAFT tenant is invisible to invoicing (GenerateInvoice + ensureUnitRecurringSetting
 * only touch ACTIVE tenants), so nothing is billed until activation.
 */
class TenantApplicationService
{
    use SendsCsMail;

    public function agreementsAvailable(): bool
    {
        return isAddonInstalled('PROTYAGREEMENT') > 0;
    }

    public function holdDays(): int
    {
        return max(1, (int) getOption('application_hold_days', 7));
    }

    /** Owner-scoped lookup. */
    public function forOwner(int $ownerId, int $id, array $statuses, bool $lock = false): HouseHuntApplication
    {
        $q = HouseHuntApplication::with(['propertyUnit.property'])
            ->whereHas('propertyUnit.property', fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('status', $statuses);
        if ($lock) {
            $q->lockForUpdate();
        }
        return $q->findOrFail($id);
    }

    /* ─────────────────────────────── Screen ─────────────────────────────── */

    /**
     * Screen the applicant's phone with the owner's normal (metered) screening. The result is
     * cached on the application so re-opening the card never re-charges.
     *
     * @return array{status:string, lookup:?\App\Models\TenantScreeningLookup, cached:bool}
     */
    public function screen(int $ownerId, HouseHuntApplication $app): array
    {
        if ($app->screened_at && $app->screeningLookup) {
            $lookup = $app->screeningLookup;
            return ['status' => $lookup->billed_as === 'none' ? 'no_record' : 'ok', 'lookup' => $lookup, 'cached' => true];
        }

        $result = app(ScreeningLookupService::class)->screen($ownerId, (string) $app->contact_number);

        $app->screening_lookup_id = $result['lookup']->id;
        $app->screened_at         = now();
        $app->save();

        return ['status' => $result['status'], 'lookup' => $result['lookup'], 'cached' => false];
    }

    /* ─────────────────────────────── Approve ────────────────────────────── */

    /**
     * Convert a pending application. With $requireAgreement the tenancy is created as a DRAFT,
     * the agreement is auto-sent and the unit is held; otherwise the tenant is ACTIVE at once.
     *
     * @return array{tenant:Tenant, awaiting:bool, agreement:?Agreement}
     */
    public function approve(int $ownerId, int $applicationId, array $terms, bool $requireAgreement, ?int $templateId = null): array
    {
        $agreements = app(AgreementService::class);
        $autoPassword = null;
        $user = null;

        if ($requireAgreement && ! $this->agreementsAvailable()) {
            throw new \RuntimeException(__('Agreements are not available on this account. Untick "Require signed agreement" to assign directly.'));
        }

        $result = DB::transaction(function () use ($ownerId, $applicationId, $terms, $requireAgreement, $templateId, $agreements, &$autoPassword, &$user) {
            $app = $this->forOwner($ownerId, $applicationId, [HOUSE_HUNT_APPLICATION_PENDING], true);

            // The unit must be the owner's; property is DERIVED from the unit (never trusted separately).
            $unit = PropertyUnit::with('property')
                ->whereHas('property', fn ($q) => $q->where('owner_user_id', $ownerId))
                ->findOrFail($terms['unit_id']);

            $this->assertUnitFree($unit, $app->id);

            // NB: the old `!getOwnerLimit(...) > 0` only tripped at exactly 0 (precedence) — match `< 1`.
            if (getOwnerLimit(RULES_TENANT) < 1) {
                throw new \RuntimeException(__('Your Tenant Limit is Finished. Choose or Renew Package Plan'));
            }

            // Agreement coverage is checked BEFORE anything is created, so an owner out of
            // agreement credits gets a clear choice instead of a half-made tenancy.
            if ($requireAgreement) {
                $template = $templateId
                    ? $agreements->templateForOwner($ownerId, $templateId)
                    : $agreements->templatesFor($ownerId)->first();
                if (! $template) {
                    throw new \RuntimeException(__('No agreement template found. Set one up under Agreements, or untick "Require signed agreement".'));
                }
                $templateId = $template->id;
                if (! $agreements->sendEligibility($ownerId)['allowed']) {
                    throw new \RuntimeException(__("You've used your free agreements for this month. Top up agreement credits, or untick \"Require signed agreement\" to assign without one."));
                }
            }

            [$user, $autoPassword, $createdUser] = $this->resolveApplicantUser($app, $ownerId);

            $tenant                        = new Tenant();
            $tenant->user_id               = $user->id;
            $tenant->owner_user_id         = $ownerId;
            $tenant->job                   = $app->job;
            $tenant->age                   = $app->age;
            $tenant->family_member         = $app->family_member;
            $tenant->property_id           = $unit->property_id;
            $tenant->unit_id               = $unit->id;
            $tenant->lease_start_date      = $terms['lease_start_date'];
            $tenant->lease_end_date        = $terms['lease_end_date'] ?? null;
            $tenant->general_rent          = $terms['general_rent'];
            $tenant->due_date              = $terms['due_date'];
            // Columns are TYPE_FIXED(0)/TYPE_PERCENTAGE(1) tinyints. The old 'fixed'/'percentage'
            // strings were silently stored as 0 (non-strict MySQL) — a percentage became FIXED.
            $tenant->security_deposit_type = $this->amountType($terms['security_deposit_type'] ?? null);
            $tenant->security_deposit      = $terms['security_deposit'] ?? 0;
            $tenant->late_fee_type         = $this->amountType($terms['late_fee_type'] ?? null);
            $tenant->late_fee              = $terms['late_fee'] ?? 0;
            $tenant->incident_receipt      = $terms['incident_receipt'] ?? 0;
            // DRAFT until signed — never invoiced (see class docblock).
            $tenant->status = $requireAgreement ? TENANT_STATUS_DRAFT : TENANT_STATUS_ACTIVE;
            $tenant->save();

            $details                       = new TenantDetails();
            $details->tenant_id            = $tenant->id;
            $details->permanent_address    = $app->permanent_address;
            $details->permanent_country_id = $app->permanent_country_id;
            $details->permanent_state_id   = $app->permanent_state_id;
            $details->permanent_city_id    = $app->permanent_city_id;
            $details->permanent_zip_code   = $app->permanent_zip_code;
            $details->save();

            $app->tenant_id       = $tenant->id;
            $app->created_user_id = $createdUser ? $user->id : null;
            $app->approved_at     = now();
            // The hold sits on the unit actually OFFERED (owner may have picked a different one).
            $app->property_unit_id = $unit->id;

            $agreement = null;
            if ($requireAgreement) {
                $app->status          = HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE;
                $app->hold_expires_at = now()->addDays($this->holdDays());
                $app->save();
                // Last fallible step — its own transaction nests as a savepoint, so a failed
                // send (race on credits) rolls the whole approval back.
                // No generic "new agreement" email — notifyApplicantToSign() below is the ONE email
                // about it (approval + hold date + sign button). In-app + SMS still go from send().
                $agreement = $agreements->send($ownerId, $templateId, $user->id, false, false);
                $app->agreement_id = $agreement->id;
            } else {
                $app->status = HOUSE_HUNT_APPLICATION_ACCEPTED;
            }
            $app->save();

            return ['tenant' => $tenant, 'awaiting' => $requireAgreement, 'agreement' => $agreement, 'unit' => $unit, 'app' => $app];
        });

        // ── After commit: notifications + rent automation ───────────────────────
        // Credentials for a BRAND-NEW account — never gated behind send_email_status (a password the
        // tenant can't receive = a locked-out tenant). See [[tenant-credentials-onboarding]].
        if ($autoPassword) {
            \App\Jobs\SendTenantCredentialsJob::dispatch($user->id, $autoPassword, 'both');
            \App\Services\Sms\SmsCreditsService::warnIfExhausted($ownerId, ! empty($user->contact_number));
        }

        if ($result['awaiting']) {
            $this->notifyApplicantToSign($result['app'], $user, $result['unit']);
        } else {
            app(InvoiceRecurringService::class)->ensureUnitRecurringSetting($result['tenant']);
            $this->sendTenancyConfirmed($ownerId, $user, $result['unit'], $result['tenant']);
        }

        return ['tenant' => $result['tenant'], 'awaiting' => $result['awaiting'], 'agreement' => $result['agreement']];
    }

    /** 'percentage' / '1' / 1 → TYPE_PERCENTAGE; anything else (incl. empty) → TYPE_FIXED. */
    private function amountType($v): int
    {
        return in_array(strtolower((string) $v), ['percentage', (string) TYPE_PERCENTAGE], true) ? TYPE_PERCENTAGE : TYPE_FIXED;
    }

    /**
     * Refuse if the unit already has an active tenant, or is Reserved for a DIFFERENT applicant.
     */
    private function assertUnitFree(PropertyUnit $unit, int $exceptApplicationId, ?int $exceptTenantId = null): void
    {
        $taken = Tenant::where('unit_id', $unit->id)
            ->where('status', TENANT_STATUS_ACTIVE)
            ->when($exceptTenantId, fn ($q) => $q->where('id', '!=', $exceptTenantId))
            ->exists();
        if ($taken) {
            throw new \RuntimeException(__('This unit is already occupied by an active tenant.'));
        }

        $hold = HouseHuntApplication::where('property_unit_id', $unit->id)
            ->where('id', '!=', $exceptApplicationId)
            ->holdingUnit()
            ->first();
        if ($hold) {
            throw new \RuntimeException(__('This unit is reserved for another approved applicant until :date.', [
                'date' => $hold->hold_expires_at->format('d M Y'),
            ]));
        }
    }

    /**
     * Reuse the applicant's account when that's safe, otherwise mint a new one.
     *
     * @return array{0:User, 1:?string, 2:bool}  [user, autoPassword|null, createdNew]
     */
    private function resolveApplicantUser(HouseHuntApplication $app, int $ownerId): array
    {
        $autoPassword = null;
        $user = $app->user_id ? User::find($app->user_id) : null;
        $user = $user ?: User::where('email', $app->email)->first();

        if (! $user) {
            $autoPassword = Str::random(12);
            $user = new User();
            $user->password = Hash::make($autoPassword);
            // Force a password change on first login — same rule as an owner-created tenant.
            $user->must_change_password = 1;
        } else {
            // SECURITY: never flip an existing owner/admin — or another owner's tenant — into
            // this owner's tenant (account hijack / cross-owner theft via a colliding email/user_id).
            $safeToReuse = $user->role == USER_ROLE_TENANT
                && (is_null($user->owner_user_id) || (int) $user->owner_user_id === $ownerId);
            if (! $safeToReuse) {
                throw new \RuntimeException(__('An account with this email already exists and cannot be assigned as a tenant here.'));
            }
        }

        $created = ! $user->exists;

        $user->first_name     = $app->first_name;
        $user->last_name      = $app->last_name;
        $user->email          = $app->email;
        $user->contact_number = $app->contact_number;
        $user->role           = USER_ROLE_TENANT;
        $user->status         = ACTIVE;
        $user->owner_user_id  = $ownerId;
        $user->save();

        return [$user, $autoPassword, $created];
    }

    /* ─────────────────────────────── Activate ───────────────────────────── */

    /**
     * Turn an AWAITING_SIGNATURE application's DRAFT tenancy ACTIVE. Called by the agreement
     * sign hook ($via='signed') or the owner's "Activate now" ($via='owner'). Idempotent.
     */
    public function activate(int $applicationId, string $via = 'signed'): Tenant
    {
        $done = DB::transaction(function () use ($applicationId) {
            $app = HouseHuntApplication::with('propertyUnit.property')->lockForUpdate()->findOrFail($applicationId);

            $tenant = $app->tenant_id ? Tenant::lockForUpdate()->find($app->tenant_id) : null;
            if (! $tenant) {
                throw new \RuntimeException(__('The draft tenancy for this application no longer exists.'));
            }

            if ((int) $app->status === HOUSE_HUNT_APPLICATION_ACCEPTED) {
                return ['tenant' => $tenant, 'changed' => false, 'app' => $app]; // already done
            }
            if (! $app->isAwaitingSignature()) {
                throw new \RuntimeException(__('This application is not awaiting a signature.'));
            }

            $changed = false;
            if ((int) $tenant->status === TENANT_STATUS_DRAFT) {
                // The hold may have lapsed and someone else moved in meanwhile — re-check.
                $unit = PropertyUnit::findOrFail($tenant->unit_id);
                $this->assertUnitFree($unit, $app->id, $tenant->id);
                $tenant->status = TENANT_STATUS_ACTIVE;
                $tenant->save();
                $changed = true;
            } elseif ((int) $tenant->status !== TENANT_STATUS_ACTIVE) {
                throw new \RuntimeException(__('This tenancy can no longer be activated.'));
            }

            $app->status          = HOUSE_HUNT_APPLICATION_ACCEPTED;
            $app->hold_expires_at = null;
            $app->save();

            return ['tenant' => $tenant, 'changed' => $changed, 'app' => $app];
        });

        $tenant = $done['tenant'];

        // Owner override: the e-agreement stays OPEN (the tenant can still sign it, and keeps being
        // asked to), but the audit trail records that the tenancy started without that signature.
        if ($via === 'owner' && $done['changed'] && $done['app']->agreement_id) {
            $agr = Agreement::find($done['app']->agreement_id);
            if ($agr && ! $agr->isSigned()) {
                $agr->logEvent(\App\Models\AgreementSignatureEvent::EVENT_OWNER_ACTIVATED, [
                    'note' => 'Owner activated the tenancy before this agreement was e-signed (e.g. signed on paper).',
                ]);
            }
        }

        if ($done['changed']) {
            app(InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant);
            $user = User::find($tenant->user_id);
            $unit = PropertyUnit::with('property')->find($tenant->unit_id);
            if ($user && $unit) {
                $this->sendTenancyConfirmed((int) $tenant->owner_user_id, $user, $unit, $tenant);
                if ($via === 'signed') {
                    $this->notifyOwner((int) $tenant->owner_user_id,
                        __('Agreement signed — tenant moved in'),
                        __(':name signed the agreement for :unit. Their tenancy is now active — raise the move-in invoice.', [
                            'name' => trim($user->first_name . ' ' . $user->last_name), 'unit' => $this->unitLabel($unit),
                        ]),
                        route('owner.tenant.index') . '?first_invoice=' . $tenant->id,
                        __('Raise the move-in invoice'),
                        __(':app: :name signed the agreement for :unit — tenancy is now active. Raise the move-in invoice in your dashboard.', [
                            'app' => $this->appName(), 'name' => trim($user->first_name . ' ' . $user->last_name), 'unit' => $this->unitLabel($unit),
                        ]));
                }
            }
        }

        return $tenant;
    }

    /** Agreement hook: the linked application (if any) activates. Never throws into sign(). */
    public function onAgreementSigned(Agreement $agreement): void
    {
        try {
            $app = HouseHuntApplication::where('agreement_id', $agreement->id)->first();
        } catch (\Throwable $e) {
            return; // e.g. migration not yet run — signing must never break
        }
        if (! $app) {
            return;
        }
        try {
            $this->activate($app->id, 'signed');
        } catch (\Throwable $e) {
            Log::warning('Application agreement signed but activation failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
            $this->notifyOwner((int) $agreement->owner_user_id,
                __('Agreement signed — action needed'),
                __(':name signed their agreement, but the tenancy could not be activated: :reason', [
                    'name' => trim($app->first_name . ' ' . $app->last_name), 'reason' => $e->getMessage(),
                ]),
                route('owner.tenant.applications.index'),
                __('Review the application'));
        }
    }

    /** Agreement hook: tell the owner so they can resend or drop. */
    public function onAgreementDeclined(Agreement $agreement): void
    {
        try {
            $app = HouseHuntApplication::where('agreement_id', $agreement->id)->first();
        } catch (\Throwable $e) {
            return;
        }
        if (! $app || ! $app->isAwaitingSignature()) {
            return;
        }
        $this->notifyOwner((int) $agreement->owner_user_id,
            __('Applicant declined the agreement'),
            __(':name declined the agreement:reason You can resend it or drop the application.', [
                'name'   => trim($app->first_name . ' ' . $app->last_name),
                'reason' => $agreement->decline_reason ? ' "' . $agreement->decline_reason . '".' : '.',
            ]),
            route('owner.tenant.applications.index'),
            __('Review the application'),
            __(':app: :name declined the tenancy agreement. Resend it or drop the application under Tenants → Tenant Applications.', [
                'app' => $this->appName(), 'name' => trim($app->first_name . ' ' . $app->last_name),
            ]));
    }

    private function appName(): string
    {
        return getOption('app_name') ?: 'Centresidence';
    }

    /* ─────────────────────── Resend / extend hold / drop ────────────────── */

    /** Send a fresh agreement (after a decline, or a lost one) and renew the hold. */
    public function resendAgreement(int $ownerId, int $applicationId): Agreement
    {
        $agreements = app(AgreementService::class);

        return DB::transaction(function () use ($ownerId, $applicationId, $agreements) {
            $app = $this->forOwner($ownerId, $applicationId, [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE], true);
            $tenant = Tenant::find($app->tenant_id);
            if (! $tenant) {
                throw new \RuntimeException(__('The draft tenancy for this application no longer exists.'));
            }
            if ($app->agreement && $app->agreement->isSigned()) {
                throw new \RuntimeException(__('The agreement is already signed.'));
            }
            $this->assertUnitFree(PropertyUnit::findOrFail($tenant->unit_id), $app->id, $tenant->id);

            $old = $app->agreement;
            $templateId = $old?->agreement_template_id ?: optional($agreements->templatesFor($ownerId)->first())->id;
            if (! $templateId) {
                throw new \RuntimeException(__('No agreement template found.'));
            }

            $new = $agreements->send($ownerId, (int) $templateId, (int) $tenant->user_id);

            if ($old && ! in_array($old->status, [Agreement::STATUS_SIGNED, Agreement::STATUS_DECLINED], true)) {
                $old->status = Agreement::STATUS_CANCELLED;
                $old->save();
            }

            $app->agreement_id    = $new->id;
            $app->hold_expires_at = now()->addDays($this->holdDays());
            $app->save();

            return $new;
        });
    }

    /** Renew a lapsed (or soon-lapsing) hold — refused if the unit was taken meanwhile. */
    public function extendHold(int $ownerId, int $applicationId): HouseHuntApplication
    {
        return DB::transaction(function () use ($ownerId, $applicationId) {
            $app = $this->forOwner($ownerId, $applicationId, [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE], true);
            $this->assertUnitFree(PropertyUnit::findOrFail($app->property_unit_id), $app->id, $app->tenant_id);
            $app->hold_expires_at = now()->addDays($this->holdDays());
            $app->save();
            return $app;
        });
    }

    /**
     * Reject + remove. For an approved-not-signed application also cancels the agreement and
     * discards the DRAFT tenancy; the account is removed ONLY if this flow created it and it has
     * no other footprint. A pre-existing person is detached back to standalone, never deleted.
     */
    public function drop(int $ownerId, int $applicationId): void
    {
        $app = DB::transaction(function () use ($ownerId, $applicationId) {
            $app = $this->forOwner($ownerId, $applicationId,
                [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE], true);

            if ($app->isAwaitingSignature()) {
                if ($app->agreement && ! $app->agreement->isSigned()) {
                    $app->agreement->status = Agreement::STATUS_CANCELLED;
                    $app->agreement->save();
                }

                $tenant = $app->tenant_id ? Tenant::find($app->tenant_id) : null;
                if ($tenant) {
                    if ((int) $tenant->status !== TENANT_STATUS_DRAFT) {
                        throw new \RuntimeException(__('This tenancy is already active — manage it from the Tenants page.'));
                    }
                    $userId = (int) $tenant->user_id;
                    TenantDetails::where('tenant_id', $tenant->id)->delete();
                    $tenant->forceDelete();

                    $remaining = Tenant::withTrashed()->where('user_id', $userId)->pluck('id');
                    // A signed agreement is a legal record — its signer is never deleted.
                    $hasHistory = $remaining->isNotEmpty()
                        || Invoice::whereIn('tenant_id', $remaining)->exists()
                        || Agreement::where('tenant_user_id', $userId)->where('status', Agreement::STATUS_SIGNED)->exists();

                    if ($app->created_user_id && (int) $app->created_user_id === $userId && ! $hasHistory) {
                        Agreement::where('tenant_user_id', $userId)->where('status', '!=', Agreement::STATUS_SIGNED)->delete();
                        User::where('id', $userId)->forceDelete();
                    } elseif (! Tenant::where('user_id', $userId)->where('owner_user_id', $ownerId)->exists()) {
                        // Pre-existing person with no other tenancy here → back to standalone.
                        User::where('id', $userId)->where('owner_user_id', $ownerId)->update(['owner_user_id' => null]);
                    }
                }
            }

            return $app;
        });

        $this->sendRejection($ownerId, $app);
        // Rejected applications have no further purpose — don't retain the PII.
        $app->forceDelete();
    }

    /* ────────────────────────────── Notifications ───────────────────────── */

    private function unitLabel(PropertyUnit $unit): string
    {
        return ($unit->unit_name ?: 'Unit ' . $unit->id) . ($unit->property ? ' · ' . $unit->property->name : '');
    }

    /**
     * SMS the owner from THEIR SMS credits (1 credit; AdvantaSmsService deducts on send). Skipped
     * silently — never charged, never queued as a blocked send — when they have no phone or no
     * credits; in-app + email always go regardless. Never throws.
     */
    public function smsOwner(int $ownerId, string $message): void
    {
        try {
            $owner = User::find($ownerId);
            if (! $owner || empty($owner->contact_number) || SmsCreditsService::balance($ownerId) < 1) {
                return;
            }
            SendSmsJob::dispatch([$owner->contact_number], $message, $ownerId);
        } catch (\Throwable $e) {
            Log::warning('Owner application SMS failed', ['owner' => $ownerId, 'error' => $e->getMessage()]);
        }
    }

    private function notifyOwner(int $ownerId, string $title, string $body, string $url, string $cta, ?string $sms = null): void
    {
        if ($sms !== null) {
            $this->smsOwner($ownerId, $sms);
        }
        try {
            $owner = User::find($ownerId);
            if (! $owner) {
                return;
            }
            // Bell inner-joins sender_id — a null sender is never shown; use a system admin.
            $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $ownerId);
            addNotification($title, $body, $url, null, $ownerId, $sender);
            $this->sendCs([$owner->email], $title, [
                'eyebrow' => __('Tenant application'),
                'title'   => $title,
                'blocks'  => [
                    ['type' => 'text', 'html' => e($body)],
                    ['type' => 'button', 'label' => $cta, 'url' => $url],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Owner application notification failed', ['owner' => $ownerId, 'error' => $e->getMessage()]);
        }
    }

    private function notifyApplicantToSign(HouseHuntApplication $app, User $user, PropertyUnit $unit): void
    {
        try {
            $this->sendCs([$user->email], __('Your application was approved — sign to secure the unit'), [
                'eyebrow' => __('Application approved'),
                'title'   => __('Sign your agreement to secure :unit', ['unit' => $this->unitLabel($unit)]),
                'blocks'  => [
                    ['type' => 'text', 'html' => e(__('Good news — your application was approved. The unit is reserved for you until :date. Sign your tenancy agreement in your portal to complete your move-in.', [
                        'date' => $app->hold_expires_at->format('d M Y'),
                    ]))],
                    ['type' => 'button', 'label' => __('Sign my agreement'), 'url' => route('tenant.agreement.index')],
                ],
                'footnote' => __('New to the portal? Your login details were sent separately.'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Applicant sign-notice failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }
    }

    /** Tenancy-confirmed notice (owner's template if configured) — behind the email toggle. */
    private function sendTenancyConfirmed(int $ownerId, User $user, PropertyUnit $unit, Tenant $tenant): void
    {
        if (getOption('send_email_status', 0) != ACTIVE) {
            return;
        }
        try {
            $mail = new MailService();
            $tpl = EmailTemplate::where('owner_user_id', $ownerId)
                ->where('category', EMAIL_TEMPLATE_TENANT_ASSIGNED)
                ->where('status', ACTIVE)
                ->first();

            if ($tpl) {
                $content = getEmailTemplate($tpl->body, [
                    '{{tenant_name}}' => $user->first_name . ' ' . $user->last_name,
                    '{{property}}'    => $unit->property->name ?? '',
                    '{{unit}}'        => $unit->unit_name ?? $unit->id,
                    '{{rent}}'        => number_format($tenant->general_rent),
                    '{{start_date}}'  => $tenant->lease_start_date,
                    '{{app_name}}'    => getOption('app_name'),
                ]);
                $mail->sendCustomizeMail([$user->email], $tpl->subject, $content);
            } else {
                $mail->sendMail(
                    [$user->email],
                    getOption('app_name') . ' — ' . __('Your Tenancy Has Been Confirmed'),
                    __('Congratulations! Your tenancy application has been approved. You have been assigned to') .
                        ' ' . ($unit->property->name ?? '') . ', ' . ($unit->unit_name ?? 'Unit ' . $unit->id) . '.',
                    $ownerId
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Tenancy-confirmed notice failed', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
        }
    }

    private function sendRejection(int $ownerId, HouseHuntApplication $app): void
    {
        if (getOption('send_email_status', 0) != ACTIVE) {
            return;
        }
        try {
            $mail = new MailService();
            $tpl = EmailTemplate::where('owner_user_id', $ownerId)
                ->where('category', EMAIL_TEMPLATE_APPLICATION_REJECTED)
                ->where('status', ACTIVE)
                ->first();

            if ($tpl) {
                $content = getEmailTemplate($tpl->body, [
                    '{{applicant_name}}' => $app->first_name . ' ' . $app->last_name,
                    '{{property}}'       => $app->propertyUnit?->property?->name ?? '',
                    '{{unit}}'           => $app->propertyUnit?->unit_name ?? '',
                    '{{app_name}}'       => getOption('app_name'),
                ]);
                $mail->sendCustomizeMail([$app->email], $tpl->subject, $content);
            } else {
                $mail->sendMail(
                    [$app->email],
                    getOption('app_name') . ' — ' . __('Application Update'),
                    __('Thank you for your interest. Unfortunately your tenancy application has not been successful at this time.'),
                    $ownerId
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Rejection notice failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }
    }
}
