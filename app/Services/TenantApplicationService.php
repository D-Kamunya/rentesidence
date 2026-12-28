<?php

namespace App\Services;

use App\Exceptions\AccountConfirmationRequired;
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
 *          tenant signs (or owner "signed on paper") ─► afterSignature():
 *              require_payment ─► AWAITING_PAYMENT (move-in invoice: deposit + first rent, pay link,
 *                                 unit Reserved for the payment window)
 *              otherwise        ─► activate()
 *          tenant declines ─► owner told → resend or drop
 *      approve, no agreement, require_payment ─► AWAITING_PAYMENT straight away
 *      approve, no agreement, no payment      ─► ACTIVE immediately (the original behaviour)
 *   AWAITING_PAYMENT ── move-in invoice PAID (any route — STK, cash, owner mark-paid; Invoice model
 *      hook → onInvoicePaid) ─► activate(): unit re-checked → ACTIVE, application ACCEPTED, rent recurring on.
 *      owner "Move in without payment" ─► activate() (invoice stays open for the tenant to pay).
 *   drop ─► reject notice + remove; a DRAFT tenancy, its UNPAID move-in invoice and an account WE
 *           created are cleaned up; a pre-existing person is never deleted; a PAID booking can't be dropped.
 *
 * PAYMENT, not the signature, secures the unit (auto-booking G1).
 *
 * MONEY SAFETY: a DRAFT tenant is invisible to recurring invoicing + reminders (GenerateInvoice,
 * ensureUnitRecurringSetting and ReminderInvoice only touch ACTIVE tenants). The only invoice a draft
 * carries is the move-in invoice, which takes its first rent period so activation never double-bills.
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

    /** How long the unit stays Reserved once the move-in invoice is out (the payment window). */
    public function paymentDays(): int
    {
        return max(1, (int) getOption('application_payment_days', 3));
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
     * With $requirePayment the tenancy only activates once the move-in invoice (deposit + first rent,
     * $firstMonth 'prorate'|'full') is paid — raised after signing, or at once when no agreement.
     *
     * @return array{tenant:Tenant, awaiting:bool, stage:string, agreement:?Agreement}
     */
    public function approve(int $ownerId, int $applicationId, array $terms, bool $requireAgreement, ?int $templateId = null, bool $requirePayment = false, string $firstMonth = 'prorate'): array
    {
        $agreements = app(AgreementService::class);
        $autoPassword = null;
        $user = null;
        $firstMonth = $firstMonth === 'full' ? 'full' : 'prorate';

        if ($requireAgreement && ! $this->agreementsAvailable()) {
            throw new \RuntimeException(__('Agreements are not available on this account. Untick "Require signed agreement" to assign directly.'));
        }

        try {
        $result = DB::transaction(function () use ($ownerId, $applicationId, $terms, $requireAgreement, $templateId, $requirePayment, $firstMonth, $agreements, &$autoPassword, &$user) {
            $app = $this->forOwner($ownerId, $applicationId, [HOUSE_HUNT_APPLICATION_PENDING], true);

            // The unit must be the owner's; property is DERIVED from the unit (never trusted separately).
            // Row-lock the UNIT: two approvals for the same unit (two instant bookings arriving
            // together) run one after the other, so the second sees the first's hold and is refused —
            // instead of both reserving and each hold blocking the other's payment.
            $unit = PropertyUnit::with('property')
                ->whereHas('property', fn ($q) => $q->where('owner_user_id', $ownerId))
                ->lockForUpdate()
                ->findOrFail($terms['unit_id']);

            $this->assertUnitFree($unit, $app->id);
            // Soft hold: approving is the owner giving a held unit to this applicant (the card warned them),
            // so the request waiting on it is withdrawn. Inside the transaction: undone if approval fails.
            app(AccountClaimService::class)->releaseUnitHold((int) $unit->id, (int) $ownerId);

            // NB: the old `!getOwnerLimit(...) > 0` only tripped at exactly 0 (precedence) — match `< 1`.
            // Owner passed explicitly: instant-book approves with the APPLICANT (or a guest) logged in.
            if (getOwnerLimit(RULES_TENANT, $ownerId) < 1) {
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
            // DRAFT until signed and/or paid — never recurring-invoiced (see class docblock).
            $tenant->status = ($requireAgreement || $requirePayment) ? TENANT_STATUS_DRAFT : TENANT_STATUS_ACTIVE;
            $tenant->save();

            $details                       = new TenantDetails();
            $details->tenant_id            = $tenant->id;
            $details->permanent_address    = $app->permanent_address;
            $details->permanent_country_id = $app->permanent_country_id;
            $details->permanent_state_id   = $app->permanent_state_id;
            $details->permanent_city_id    = $app->permanent_city_id;
            $details->permanent_zip_code   = $app->permanent_zip_code;
            $details->save();

            $app->tenant_id        = $tenant->id;
            $app->created_user_id  = $createdUser ? $user->id : null;
            $app->approved_at      = now();
            $app->require_payment  = $requirePayment;
            $app->first_month_mode = $firstMonth;
            // The hold sits on the unit actually OFFERED (owner may have picked a different one).
            $app->property_unit_id = $unit->id;

            $agreement = null;
            $moveIn    = null;
            if ($requireAgreement) {
                $stage                = 'signature';
                $app->status          = HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE;
                $app->hold_expires_at = now()->addDays($this->holdDays());
                $app->save();
                // Last fallible step — its own transaction nests as a savepoint, so a failed
                // send (race on credits) rolls the whole approval back.
                // No generic "new agreement" email — notifyApplicantToSign() below is the ONE email
                // about it (approval + hold date + sign button). In-app + SMS still go from send().
                $agreement = $agreements->send($ownerId, $templateId, $user->id, false, false);
                $app->agreement_id = $agreement->id;
            } elseif ($requirePayment) {
                $stage  = 'payment';
                $moveIn = $this->raiseMoveInInvoice($app, $tenant);
            } else {
                $stage       = 'active';
                $app->status = HOUSE_HUNT_APPLICATION_ACCEPTED;
            }
            $app->save();

            return ['tenant' => $tenant, 'stage' => $stage, 'agreement' => $agreement, 'unit' => $unit, 'app' => $app, 'moveIn' => $moveIn];
        });
        } catch (AccountConfirmationRequired $e) {
            // Rolled back: nothing was made. Ask the account's holder (outside the transaction, so it sticks).
            throw $this->confirmationNeeded($ownerId, $applicationId, $e->account);
        }

        // ── After commit: notifications + rent automation ───────────────────────
        // Credentials for a BRAND-NEW account — never gated behind send_email_status (a password the
        // tenant can't receive = a locked-out tenant). See [[tenant-credentials-onboarding]].
        if ($autoPassword) {
            \App\Jobs\SendTenantCredentialsJob::dispatch($user->id, $autoPassword, 'both');
            \App\Services\Sms\SmsCreditsService::warnIfExhausted($ownerId, ! empty($user->contact_number));
        }

        if ($result['stage'] === 'signature') {
            $this->notifyApplicantToSign($result['app'], $user, $result['unit']);
        } elseif ($result['stage'] === 'payment') {
            $this->notifyApplicantToPay($result['app'], $user, $result['unit'], $result['moveIn']);
        } else {
            app(InvoiceRecurringService::class)->ensureUnitRecurringSetting($result['tenant'], true);
            $this->sendTenancyConfirmed($ownerId, $user, $result['unit'], $result['tenant']);
        }

        return [
            'tenant'    => $result['tenant'],
            'awaiting'  => $result['stage'] !== 'active',
            'stage'     => $result['stage'],
            'agreement' => $result['agreement'],
        ];
    }

    /* ─────────────────────────────── Payment stage ──────────────────────── */

    /**
     * Raise the move-in invoice for the application's DRAFT tenancy and put the application into
     * AWAITING_PAYMENT with the payment-window hold. Call INSIDE a transaction holding the app row.
     * Idempotent: an existing move-in invoice is reused, never duplicated.
     *
     * @return array{invoice:Invoice, rent:float, deposit:float}
     */
    private function raiseMoveInInvoice(HouseHuntApplication $app, Tenant $tenant): array
    {
        $existing = $app->move_in_invoice_id ? Invoice::find($app->move_in_invoice_id) : null;
        if ($existing) {
            $deposit = (float) $existing->invoiceItems()
                ->whereHas('invoiceType', fn ($q) => $q->whereRaw('LOWER(name) = ?', [strtolower(DepositService::DEPOSIT_TYPE_NAME)]))
                ->sum('amount');
            $moveIn = ['invoice' => $existing, 'rent' => round((float) $existing->amount - $deposit, 2), 'deposit' => $deposit];
        } else {
            $hold   = now()->addDays($this->paymentDays());
            $moveIn = app(InvoiceRecurringService::class)->createMoveInInvoice($tenant, (string) ($app->first_month_mode ?: 'prorate'), $hold);
        }

        $app->move_in_invoice_id = $moveIn['invoice']->id;
        $app->status             = HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT;
        $app->hold_expires_at    = now()->addDays($this->paymentDays());
        $app->save();

        return $moveIn;
    }

    /**
     * After the agreement is signed (or the owner confirms a paper signature): either ask for the
     * move-in payment, or — when the owner didn't require payment — activate straight away.
     *
     * @return array{stage:string, tenant:Tenant}  stage 'payment' | 'active'
     */
    public function afterSignature(int $applicationId, string $via = 'signed'): array
    {
        $app = HouseHuntApplication::findOrFail($applicationId);
        if (! $app->require_payment) {
            return ['stage' => 'active', 'tenant' => $this->activate($applicationId, $via)];
        }

        $done = DB::transaction(function () use ($applicationId) {
            $app = HouseHuntApplication::with('propertyUnit.property')->lockForUpdate()->findOrFail($applicationId);
            $tenant = $app->tenant_id ? Tenant::lockForUpdate()->find($app->tenant_id) : null;
            if (! $tenant || (int) $tenant->status !== TENANT_STATUS_DRAFT) {
                throw new \RuntimeException(__('The draft tenancy for this application no longer exists.'));
            }
            if ($app->isAwaitingPayment()) {
                return ['app' => $app, 'tenant' => $tenant, 'moveIn' => null]; // already asked — idempotent
            }
            if (! $app->isAwaitingSignature()) {
                throw new \RuntimeException(__('This application is not awaiting a signature.'));
            }
            // The signing hold may have lapsed and someone else been approved meanwhile — re-check.
            $this->assertUnitFree(PropertyUnit::findOrFail($tenant->unit_id), $app->id, $tenant->id);

            return ['app' => $app, 'tenant' => $tenant, 'moveIn' => $this->raiseMoveInInvoice($app, $tenant)];
        });

        if ($done['moveIn']) {
            $app    = $done['app'];
            $user   = User::find($done['tenant']->user_id);
            $unit   = $app->propertyUnit;
            $name   = $user ? trim($user->first_name . ' ' . $user->last_name) : __('The applicant');

            if ($via === 'owner' && $app->agreement_id) {
                $agr = Agreement::find($app->agreement_id);
                if ($agr && ! $agr->isSigned()) {
                    $agr->logEvent(\App\Models\AgreementSignatureEvent::EVENT_OWNER_ACTIVATED, [
                        'note' => 'Owner moved this application to the payment stage before the agreement was e-signed (e.g. signed on paper).',
                    ]);
                }
            }
            if ($user && $unit) {
                $this->notifyApplicantToPay($app, $user, $unit, $done['moveIn']);
            }
            if ($via === 'signed' && $unit) {
                $this->notifyOwner((int) $done['tenant']->owner_user_id,
                    __('Agreement signed — awaiting the move-in payment'),
                    __(':name signed the agreement for :unit. They have been sent the move-in invoice (:amount). The tenancy activates the moment it is paid.', [
                        'name' => $name, 'unit' => $this->unitLabel($unit), 'amount' => $this->money($done['moveIn']['invoice']->amount),
                    ]),
                    route('owner.tenant.applications.index'),
                    __('View the application'),
                    __(':app: :name signed the agreement for :unit. Move-in invoice of :amount sent — the tenancy activates when it is paid.', [
                        'app' => $this->appName(), 'name' => $name, 'unit' => $this->unitLabel($unit), 'amount' => $this->money($done['moveIn']['invoice']->amount),
                    ]));
            }
        }

        return ['stage' => 'payment', 'tenant' => $done['tenant']];
    }

    /**
     * Invoice hook (Invoice model, after commit): a move-in invoice was PAID → activate the tenancy.
     * Runs for every route that marks an invoice paid. Never throws into the payment flow.
     */
    public function onInvoicePaid(int $invoiceId): void
    {
        try {
            $app = HouseHuntApplication::where('move_in_invoice_id', $invoiceId)->first();
        } catch (\Throwable $e) {
            return; // e.g. migration not yet run — payments must never break
        }
        if (! $app || ! $app->isAwaitingPayment()) {
            return;
        }

        if (! $app->paid_at) {
            $app->paid_at = now();
            $app->save();
        }

        try {
            $this->activate($app->id, 'paid');
        } catch (\Throwable $e) {
            // Money is in but the unit can't be handed over (e.g. the hold lapsed and someone else
            // moved in). Never silent: owner + platform admins are told — a refund may be due.
            Log::error('Move-in invoice paid but activation failed', ['application_id' => $app->id, 'invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
            $name = trim($app->first_name . ' ' . $app->last_name);
            $this->notifyOwner((int) optional($app->propertyUnit?->property)->owner_user_id,
                __('Move-in payment received — action needed'),
                __(':name paid the move-in invoice, but the tenancy could not be activated: :reason Activate it if the unit is free, otherwise refund them.', [
                    'name' => $name, 'reason' => $e->getMessage(),
                ]),
                route('owner.tenant.applications.index'),
                __('Review the application'),
                __(':app: :name paid the move-in invoice but the tenancy could not activate. Open Tenant Applications to resolve it.', [
                    'app' => $this->appName(), 'name' => $name,
                ]));
            try {
                $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? 0);
                foreach (User::where('role', USER_ROLE_ADMIN)->pluck('id') as $adminId) {
                    addNotification(__('Paid booking could not activate'),
                        __('Application #:id: move-in invoice #:inv was paid but activation failed (:reason). A refund may be due.', [
                            'id' => $app->id, 'inv' => $invoiceId, 'reason' => $e->getMessage(),
                        ]), null, null, $adminId, $sender ?: $adminId);
                }
            } catch (\Throwable $ignored) {
            }
        }
    }

    /**
     * Pre-payment guard for checkout: a reason to REFUSE paying this invoice, or null. Only move-in
     * invoices of a live booking are checked — stops someone paying for a unit that has since gone
     * to another applicant (their hold lapsed). Any other invoice → null (unaffected).
     */
    public function moveInPaymentBlocker(Invoice $invoice): ?string
    {
        try {
            $app = HouseHuntApplication::where('move_in_invoice_id', $invoice->id)->first();
        } catch (\Throwable $e) {
            return null;
        }
        if (! $app || (int) $app->status === HOUSE_HUNT_APPLICATION_ACCEPTED) {
            return null; // not a booking, or already a live tenancy → an ordinary invoice now
        }
        if (! $app->isAwaitingPayment()) {
            return __('This booking is no longer active, so it can’t be paid. You have not been charged.');
        }
        try {
            $unit = PropertyUnit::findOrFail($app->property_unit_id);
            $this->assertUnitFree($unit, $app->id, $app->tenant_id ? (int) $app->tenant_id : null);
        } catch (\Throwable $e) {
            return __('Sorry — this unit is no longer available, so the payment can’t go through. You have not been charged. Please contact the landlord.');
        }
        return null;
    }

    /**
     * The open booking (approved, waiting on the agreement signature or the move-in payment) that a tenancy
     * belongs to, or null. Its draft tenancy and move-in invoice are the booking's: managed from Tenant
     * Applications, where dropping it removes both.
     */
    public function openBookingForTenancy(int $tenantId): ?HouseHuntApplication
    {
        try {
            return HouseHuntApplication::where('tenant_id', $tenantId)
                ->whereIn('status', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
                ->latest('id')->first();
        } catch (\Throwable $e) {
            return null; // e.g. schema without applications
        }
    }

    /**
     * Why a unit can't be given to a tenancy (Add Tenant, transfer): it has an open booking for someone
     * else, held or lapsed. Null when free. User 2026-12-28: a unit went to a second tenancy while a
     * booking still held it, so its move-in invoice and the new rent were both left open.
     */
    public function openBookingOnUnitMessage(int $unitId, ?int $exceptTenantId = null): ?string
    {
        if ($unitId <= 0) {
            return null;
        }
        try {
            $app = HouseHuntApplication::where('property_unit_id', $unitId)
                ->whereIn('status', [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT])
                ->when($exceptTenantId, fn ($q) => $q->where(fn ($w) => $w->whereNull('tenant_id')->orWhere('tenant_id', '!=', $exceptTenantId)))
                ->latest('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
        if (! $app) {
            return null;
        }

        return __('This unit has an open booking for :name, waiting on their :step. Drop it in Tenant Applications first (that also cancels its move-in invoice), or choose another unit.', [
            'name' => trim($app->first_name . ' ' . $app->last_name) ?: __('an applicant'),
            'step' => $app->isAwaitingPayment() ? __('move-in payment') : __('agreement signature'),
        ]);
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
     * Whose account the tenancy goes on (claim with consent, ledger 2026-12-28).
     *
     *  - The applicant applied LOGGED IN, or confirmed through the link sent to the account's own email and
     *    phone (both set user_id): that account, if it may be a tenant here (a tenant, with no live tenancy
     *    with another landlord). A moved-out tenant of another landlord is allowed now: they proved it's them.
     *  - Otherwise the typed email or phone belongs to an account → AccountConfirmationRequired (the caller
     *    asks its holder to confirm). Two different accounts → refused. Neither → a brand-new account.
     *
     * An existing account's name, email and phone are NEVER changed from an application: the phone is
     * where "resend login details" sends a new password. Before 2026-12-28 a guest applying with someone
     * else's email got that account linked and its phone replaced by theirs (account takeover).
     *
     * @return array{0:User, 1:?string, 2:bool}  [user, autoPassword|null, createdNew]
     */
    private function resolveApplicantUser(HouseHuntApplication $app, int $ownerId): array
    {
        $claims = app(AccountClaimService::class);

        if ($app->user_id) {
            $user = User::withTrashed()->find($app->user_id);
            if (! $user) {
                throw new \RuntimeException(__('The applicant’s account no longer exists. Ask them to apply again.'));
            }
            if ($reason = $claims->notLinkableReason($user, $ownerId)) {
                throw new \RuntimeException($reason);
            }
            $ownTenant = $claims->ownedBy($user, $ownerId);
            if ($user->trashed()) {
                $user->restore();
            }
            $user->owner_user_id = $ownerId;
            $user->status        = ACTIVE;
            $user->save();
            if (! $ownTenant) {
                $claims->recordLink($user, $ownerId, (int) $app->id);
            }

            return [$user, null, false];
        }

        $matches = $claims->matchAccounts($app->email, $app->contact_number);
        if ($matches->count() > 1) {
            throw new \RuntimeException(__('This applicant’s email and phone number belong to two different accounts. Ask them to sign in and apply again from their own account.'));
        }
        if ($matches->count() === 1) {
            throw new AccountConfirmationRequired($matches->first());
        }

        $autoPassword = Str::random(12);
        $user = new User();
        $user->password = Hash::make($autoPassword);
        // Force a password change on first login — same rule as an owner-created tenant.
        $user->must_change_password = 1;
        $user->first_name     = $app->first_name;
        $user->last_name      = $app->last_name;
        $user->email          = $app->email;
        $user->contact_number = $app->contact_number;
        $user->role           = USER_ROLE_TENANT;
        $user->status         = ACTIVE;
        $user->owner_user_id  = $ownerId;
        $user->save();

        return [$user, $autoPassword, true];
    }

    /**
     * The applicant's details belong to an account they haven't proved is theirs: ask its holder (unless it
     * can't be linked at all) and tell the landlord what happens next. Called after the approval rolled back.
     */
    private function confirmationNeeded(int $ownerId, int $applicationId, User $account): \RuntimeException
    {
        $claims = app(AccountClaimService::class);
        if ($reason = $claims->notLinkableReason($account, $ownerId)) {
            return new \RuntimeException($reason);
        }
        $app = HouseHuntApplication::find($applicationId);
        if (! $app) {
            return new \RuntimeException(__('This application no longer exists.'));
        }
        $r = $claims->requestForApplication($app, $account, $ownerId);

        return new \RuntimeException($r['sent']
            ? __('This applicant already has an account, so they need to confirm it’s them first. We sent a link to the email and phone on that account; you can approve once they confirm.')
            : __('This applicant already has an account, so they need to confirm it’s them first. We couldn’t send the link just now; use "Resend link" on the application later.'));
    }

    /* ─────────────────────────────── Activate ───────────────────────────── */

    /**
     * Turn an in-pipeline application's DRAFT tenancy ACTIVE. Called after signing when no payment
     * is required ($via='signed'), by the move-in invoice being paid ($via='paid'), or by the owner's
     * override ($via='owner'). Idempotent.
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
            if (! $app->isInPipeline()) {
                throw new \RuntimeException(__('This application is not awaiting a signature or payment.'));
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
            app(InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant, true);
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
                } elseif ($via === 'paid') {
                    $this->notifyOwner((int) $tenant->owner_user_id,
                        __('Move-in paid — tenant moved in'),
                        __(':name paid the move-in invoice for :unit. Their tenancy is now active and rent will bill automatically from here.', [
                            'name' => trim($user->first_name . ' ' . $user->last_name), 'unit' => $this->unitLabel($unit),
                        ]),
                        route('owner.tenant.index'),
                        __('View tenants'),
                        __(':app: :name paid the move-in invoice for :unit — tenancy is now active.', [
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
            // Payment required → the move-in invoice goes out; otherwise the tenancy activates now.
            $this->afterSignature($app->id, 'signed');
        } catch (\Throwable $e) {
            Log::warning('Application agreement signed but the next step failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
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

    /** Currency-formatted amount for notices — never lets a formatting lookup break the pipeline. */
    private function money($amount): string
    {
        try {
            return (string) currencyPrice((float) $amount);
        } catch (\Throwable $e) {
            return 'KES ' . number_format((float) $amount, 2);
        }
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
            $app = $this->forOwner($ownerId, $applicationId,
                [HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT], true);
            $this->assertUnitFree(PropertyUnit::findOrFail($app->property_unit_id), $app->id, $app->tenant_id);
            $app->hold_expires_at = now()->addDays($app->isAwaitingPayment() ? $this->paymentDays() : $this->holdDays());
            $app->save();

            // Keep the move-in invoice's due date + pay link in step with the renewed hold.
            if ($app->isAwaitingPayment() && $app->move_in_invoice_id) {
                $inv = Invoice::find($app->move_in_invoice_id);
                if ($inv && (int) $inv->status !== INVOICE_STATUS_PAID) {
                    $inv->due_date = $app->hold_expires_at->copy()->endOfDay();
                    $inv->payment_token_expires_at = invoicePayTokenExpiry($inv->due_date);
                    $inv->save();
                }
            }
            return $app;
        });
    }

    /**
     * Reject + remove. For an approved-not-signed application also cancels the agreement and
     * discards the DRAFT tenancy. The account always stays (an owner never deletes one); a person who
     * brought their own is detached back to standalone.
     */
    public function drop(int $ownerId, int $applicationId): void
    {
        $app = DB::transaction(function () use ($ownerId, $applicationId) {
            $app = $this->forOwner($ownerId, $applicationId,
                [HOUSE_HUNT_APPLICATION_PENDING, HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE, HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT], true);

            if ($app->isInPipeline()) {
                // A PAID booking is the tenant's money — never silently discarded with the application.
                $moveIn = $app->move_in_invoice_id ? Invoice::find($app->move_in_invoice_id) : null;
                if ($moveIn && (int) $moveIn->status === INVOICE_STATUS_PAID) {
                    throw new \RuntimeException(__('This applicant has already paid the move-in invoice. Move them in, or refund them before dropping the application.'));
                }
                // A prompt still being confirmed (up to a day when its callback is lost), or a lost payment to the
                // platform's account, would land on a deleted invoice: same rule as cash, edit and delete.
                if ($moveIn && ($blocked = app(\App\Services\Payment\InvoicePaymentGuard::class)->blockingMessage($moveIn, true))) {
                    throw new \RuntimeException($blocked);
                }
                // A form submitted seconds ago may not have its prompt reference saved yet — wait it out too.
                if ($moveIn && \App\Models\Order::where('invoice_id', $moveIn->id)
                        ->where('payment_status', ORDER_PAYMENT_STATUS_PENDING)
                        ->where('created_at', '>', now()->subMinutes(10))->exists()) {
                    throw new \RuntimeException(__('The applicant has a payment in progress for this booking. Try again in a few minutes.'));
                }
                if ($moveIn) {
                    \App\Models\InvoiceItem::where('invoice_id', $moveIn->id)->delete();
                    $moveIn->forceDelete();
                }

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

                    // The tenancy goes, the account stays (user 2026-12-28), even one this approval made. A person
                    // who came with their own account goes back to standalone once nothing else of theirs is here.
                    $madeHere = $app->created_user_id && (int) $app->created_user_id === $userId;
                    if (! $madeHere && ! Tenant::where('user_id', $userId)->where('owner_user_id', $ownerId)->exists()) {
                        User::where('id', $userId)->where('owner_user_id', $ownerId)->update(['owner_user_id' => null]);
                    }
                }
            }

            return $app;
        });

        // A confirmation still waiting for this application dies with it (its link stops working).
        app(AccountClaimService::class)->cancelForApplication((int) $app->id);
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
                    ['type' => 'text', 'html' => e($app->require_payment
                        ? __('Good news — your application was approved. The unit is reserved for you until :date. Sign your tenancy agreement in your portal; you will then get a link to pay the move-in amount, and your tenancy starts once it is paid.', [
                            'date' => $app->hold_expires_at->format('d M Y'),
                        ])
                        : __('Good news — your application was approved. The unit is reserved for you until :date. Sign your tenancy agreement in your portal to complete your move-in.', [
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

    /**
     * "Pay to secure your unit" — the ONE notice for the payment stage: email (always — like the sign
     * notice, it's transactional), in-app bell, and an SMS with the instant pay link (owner-funded,
     * like every invoice SMS). Never throws.
     *
     * @param array{invoice:Invoice, rent:float, deposit:float} $moveIn
     */
    private function notifyApplicantToPay(HouseHuntApplication $app, User $user, PropertyUnit $unit, array $moveIn): void
    {
        $invoice = $moveIn['invoice'];
        $url     = route('instant.invoice.pay', ['token' => $invoice->payment_token]);
        $amount  = $this->money($invoice->amount);
        $until   = $app->hold_expires_at ? $app->hold_expires_at->format('d M Y') : '';
        $breakdown = $moveIn['deposit'] > 0
            ? __('That is the security deposit (:deposit) plus your first rent (:rent).', ['deposit' => $this->money($moveIn['deposit']), 'rent' => $this->money($moveIn['rent'])])
            : __('That is your first rent.');

        try {
            // The same line-by-line sum the pay pages show (pro-rated days and the rent ÷ days × days sum).
            $rows = [];
            foreach (\App\Services\PayCard\PayCardService::breakdown($invoice)['lines'] as $line) {
                $rows[] = ['k' => $line['label'] . ($line['note'] ? ' (' . $line['note'] . ')' : ''), 'v' => $this->money($line['amount'])];
            }
            $rows[] = ['k' => __('Total'), 'v' => $amount, 'amount' => true];
            if (mpesaWholeShillings($invoice->amount) != round((float) $invoice->amount, 2)) {
                $rows[] = ['k' => __('By M-Pesa (whole shillings)'), 'v' => 'KES ' . number_format(mpesaWholeShillings($invoice->amount))];
            }
            $this->sendCs([$user->email], __('Pay :amount to secure :unit', ['amount' => $amount, 'unit' => $this->unitLabel($unit)]), [
                'eyebrow' => __('One step left'),
                'title'   => __('Pay to secure :unit', ['unit' => $this->unitLabel($unit)]),
                'blocks'  => [
                    ['type' => 'text', 'html' => e(__('Your move-in payment is :amount. :breakdown The unit is reserved for you until :date — your tenancy starts the moment it is paid.', [
                        'amount' => $amount, 'breakdown' => $breakdown, 'date' => $until,
                    ]))],
                    ['type' => 'panel', 'title' => __('How this is worked out'), 'rows' => $rows],
                    ['type' => 'button', 'label' => __('Pay :amount now', ['amount' => $amount]), 'url' => $url],
                ],
                'footnote' => __('If the reservation lapses before payment, the unit may be offered to someone else.'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Applicant pay-notice email failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }

        try {
            $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $user->id);
            // In-app bell → the in-app checkout; email + SMS keep the instant link (works without signing in).
            addNotification(__('Pay to secure your unit'),
                __('Pay :amount by :date to secure :unit — your tenancy starts the moment it is paid.', ['amount' => $amount, 'date' => $until, 'unit' => $this->unitLabel($unit)]),
                route('tenant.invoice.pay', $invoice->id), null, $user->id, $sender);
        } catch (\Throwable $e) {
            Log::warning('Applicant pay-notice bell failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }

        try {
            if (! empty($user->contact_number)) {
                SendSmsJob::dispatch([$user->contact_number], __(':app: pay :amount by :date to secure :unit. Pay now: :url', [
                    'app' => $this->appName(), 'amount' => $amount, 'date' => $until, 'unit' => $this->unitLabel($unit), 'url' => $url,
                ]), (int) $invoice->owner_user_id);
            }
        } catch (\Throwable $e) {
            Log::warning('Applicant pay-notice SMS failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }
    }

    /** Tenancy-confirmed notice (owner's template if configured) — behind the email toggle. */
    public function sendTenancyConfirmed(int $ownerId, User $user, PropertyUnit $unit, Tenant $tenant): void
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

        // Keep the search going — and grow the standalone tenant base: someone without an account is
        // invited to create a free one (email pre-filled); someone who has one is sent back to search.
        $hasAccount = User::where('email', $app->email)->exists();
        $appName    = getOption('app_name') ?: 'Centresidence';
        $nextUrl    = $hasAccount
            ? route('house.hunt')
            : route('tenant.join', array_filter(['for' => 'moving', 'email' => $app->email]));
        $nextLine   = $hasAccount
            ? __('Your search doesn\'t have to stop here — browse other homes available right now on :app.', ['app' => $appName])
            : __('Your search doesn\'t have to stop here. Create your free :app account to keep looking for your next home.', ['app' => $appName]);
        $nextCta    = $hasAccount ? __('Keep searching') : __('Create your free account');

        try {
            $tpl = EmailTemplate::where('owner_user_id', $ownerId)
                ->where('category', EMAIL_TEMPLATE_APPLICATION_REJECTED)
                ->where('status', ACTIVE)
                ->first();

            if ($tpl) {
                // The owner's own wording, then our short "keep searching" line.
                $content = getEmailTemplate($tpl->body, [
                    '{{applicant_name}}' => $app->first_name . ' ' . $app->last_name,
                    '{{property}}'       => $app->propertyUnit?->property?->name ?? '',
                    '{{unit}}'           => $app->propertyUnit?->unit_name ?? '',
                    '{{app_name}}'       => $appName,
                ]);
                $content .= '<p style="margin-top:18px">' . e($nextLine) . ' <a href="' . e($nextUrl) . '">' . e($nextCta) . ' &rarr;</a></p>';
                (new MailService())->sendCustomizeMail([$app->email], $tpl->subject, $content);
            } else {
                $this->sendCs([$app->email], $appName . ' — ' . __('Application Update'), [
                    'eyebrow' => __('Application update'),
                    'title'   => __('Thank you for applying'),
                    'blocks'  => [
                        ['type' => 'text', 'html' => e(__('Unfortunately your tenancy application has not been successful at this time.'))],
                        ['type' => 'text', 'html' => e($nextLine)],
                        ['type' => 'button', 'label' => $nextCta, 'url' => $nextUrl],
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Rejection notice failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
        }
    }
}
