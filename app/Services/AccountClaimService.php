<?php

namespace App\Services;

use App\Jobs\SendSmsJob;
use App\Mail\LifecycleMail;
use App\Models\AccountClaim;
use App\Models\HouseHuntApplication;
use App\Models\PropertyUnit;
use App\Models\Tenant;
use App\Models\TenantDetails;
use App\Models\User;
use App\Mail\Concerns\SendsCsMail;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Claim with consent (ledger 2026-12-28). An existing tenant account is linked to a landlord only with
 * proof that its HOLDER agrees:
 *   - they were logged in as it (house hunt applied while signed in) → recordLink(), or
 *   - they tapped "Yes, this is me" on a link sent to the email and phone STORED on the account.
 *
 * Why the holder and not the landlord: a landlord (or a stranger on the house-hunt form) typing someone's
 * email or phone proves nothing. Linking gives the landlord the account's name and phone and sends the
 * holder that landlord's bills; before this, a guest applying with another person's email got that
 * person's account linked and its phone replaced, so "resend login details" texted a new password to the
 * applicant (account takeover).
 *
 * The proof equals what "forgot password" already accepts (the account's own inbox or phone), so a
 * confirmation never gives anyone more than they could already get.
 */
class AccountClaimService
{
    use SendsCsMail;

    public const TTL_DAYS = 7;

    /** Messages one account can receive in 24h across all requests: a form can't be used to spam a person. */
    public const MAX_SENDS_PER_DAY = 3;

    /** A landlord can resend one request at most this often. */
    public const RESEND_COOLDOWN_MINUTES = 10;

    private ?bool $hasTable = null;

    /** The table exists (false only in the seconds between pull and migrate). Per instance: tests swap databases. */
    public function ready(): bool
    {
        return $this->hasTable ??= \Illuminate\Support\Facades\Schema::hasTable('account_claims');
    }

    /* ─────────────────────────── Who may be linked ─────────────────────────── */

    /**
     * Accounts behind an email or phone line (deleted ones too: their email still blocks a new account).
     *
     * @return Collection<int, User>  distinct accounts, at most a few
     */
    public function matchAccounts(?string $email, ?string $phone): Collection
    {
        $email = trim((string) $email);
        $found = collect();
        if ($email !== '') {
            $found = $found->merge(User::withTrashed()->where('email', $email)->get());
        }
        if (PhoneNumber::digitVariants($phone)) {
            $found = $found->merge(PhoneNumber::whereLine(User::withTrashed(), $phone)->get());
        }

        return $found->unique('id')->values();
    }

    /**
     * Does this account have a tenancy that is live with ANOTHER landlord (active, or a draft in their
     * pipeline)? Such a person can't be linked here: an account belongs to one landlord at a time
     * (users.owner_user_id), and moving it would break the other landlord's pages.
     */
    public function liveTenancyElsewhere(User $user, int $ownerId): bool
    {
        return Tenant::where('user_id', $user->id)
            ->where('owner_user_id', '!=', $ownerId)
            ->whereIn('status', [TENANT_STATUS_ACTIVE, TENANT_STATUS_DRAFT])
            ->exists();
    }

    /** Why this account can't be linked to $ownerId at all (consent or not), or null when it can. */
    public function notLinkableReason(User $user, int $ownerId): ?string
    {
        if ((int) $user->role !== USER_ROLE_TENANT) {
            return __('This email or phone number belongs to an account that can’t be a tenant. Ask them to use different details.');
        }
        if ($this->liveTenancyElsewhere($user, $ownerId)) {
            return __('This person’s account is still linked to a current tenancy, so it can’t be added here until that tenancy ends.');
        }

        return null;
    }

    /** Has the holder of this account agreed to be this landlord's tenant (by confirming, or by applying logged in)? */
    public function isConsentLinked(int $userId, int $ownerId): bool
    {
        // Before the migration has run (the seconds between pull and migrate) there can be no links yet.
        if (! $this->ready()) {
            return false;
        }
        return AccountClaim::where('user_id', $userId)->where('owner_user_id', $ownerId)
            ->where('status', AccountClaim::STATUS_ACCEPTED)->exists();
    }

    /**
     * The account is the person's; the tenancy is what comes and goes (user decision 2026-12-28). Once an account
     * exists beyond the one tenancy being written (it joined with consent, or it has any other tenancy, past or
     * present, with anyone), its name, email, phone and login are the holder's, never an owner's to change: it is
     * a real person's account with real use. Only an account made for this very tenancy and nothing else (a typo
     * or a changed number fixed by the landlord who made it) is still the owner's to correct.
     */
    public function isPersonsOwnAccount(int $userId, int $ownerId, ?int $tenancyId = null): bool
    {
        if ($this->isConsentLinked($userId, $ownerId)) {
            return true;
        }
        // An account this owner made that nobody ever used (a mistaken entry, a typo'd number) stays theirs to correct.
        if ($this->isNeverUsedAccountOf($userId, $ownerId)) {
            return false;
        }

        return Tenant::withTrashed()->where('user_id', $userId)
            ->when($tenancyId, fn ($q) => $q->whereKeyNot($tenancyId))
            ->exists();
    }

    /** Sign-ins are only recorded (users.last_login_at) from Aug–Sep 2026: an older account with none may still have been used. */
    public const SIGN_IN_TRACKED_FROM = '2026-10-01';

    /**
     * Made by this owner and never used by anyone (user 2026-12-28): never signed in and still on the temporary
     * password, created since sign-ins are recorded, every tenancy (deleted ones too) with this owner, never joined
     * anyone with consent or came from a house-hunt application (the applicant typed those details), and nothing
     * ever paid. Such an account is the owner's typing, not yet a person's: the owner who made it may correct it,
     * so a typo'd phone or email doesn't stay locked on a real person's line.
     */
    public function isNeverUsedAccountOf(int $userId, int $ownerId): bool
    {
        $user = User::withTrashed()->find($userId);
        if (! $user || (int) $user->owner_user_id !== $ownerId || (int) $user->role !== USER_ROLE_TENANT
            || ! empty($user->last_login_at) || (int) $user->must_change_password !== 1
            || ! $user->created_at || $user->created_at->lt(\Carbon\Carbon::parse(self::SIGN_IN_TRACKED_FROM))) {
            return false;
        }
        $tenancies = Tenant::withTrashed()->where('user_id', $userId);
        if ((clone $tenancies)->where(fn ($q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', '!=', $ownerId))->exists()) {
            return false; // another landlord's tenancy, or their own standalone one (made at sign-in)
        }
        if ($this->ready() && AccountClaim::where('user_id', $userId)->where('status', AccountClaim::STATUS_ACCEPTED)->exists()) {
            return false;
        }
        if (HouseHuntApplication::withTrashed()->where(fn ($q) => $q->where('user_id', $userId)->orWhere('created_user_id', $userId))->exists()) {
            return false;
        }

        return ! \App\Models\Invoice::withTrashed()->whereIn('tenant_id', (clone $tenancies)->select('id'))
            ->where('status', INVOICE_STATUS_PAID)->exists();
    }

    /**
     * Record a link proved by logging in (no message). Only for an account this landlord didn't make: their
     * own returning tenant is theirs to manage, as before.
     */
    public function recordLink(User $user, int $ownerId, ?int $applicationId = null): void
    {
        if ($this->isConsentLinked((int) $user->id, $ownerId)) {
            return;
        }
        AccountClaim::create([
            'user_id'                   => $user->id,
            'owner_user_id'             => $ownerId,
            'kind'                      => AccountClaim::KIND_HOUSE_HUNT,
            'house_hunt_application_id' => $applicationId,
            'token_hash'                => AccountClaim::hashToken(Str::random(64)),
            'status'                    => AccountClaim::STATUS_ACCEPTED,
            'responded_at'              => now(),
        ]);
    }

    /** Was this account made by this landlord, or is it their returning tenant? (Then no consent is needed.) */
    public function ownedBy(User $user, int $ownerId): bool
    {
        if ((int) $user->owner_user_id === $ownerId) {
            return true;
        }
        $latest = Tenant::withTrashed()->where('user_id', $user->id)->latest('id')->first();

        return $latest && (int) $latest->owner_user_id === $ownerId;
    }

    /* ─────────────────────────── Requests ─────────────────────────── */

    /**
     * Ask the holder of $target to confirm a house-hunt application is theirs. Idempotent: a live request
     * for the same application is reused (not re-sent).
     *
     * @return array{claim:AccountClaim, sent:bool, created:bool}
     */
    public function requestForApplication(HouseHuntApplication $app, User $target, int $ownerId): array
    {
        $live = AccountClaim::pending()->where('house_hunt_application_id', $app->id)
            ->where('user_id', $target->id)->where('expires_at', '>', now())->first();
        if ($live) {
            return ['claim' => $live, 'sent' => (bool) $live->sent_at, 'created' => false];
        }
        // An older request for this application to a different account (details changed) is void.
        AccountClaim::pending()->where('house_hunt_application_id', $app->id)
            ->update(['status' => AccountClaim::STATUS_CANCELLED, 'responded_at' => now()]);

        $token = Str::random(48);
        $claim = AccountClaim::create([
            'user_id'                   => $target->id,
            'owner_user_id'             => $ownerId,
            'kind'                      => AccountClaim::KIND_HOUSE_HUNT,
            'house_hunt_application_id' => $app->id,
            'token_hash'                => AccountClaim::hashToken($token),
            'status'                    => AccountClaim::STATUS_PENDING,
            'expires_at'                => now()->addDays(self::TTL_DAYS),
        ]);

        return ['claim' => $claim, 'sent' => $this->send($claim, $token), 'created' => true];
    }

    /**
     * Step 1 of Add Tenant matched someone else's account: open (or reuse) a HELD request. Nothing is sent
     * and nothing touches the account: the landlord first finishes the setup (unit, rent, documents, first
     * invoice, all held on this row); finishHold() then sends it. $identity is what the landlord typed.
     * $replaceClaimId: the landlord went back to step 1 and typed someone else, so that held request is void.
     */
    public function holdForOwnerAdd(int $ownerId, User $target, array $identity, ?int $replaceClaimId = null): AccountClaim
    {
        $claim = AccountClaim::pending()->where('kind', AccountClaim::KIND_OWNER_ADD)
            ->where('owner_user_id', $ownerId)->where('user_id', $target->id)->latest('id')->first();

        if ($replaceClaimId && (! $claim || (int) $claim->id !== $replaceClaimId)) {
            $old = AccountClaim::pending()->where('kind', AccountClaim::KIND_OWNER_ADD)
                ->where('owner_user_id', $ownerId)->find($replaceClaimId);
            if ($old) {
                $this->cancel($old);
            }
        }

        if ($claim) {
            $claim->payload = array_merge((array) $claim->payload, $identity);
            if (! $claim->isLive()) {
                // An expired request comes back to life only with a NEW link (sent at the end of the setup).
                $claim->token_hash = AccountClaim::hashToken(Str::random(64));
                $claim->sent_at    = null;
                $claim->expires_at = now()->addDays(self::TTL_DAYS);
            }
            $claim->save();

            return $claim;
        }

        return AccountClaim::create([
            'user_id'       => $target->id,
            'owner_user_id' => $ownerId,
            'kind'          => AccountClaim::KIND_OWNER_ADD,
            'payload'       => $identity,
            'token_hash'    => AccountClaim::hashToken(Str::random(64)), // replaced by the real link when sent
            'status'        => AccountClaim::STATUS_PENDING,
            'expires_at'    => now()->addDays(self::TTL_DAYS),
        ]);
    }

    /**
     * Step 2 for a held request: the unit and terms. The caller has proved the unit is this landlord's and
     * has no active tenant. Another request already holding the unit is a WARNING (soft hold): the landlord
     * may go ahead ($releaseOtherHold), which withdraws that request.
     *
     * @return array{ok:bool, warning:?string}
     */
    public function holdPlacement(AccountClaim $claim, int $propertyId, int $unitId, array $terms, bool $releaseOtherHold): array
    {
        $ownerId = (int) $claim->owner_user_id;
        if ($warning = $this->unitHoldWarning($unitId, $ownerId, (int) $claim->id)) {
            if (! $releaseOtherHold) {
                return ['ok' => false, 'warning' => $warning];
            }
            $this->releaseUnitHold($unitId, $ownerId, (int) $claim->id);
        }

        $payload = (array) $claim->payload;
        $payload['placement'] = array_intersect_key($terms, array_flip(self::PLACEMENT_FIELDS));
        unset($payload['first_invoice']); // chosen for the old unit/rent: asked again at the end
        $claim->payload     = $payload;
        $claim->property_id = $propertyId;
        $claim->unit_id     = $unitId;
        $claim->save();

        return ['ok' => true, 'warning' => null];
    }

    /** The terms step 2 holds (the same columns step 2 writes on a tenancy). */
    public const PLACEMENT_FIELDS = [
        'lease_start_date', 'lease_end_date', 'general_rent', 'security_deposit_type', 'security_deposit',
        'late_fee_type', 'late_fee', 'incident_receipt', 'due_date',
    ];

    /**
     * Step 3 (Save) for a held request: keep the document with the request and send the link. A link sent
     * moments ago (the landlord went back and saved again) is not sent twice.
     *
     * @return array{sent:bool}
     */
    public function finishHold(AccountClaim $claim, $file = null): array
    {
        $this->assertReadyToSend($claim);
        if ($file) {
            $upload = (new \App\Models\FileManager())->upload('Tenant', $file);
            if (! $upload['status']) {
                throw new \App\Exceptions\AccountClaimRefused($upload['message']);
            }
            $upload['file']->origin_id   = $claim->id;
            $upload['file']->origin_type = AccountClaim::class;
            $upload['file']->save();
        }

        if ($claim->sent_at && $claim->sent_at->gt(now()->subMinutes(self::RESEND_COOLDOWN_MINUTES)) && $claim->isLive()) {
            return ['sent' => true];
        }
        $token = Str::random(48);
        $claim->token_hash = AccountClaim::hashToken($token);
        $claim->expires_at = now()->addDays(self::TTL_DAYS);
        $claim->save();

        return ['sent' => $this->send($claim, $token)];
    }

    /* ─────────────────────────── The soft unit hold ─────────────────────────── */

    /** The request (if any) holding this unit: pending, not expired, from this landlord. */
    public function heldClaimForUnit(int $unitId, int $ownerId, ?int $exceptClaimId = null): ?AccountClaim
    {
        if (! $this->ready() || $unitId <= 0) {
            return null;
        }

        return AccountClaim::pending()->where('kind', AccountClaim::KIND_OWNER_ADD)
            ->where('owner_user_id', $ownerId)->where('unit_id', $unitId)
            ->where('expires_at', '>', now())
            ->when($exceptClaimId, fn ($q) => $q->where('id', '!=', $exceptClaimId))
            ->latest('id')->first();
    }

    /** What the landlord is told before giving a held unit to someone else; null when it isn't held. */
    public function unitHoldWarning(int $unitId, int $ownerId, ?int $exceptClaimId = null): ?string
    {
        $held = $this->heldClaimForUnit($unitId, $ownerId, $exceptClaimId);
        if (! $held) {
            return null;
        }
        $unit = PropertyUnit::find($unitId);

        return __(':unit is waiting for :name to confirm. Giving it to someone else withdraws that request. Go ahead?', [
            'unit' => $unit && $unit->unit_name ? $unit->unit_name : __('This unit'),
            'name' => $held->typedName() ?: __('another tenant'),
        ]);
    }

    /**
     * The landlord gave a held unit to someone else: every request holding it is withdrawn (its link stops
     * working). Returns the typed names, for the landlord's message.
     *
     * @return string[]
     */
    public function releaseUnitHold(int $unitId, int $ownerId, ?int $exceptClaimId = null): array
    {
        if (! $this->ready() || $unitId <= 0) {
            return [];
        }
        $names = [];
        $held = AccountClaim::pending()->where('kind', AccountClaim::KIND_OWNER_ADD)
            ->where('owner_user_id', $ownerId)->where('unit_id', $unitId)
            ->when($exceptClaimId, fn ($q) => $q->where('id', '!=', $exceptClaimId))->get();
        foreach ($held as $claim) {
            $names[] = $claim->typedName() ?: __('a tenant');
            $this->cancel($claim);
        }

        return $names;
    }

    /* ─────────────────────────── The first invoice, chosen while waiting ─────────────────────────── */

    /**
     * The move-in invoice modal, for a held request: the same figures the modal shows for a tenancy,
     * worked out from the held unit and terms. Null = move-in invoicing doesn't apply (no unit yet, or a
     * custom-rent unit), and the modal stays silent.
     */
    public function firstInvoicePreview(AccountClaim $claim): ?array
    {
        $tenant = $this->heldTenancy($claim);
        if (! $tenant) {
            return null;
        }
        $unit = PropertyUnit::find($claim->unit_id);
        $setting = \App\Models\InvoiceRecurringSetting::where('property_unit_id', $claim->unit_id)->where('status', ACTIVE)->first();
        if ($setting) {
            $isMonthly = (int) $setting->recurring_type === INVOICE_RECURRING_TYPE_MONTHLY;
            $full      = (float) $setting->amount;
        } else {
            $type = (int) $unit->rent_type;
            if ($type === PROPERTY_UNIT_RENT_TYPE_CUSTOM) {
                return null;
            }
            $isMonthly = $type !== PROPERTY_UNIT_RENT_TYPE_YEARLY; // an unset type becomes monthly on placement
            $full      = (float) ($tenant->general_rent ?: $unit->general_rent);
        }
        if ($full <= 0) {
            return null;
        }

        $svc    = app(InvoiceRecurringService::class);
        $period = $svc->firstBillablePeriod($tenant);
        $lease  = $tenant->lease_start_date ? \Carbon\Carbon::parse($tenant->lease_start_date) : null;
        $moveIn = ($lease && $lease->isSameMonth($period)) ? $lease : now();
        $deposit = app(DepositService::class)->configuredDepositAmount($tenant, $full);

        return [
            'held'               => true,
            'tenant_id'          => null,
            'tenant_name'        => $claim->typedName() ?: __('Tenant'),
            'unit_label'         => $unit->unit_name ?: ('#' . $unit->id),
            'period_label'       => $period->format('F Y'),
            'next_period_label'  => $isMonthly ? $period->copy()->addMonthNoOverflow()->format('F Y') : null,
            'is_monthly'         => $isMonthly,
            'full_amount'        => $full,
            'prorate'            => ($isMonthly && $moveIn->day > 1) ? $svc->proratedRent($full, $moveIn) : null,
            'already_invoiced'   => false,
            'existing_amount'    => null,
            'deposit_amount'     => $deposit,
            'deposit_configured' => $deposit > 0,
            'deposit_exists'     => false,
            'chosen'             => ((array) $claim->payload)['first_invoice'] ?? null,
        ];
    }

    /**
     * The landlord's move-in invoice choice for a held request: kept, and raised the moment the holder
     * accepts. If they already accepted (seconds ago), it is raised now, exactly as for any new tenancy.
     *
     * @return array{ok:bool, message:string}
     */
    public function holdFirstInvoice(AccountClaim $claim, string $mode, ?float $customAmount, ?float $depositAmount): array
    {
        if ($claim->isPending()) {
            if ($mode === 'custom' && (! $customAmount || $customAmount <= 0)) {
                return ['ok' => false, 'message' => __('Enter a valid custom amount.')];
            }
            if (! $this->heldTenancy($claim)) {
                return ['ok' => false, 'message' => __('Choose the unit first.')];
            }
            $payload = (array) $claim->payload;
            $payload['first_invoice'] = [
                'mode'           => $mode,
                'custom_amount'  => $mode === 'custom' ? round((float) $customAmount, 2) : null,
                'deposit_amount' => $depositAmount && $depositAmount > 0 ? round($depositAmount, 2) : null,
            ];
            $claim->payload = $payload;
            $claim->save();
            $name = $claim->typedName() ?: __('they');

            return ['ok' => true, 'message' => $mode === 'skip' && ! $depositAmount
                ? __('Saved. No charge for their first period: rent bills from the next one once :name accepts.', ['name' => $name])
                : __('Saved. We’ll raise the first invoice the moment :name accepts.', ['name' => $name])];
        }

        $tenant = $claim->status === AccountClaim::STATUS_ACCEPTED && $claim->tenant_id ? Tenant::find($claim->tenant_id) : null;
        if ($tenant && (int) $tenant->status === TENANT_STATUS_ACTIVE) {
            $r = app(InvoiceRecurringService::class)->generateFirstInvoice($tenant, $mode, $mode === 'custom' ? $customAmount : null, $depositAmount);

            return ['ok' => $r['ok'], 'message' => $r['message']];
        }

        return ['ok' => false, 'message' => __('This request has ended.')];
    }

    /** An unsaved tenancy built from the held unit and terms (for figures only; never saved). */
    private function heldTenancy(AccountClaim $claim): ?Tenant
    {
        $pl = $claim->placement();
        if (! $pl || ! $claim->unit_id || ! PropertyUnit::find($claim->unit_id)) {
            return null;
        }
        $t = new Tenant();
        $t->owner_user_id = $claim->owner_user_id;
        $t->property_id   = $claim->property_id;
        $t->unit_id       = $claim->unit_id;
        foreach (self::PLACEMENT_FIELDS as $f) {
            if (array_key_exists($f, $pl)) {
                $t->{$f} = $pl[$f];
            }
        }

        return $t;
    }

    /**
     * The landlord's "Resend link": a fresh token (the old link stops working) and a fresh 7 days.
     * Refused within the cooldown, and for a request that is no longer pending.
     *
     * @return bool  whether a message actually went out
     */
    public function resend(AccountClaim $claim): bool
    {
        if (! $claim->isPending()) {
            throw new \App\Exceptions\AccountClaimRefused(__('This request has already been answered.'));
        }
        if ($claim->sent_at && $claim->sent_at->gt(now()->subMinutes(self::RESEND_COOLDOWN_MINUTES))) {
            throw new \App\Exceptions\AccountClaimRefused(__('The link was sent a few minutes ago. Give them a little time, then try again.'));
        }
        $this->assertReadyToSend($claim);
        $token = Str::random(48);
        $claim->token_hash = AccountClaim::hashToken($token);
        $claim->expires_at = now()->addDays(self::TTL_DAYS);
        $claim->save();

        return $this->send($claim, $token);
    }

    /**
     * A landlord's add request goes out only with its home chosen: their yes then starts the tenancy at once
     * (2026-12-28). Without a unit the yes could only make a draft the landlord must come back to finish.
     */
    private function assertReadyToSend(AccountClaim $claim): void
    {
        if ($claim->kind === AccountClaim::KIND_OWNER_ADD && ! $claim->unit_id) {
            throw new \App\Exceptions\AccountClaimRefused(__('Choose the unit and rent first (step 2), then send the request.'));
        }
    }

    /** Landlord withdraws an owner-add request, or an application is dropped. */
    public function cancel(AccountClaim $claim): void
    {
        if ($claim->isPending()) {
            $claim->status       = AccountClaim::STATUS_CANCELLED;
            $claim->responded_at = now();
            $claim->save();
            // Files can't be rolled back: delete them only once the withdrawal is committed (a failed
            // approval that rolls the request back keeps its document).
            DB::afterCommit(fn () => $this->purgeHeldFiles($claim));
        }
    }

    /** Documents the landlord attached to a request that will never become a tenancy. */
    private function purgeHeldFiles(AccountClaim $claim): void
    {
        try {
            foreach (\App\Models\FileManager::where('origin_type', AccountClaim::class)->where('origin_id', $claim->id)->get() as $f) {
                $f->removeFile();
                $f->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('Held claim document cleanup failed', ['claim' => $claim->id, 'error' => $e->getMessage()]);
        }
    }

    public function cancelForApplication(int $applicationId): void
    {
        if (! $this->ready()) {
            return;
        }
        AccountClaim::pending()->where('house_hunt_application_id', $applicationId)
            ->update(['status' => AccountClaim::STATUS_CANCELLED, 'responded_at' => now()]);
    }

    /** The newest request about an application (for the landlord's card), or null. */
    public function latestForApplication(int $applicationId): ?AccountClaim
    {
        return AccountClaim::where('house_hunt_application_id', $applicationId)
            ->whereIn('status', [AccountClaim::STATUS_PENDING, AccountClaim::STATUS_DECLINED])
            ->latest('id')->first();
    }

    public function findByToken(string $token): ?AccountClaim
    {
        if (strlen($token) < 32) {
            return null;
        }

        return AccountClaim::where('token_hash', AccountClaim::hashToken($token))->first();
    }

    /* ─────────────────────────── The holder answers ─────────────────────────── */

    /**
     * "Yes, this is me." Links the account — for a house hunt the application now carries it (the landlord
     * can approve, and an instant-book property books it); for an owner-add a DRAFT tenancy is made from
     * what the landlord typed. The account's own name, email and phone are never changed.
     *
     * @return array{ok:bool, kind:string, message:string}
     */
    public function accept(string $token): array
    {
        return $this->acceptClaim($this->findByToken($token));
    }

    /* ── Signed in: the holder answers from their own dashboard (2026-12-28) ──
       Being signed in to the account is at least the proof the link gives (the link reaches the account's own
       email/phone; signing in needs its password). Only requests already SENT to them, still live, on their own
       account: a landlord's setup that isn't finished (not sent) can't be answered. */

    /** Requests waiting for this account's answer, newest first. */
    public function pendingForHolder(User $user): \Illuminate\Support\Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        return AccountClaim::pending()->where('user_id', $user->id)->whereNotNull('sent_at')
            ->where('expires_at', '>', now())->latest('id')->get();
    }

    public function acceptForHolder(int $claimId, User $user): array
    {
        return $this->acceptClaim($this->holderClaim($claimId, $user));
    }

    public function declineForHolder(int $claimId, User $user): array
    {
        return $this->declineClaim($this->holderClaim($claimId, $user));
    }

    private function holderClaim(int $claimId, User $user): ?AccountClaim
    {
        return AccountClaim::where('user_id', $user->id)->whereNotNull('sent_at')->find($claimId);
    }

    private function acceptClaim(?AccountClaim $claim): array
    {
        if (! $claim || ! $claim->isLive()) {
            return ['ok' => false, 'kind' => (string) optional($claim)->kind, 'message' => __('This link has ended.')];
        }

        $done = DB::transaction(function () use ($claim) {
            $claim = AccountClaim::lockForUpdate()->find($claim->id);
            if (! $claim || ! $claim->isLive()) {
                return ['ok' => false, 'reason' => __('This link has ended.')];
            }
            $user = User::withTrashed()->find($claim->user_id);
            $ownerId = (int) $claim->owner_user_id;
            if (! $user) {
                return ['ok' => false, 'reason' => __('This link has ended.')];
            }
            if ($reason = $this->notLinkableReason($user, $ownerId)) {
                return ['ok' => false, 'reason' => $reason, 'void' => true];
            }

            if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT) {
                $app = HouseHuntApplication::lockForUpdate()->find($claim->house_hunt_application_id);
                if (! $app || (int) $app->status !== HOUSE_HUNT_APPLICATION_PENDING) {
                    return ['ok' => false, 'reason' => __('This application is no longer open.'), 'void' => true];
                }
                $app->user_id              = $user->id;
                $app->account_confirmed_at = now();
                $app->save();
                $outcome = null;
            } else {
                [$tenant, $outcome] = $this->placeFromClaim($claim, $user);
                $claim->tenant_id = $tenant->id;
            }

            $claim->status       = AccountClaim::STATUS_ACCEPTED;
            $claim->responded_at = now();
            $claim->save();

            return ['ok' => true, 'claim' => $claim, 'user' => $user, 'outcome' => $outcome];
        });

        if (! $done['ok']) {
            if (! empty($done['void'])) {
                $this->cancel($claim->fresh());
            }
            return ['ok' => false, 'kind' => $claim->kind, 'message' => $done['reason']];
        }

        $this->afterAccept($done['claim'], $done['user'], $done['outcome']);

        return ['ok' => true, 'kind' => $claim->kind, 'message' => '', 'outcome' => $done['outcome']]
            + $this->placeLabels($done['claim']);
    }

    /** Unit + property names of an accepted owner-add tenancy, for the holder's "you're in" page. */
    private function placeLabels(AccountClaim $claim): array
    {
        $tenant = $claim->tenant_id ? Tenant::find($claim->tenant_id) : null;
        $unit = $tenant && $tenant->unit_id ? PropertyUnit::with('property')->find($tenant->unit_id) : null;

        return [
            'unit'     => $unit ? ($unit->unit_name ?: __('Unit')) : null,
            'property' => $unit && $unit->property ? $unit->property->name : null,
        ];
    }

    /** "This wasn't me." Nothing is linked; the landlord is told so they can decide. */
    public function decline(string $token): array
    {
        return $this->declineClaim($this->findByToken($token));
    }

    private function declineClaim(?AccountClaim $claim): array
    {
        if (! $claim || ! $claim->isLive()) {
            return ['ok' => false, 'kind' => (string) optional($claim)->kind];
        }
        $claim->status       = AccountClaim::STATUS_DECLINED;
        $claim->responded_at = now();
        $claim->save();
        DB::afterCommit(fn () => $this->purgeHeldFiles($claim));

        $name = $this->typedName($claim);
        if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT) {
            $this->notifyOwner((int) $claim->owner_user_id,
                __('An applicant could not be confirmed'),
                __('The holder of the account behind :name’s application says they didn’t apply. Don’t approve it unless you have confirmed who they are; you can reject it from Tenant Applications.', ['name' => $name]),
                route('owner.tenant.applications.index'), __('Open Tenant Applications'));
        } else {
            $this->notifyOwner((int) $claim->owner_user_id,
                __(':name declined to be added', ['name' => $name]),
                __('The person you tried to add as :name said no, so nothing was added. If this is a mistake, check the email and phone number with them and try again.', ['name' => $name]),
                route('owner.tenant.index'), __('Open Tenants'));
        }

        return ['ok' => true, 'kind' => $claim->kind];
    }

    /** What the confirm page shows (the holder's view): who is asking, for what. */
    public function describe(AccountClaim $claim): array
    {
        $owner = User::find($claim->owner_user_id);
        $ownerName = $owner ? trim($owner->first_name . ' ' . $owner->last_name) : '';
        $unit = null;
        $terms = [];
        if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT && $claim->house_hunt_application_id) {
            $app = HouseHuntApplication::withTrashed()->find($claim->house_hunt_application_id);
            $unit = $app ? PropertyUnit::with('property')->find($app->property_unit_id) : null;
        } elseif ($claim->kind === AccountClaim::KIND_OWNER_ADD && ($held = $this->heldTenancy($claim))) {
            // What they are agreeing to: the home, the rent, the deposit and the first invoice.
            $unit = PropertyUnit::with('property')->find($claim->unit_id);
            $rent = (float) ($held->general_rent ?: optional($unit)->general_rent);
            $deposit = app(DepositService::class)->configuredDepositAmount($held, $rent);
            $terms['rent'] = $rent > 0 ? currencyPrice($rent) : null;
            $terms['moveIn'] = $held->lease_start_date ? \Carbon\Carbon::parse($held->lease_start_date)->format('j M Y') : null;
            $fi = ((array) $claim->payload)['first_invoice'] ?? null;
            if (is_array($fi) && ! empty($fi['import_period'])) {
                $fi['mode'] = $this->importedFirstInvoiceMode($held, $fi)[0]; // what their yes will do today
            }
            if (is_array($fi) && ! empty($fi['mode'])) {
                $preview = $this->firstInvoicePreview($claim);
                $first = match ($fi['mode']) {
                    'full'    => $preview ? (float) $preview['full_amount'] : null,
                    'prorate' => $preview && $preview['prorate'] ? (float) $preview['prorate']['amount'] : null,
                    'custom'  => (float) ($fi['custom_amount'] ?? 0),
                    default   => null,
                };
                $dep = ! empty($fi['deposit_amount']) ? (float) $fi['deposit_amount'] : 0.0;
                if ($first || $dep) {
                    $parts = [];
                    if ($first) {
                        $parts[] = __('rent :amount', ['amount' => currencyPrice($first)]);
                    }
                    if ($dep) {
                        $parts[] = __('deposit :amount', ['amount' => currencyPrice($dep)]);
                    }
                    $terms['firstInvoice'] = implode(' + ', $parts);
                } else {
                    $terms['firstInvoice'] = __('no charge for the first period; rent bills from the next one');
                }
            } elseif ($deposit > 0) {
                $terms['deposit'] = currencyPrice($deposit);
            }
            if (($ob = (float) (((array) $claim->payload)['opening_balance'] ?? 0)) > 0) {
                $terms['openingBalance'] = currencyPrice($ob); // arrears the landlord carried over: shown before they agree
            }
        }

        return [
            'kind'      => $claim->kind,
            'ownerName' => $ownerName !== '' ? $ownerName : __('A landlord'),
            'unit'      => $unit ? ($unit->unit_name ?: __('Unit')) : null,
            'property'  => $unit && $unit->property ? $unit->property->name : null,
            'terms'     => $terms,
        ];
    }

    /* ─────────────────────────── Internals ─────────────────────────── */

    /**
     * The owner-add tenancy, made from what the landlord typed and held; the account itself is untouched.
     * With a held unit that is still free it starts ACTIVE (the landlord never has to come back); if the
     * unit was let meanwhile, or none was chosen, it is a DRAFT the landlord finishes from Tenants.
     *
     * @return array{0:Tenant, 1:string}  outcome: placed | unit_taken | no_unit | existing
     */
    private function placeFromClaim(AccountClaim $claim, User $user): array
    {
        $ownerId = (int) $claim->owner_user_id;

        // Already theirs (e.g. they also booked through house hunt meanwhile): never a second tenancy.
        $existing = Tenant::where('user_id', $user->id)->where('owner_user_id', $ownerId)
            ->whereIn('status', [TENANT_STATUS_ACTIVE, TENANT_STATUS_DRAFT])->latest('id')->first();

        if ($user->trashed()) {
            $user->restore();
        }
        $user->owner_user_id = $ownerId;
        $user->status        = ACTIVE;
        $user->save();

        if ($existing) {
            return [$existing, 'existing'];
        }

        // Is the held unit still this landlord's and still free? Locked, so two acceptances (or an
        // acceptance and an assignment) can't both take it.
        $pl = $claim->placement();
        $unit = null;
        $outcome = 'no_unit';
        if ($pl && $claim->unit_id) {
            $unit = PropertyUnit::whereHas('property', fn ($q) => $q->where('owner_user_id', $ownerId))
                ->lockForUpdate()->find($claim->unit_id);
            // A booking approved on it meanwhile holds it too (user 2026-12-28): never a second tenancy beside one.
            $taken = ! $unit || Tenant::where('unit_id', $unit->id)->where('status', TENANT_STATUS_ACTIVE)->exists()
                || app(TenantApplicationService::class)->openBookingOnUnitMessage((int) $unit->id) !== null;
            $outcome = $taken ? 'unit_taken' : 'placed';
        }

        $p = (array) $claim->payload;
        $tenant                = new Tenant();
        $tenant->user_id       = $user->id;
        $tenant->owner_user_id = $ownerId;
        $tenant->job           = $p['job'] ?? null;
        $tenant->age           = $p['age'] ?? null;
        $tenant->family_member = $p['family_member'] ?? null;
        $tenant->status        = TENANT_STATUS_DRAFT;
        if ($outcome === 'placed') {
            $tenant->property_id = $unit->property_id;
            $tenant->unit_id     = $unit->id;
            foreach (self::PLACEMENT_FIELDS as $f) {
                if (array_key_exists($f, $pl)) {
                    $tenant->{$f} = $pl[$f];
                }
            }
            $tenant->status = TENANT_STATUS_ACTIVE;
        }
        $tenant->save();

        // The unit stays the single source of truth for rent (as Add Tenant step 2 does).
        if ($outcome === 'placed' && ! empty($pl['general_rent']) && (float) $unit->general_rent !== (float) $pl['general_rent']) {
            $unit->general_rent = $pl['general_rent'];
            $unit->save();
        }

        $details = new TenantDetails();
        $details->tenant_id = $tenant->id;
        foreach (['permanent_country_id', 'permanent_state_id', 'permanent_city_id', 'permanent_address', 'permanent_zip_code',
                  'previous_country_id', 'previous_state_id', 'previous_city_id', 'previous_address', 'previous_zip_code'] as $f) {
            if (array_key_exists($f, $p)) {
                $details->{$f} = $p[$f];
            }
        }
        $details->save();

        // The document the landlord attached while waiting now belongs to the tenancy.
        \App\Models\FileManager::where('origin_type', AccountClaim::class)->where('origin_id', $claim->id)
            ->update(['origin_type' => 'App\Models\Tenant', 'origin_id' => $tenant->id]);

        return [$tenant, $outcome];
    }

    private function afterAccept(AccountClaim $claim, User $user, ?string $outcome = null): void
    {
        $ownerId = (int) $claim->owner_user_id;
        $name = trim($user->first_name . ' ' . $user->last_name) ?: $this->typedName($claim);

        if ($claim->kind === AccountClaim::KIND_OWNER_ADD) {
            $this->afterOwnerAddAccepted($claim, $user, $name, (string) $outcome);
            return;
        }

        // House hunt: an instant-book property books it now; anything off leaves it for the landlord.
        $app = HouseHuntApplication::find($claim->house_hunt_application_id);
        $booked = false;
        if ($app) {
            try {
                $booked = (bool) (app(InstantBookService::class)->attempt($app)['booked'] ?? false);
            } catch (\Throwable $e) {
                Log::warning('Instant book after account confirmation failed', ['application_id' => $app->id, 'error' => $e->getMessage()]);
            }
        }
        $this->notifyOwner($ownerId,
            $booked ? __(':name confirmed their account and was booked', ['name' => $name])
                    : __(':name confirmed their account', ['name' => $name]),
            $booked ? __(':name confirmed the application is theirs, and instant booking approved it. They have been asked to sign and pay.', ['name' => $name])
                    : __(':name confirmed the application is theirs. You can approve it now.', ['name' => $name]),
            route('owner.tenant.applications.index'), __('Open Tenant Applications'));
    }

    /**
     * After "yes" on an owner-add: a placed tenancy is billed exactly like one the landlord finished by
     * hand (recurring rent switched on, then the first invoice they chose); the landlord is told what
     * happened and, if anything is left, where to finish it.
     */
    private function afterOwnerAddAccepted(AccountClaim $claim, User $user, string $name, string $outcome): void
    {
        $ownerId = (int) $claim->owner_user_id;
        $tenant  = Tenant::find($claim->tenant_id);
        if (! $tenant) {
            return;
        }

        if ($outcome === 'placed') {
            $unit = PropertyUnit::with('property')->find($tenant->unit_id);
            $unitLabel = $unit ? trim(($unit->unit_name ?: __('Unit')) . ($unit->property ? ', ' . $unit->property->name : '')) : __('the unit');
            $invoiceLine = __('No first invoice was chosen: raise one when you’re ready.');
            $link = route('owner.tenant.index') . '?first_invoice=' . $tenant->id;
            $cta  = __('Raise the move-in invoice');
            try {
                app(InvoiceRecurringService::class)->ensureUnitRecurringSetting($tenant, true);
                $fi = ((array) $claim->payload)['first_invoice'] ?? null;
                $missedLine = '';
                if (is_array($fi) && ! empty($fi['import_period'])) {
                    [$fi['mode'], $missedLine] = $this->importedFirstInvoiceMode($tenant, $fi);
                }
                if (is_array($fi) && ! empty($fi['mode'])) {
                    $r = app(InvoiceRecurringService::class)->generateFirstInvoice(
                        $tenant, (string) $fi['mode'],
                        $fi['mode'] === 'custom' ? (float) ($fi['custom_amount'] ?? 0) : null,
                        ! empty($fi['deposit_amount']) ? (float) $fi['deposit_amount'] : null
                    );
                    $invoice = $r['ok'] && $r['invoice_id'] ? \App\Models\Invoice::find($r['invoice_id']) : null;
                    if ($invoice) {
                        $invoiceLine = __('Their first invoice (:amount) was raised as you chose.', ['amount' => currencyPrice($invoice->amount)]);
                        $link = route('owner.tenant.details', [$tenant->id, 'tab' => 'profile']);
                        $cta  = __('Open :name', ['name' => $name]);
                    } elseif ($r['ok']) {
                        $invoiceLine = __('As you chose:') . ' ' . $r['message'];
                        $link = route('owner.tenant.details', [$tenant->id, 'tab' => 'profile']);
                        $cta  = __('Open :name', ['name' => $name]);
                    } else {
                        $invoiceLine = __('We couldn’t raise the first invoice you chose (:reason). Raise it from your tenant list.', ['reason' => $r['message']]);
                    }
                }
                $invoiceLine = trim($invoiceLine . ' ' . $missedLine);
            } catch (\Throwable $e) {
                Log::error('Owner-add accepted: billing setup failed', ['claim' => $claim->id, 'tenant' => $tenant->id, 'error' => $e->getMessage()]);
                $invoiceLine = __('We couldn’t set up their billing automatically. Raise the first invoice from your tenant list.');
            }
            // The opening balance from the owner's import (arrears they carried over), held until now.
            if (($ob = (float) (((array) $claim->payload)['opening_balance'] ?? 0)) > 0) {
                try {
                    app(\App\Services\Import\TenantImportService::class)->raiseOpeningBalance($tenant, $ob);
                    $invoiceLine .= ' ' . __('Their opening balance from your import (:amount) was raised too.', ['amount' => currencyPrice($ob)]);
                } catch (\Throwable $e) {
                    Log::error('Owner-add accepted: opening balance failed', ['claim' => $claim->id, 'tenant' => $tenant->id, 'error' => $e->getMessage()]);
                    $invoiceLine .= ' ' . __('We couldn’t raise their opening balance (:amount): add it from their invoices.', ['amount' => currencyPrice($ob)]);
                }
            }
            if ($unit) {
                try {
                    app(TenantApplicationService::class)->sendTenancyConfirmed($ownerId, $user, $unit, $tenant);
                } catch (\Throwable $e) {
                    Log::warning('Owner-add accepted: tenancy confirmation email failed', ['claim' => $claim->id, 'error' => $e->getMessage()]);
                }
            }
            $this->notifyOwner($ownerId,
                __(':name accepted — now your tenant in :unit', ['name' => $name, 'unit' => $unit ? ($unit->unit_name ?: __('the unit')) : __('the unit')]),
                __(':name confirmed it’s them. Their tenancy in :unit is active.', ['name' => $name, 'unit' => $unitLabel]) . ' ' . $invoiceLine,
                $link, $cta);
            return;
        }

        if ($outcome === 'existing') {
            $this->notifyOwner($ownerId,
                __(':name accepted', ['name' => $name]),
                __(':name confirmed it’s them. They were already your tenant, so nothing new was added.', ['name' => $name]),
                route('owner.tenant.index'), __('Open Tenants'));
            return;
        }

        $held = $claim->unit_id ? PropertyUnit::find($claim->unit_id) : null;
        $ob = (float) (((array) $claim->payload)['opening_balance'] ?? 0);
        $obLine = $ob > 0 ? ' ' . __('Their opening balance from your import (:amount) wasn’t raised: add it once they’re in a unit.', ['amount' => currencyPrice($ob)]) : '';
        $this->notifyOwner($ownerId,
            __(':name accepted — finish adding them', ['name' => $name]),
            ($outcome === 'unit_taken'
                ? __(':name confirmed it’s them, but :unit was let to someone else meanwhile. Choose a unit to finish: they’re under Tenants, in “Not finished yet”.', ['name' => $name, 'unit' => $held && $held->unit_name ? $held->unit_name : __('the unit you chose')])
                : __(':name confirmed it’s them and agreed to be your tenant. Choose the unit and rent to finish: they’re under Tenants, in “Not finished yet”.', ['name' => $name])) . $obLine,
            route('owner.tenant.edit', $tenant->id), __('Finish adding :name', ['name' => $name]));
    }

    /**
     * An import's answer for "this period's rent" was given for the IMPORT's period; the yes can come later.
     * "Already collected" frees only that period: accepted in a later one, the rent they now owe is billed.
     * "Bill it" bills the period they accept in; a monthly period between the import and the yes is named to
     * the owner, never billed silently.
     *
     * @return array{0:string, 1:string}  [mode, a line for the owner ('' when nothing was missed)]
     */
    private function importedFirstInvoiceMode(Tenant $tenant, array $fi): array
    {
        $imported = \Carbon\Carbon::parse($fi['import_period'])->startOfMonth();
        $svc      = app(InvoiceRecurringService::class);
        $setting  = \App\Models\InvoiceRecurringSetting::where('property_unit_id', $tenant->unit_id)->where('status', ACTIVE)->first();
        $yearly   = $setting && (int) $setting->recurring_type === INVOICE_RECURRING_TYPE_YEARLY;
        $period   = $svc->firstBillablePeriod($tenant);
        $same     = $yearly ? $period->year === $imported->year : $period->isSameMonth($imported);

        if (($fi['mode'] ?? '') === 'skip') {
            return [$same ? 'skip' : 'full', ''];
        }
        $lease = $tenant->lease_start_date ? \Carbon\Carbon::parse($tenant->lease_start_date)->startOfMonth() : null;
        if (! $same && ! $yearly && $period->gt($imported) && (! $lease || $lease->lte($imported))) {
            $to = $period->copy()->subMonthNoOverflow();
            $months = $to->isSameMonth($imported) ? $imported->format('F Y') : $imported->format('F Y') . ' – ' . $to->format('F Y');

            return ['full', __('Rent for :months wasn’t billed (they accepted after it): raise it as a one-off invoice if it’s owed.', ['months' => $months])];
        }

        return ['full', ''];
    }

    /** The name the landlord / applicant typed, for messages to the landlord. */
    private function typedName(AccountClaim $claim): string
    {
        if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT) {
            $app = HouseHuntApplication::withTrashed()->find($claim->house_hunt_application_id);
            $n = $app ? trim($app->first_name . ' ' . $app->last_name) : '';
        } else {
            $p = (array) $claim->payload;
            $n = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
        }

        return $n !== '' ? $n : __('the applicant');
    }

    /**
     * Email + SMS to the account's OWN email and phone. Not behind the global email switch (like login
     * details: a link the holder never receives = a request that can never be answered). The SMS comes
     * from the landlord's credits, like every other message about their tenants. Capped per account per day.
     */
    private function send(AccountClaim $claim, string $token): bool
    {
        $user = User::withTrashed()->find($claim->user_id);
        if (! $user) {
            return false;
        }
        // Counts every send (first sends AND resends) to this account, whoever asked.
        $capKey = 'account-claim-send:' . $user->id;
        if (RateLimiter::tooManyAttempts($capKey, self::MAX_SENDS_PER_DAY)) {
            Log::info('Account confirmation not sent: daily cap reached', ['claim' => $claim->id, 'user' => $user->id]);
            return false;
        }

        $url  = route('account.confirm.show', ['token' => $token]);
        $d    = $this->describe($claim);
        $app  = getOption('app_name') ?: 'Centresidence';
        $sent = false;

        if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT) {
            $subject = __('Did you apply for a home? Confirm it’s you');
            $title   = __('Confirm it’s you');
            $lead    = $d['property']
                ? __('Someone applied for :unit at :property using the email or phone number on your :app account.', ['unit' => $d['unit'], 'property' => $d['property'], 'app' => $app])
                : __('Someone applied for a home using the email or phone number on your :app account.', ['app' => $app]);
            $ask     = __('If that was you, confirm below so the landlord can process your application. Nothing on your account changes.');
            $sms     = __(':app: someone applied for a home with your details. If it was you, confirm here: :url', ['app' => $app, 'url' => $url]);
        } else {
            $subject = __(':owner wants to add you as a tenant', ['owner' => $d['ownerName']]);
            $title   = __('Confirm it’s you');
            $lead    = $d['property']
                ? __(':owner wants to add you as their tenant for :unit at :property on :app, using the email or phone number on your account.', ['owner' => $d['ownerName'], 'unit' => $d['unit'], 'property' => $d['property'], 'app' => $app])
                : __(':owner wants to add you as their tenant on :app, using the email or phone number on your account.', ['owner' => $d['ownerName'], 'app' => $app]);
            $ask     = $d['property']
                ? __('If you know them and agree, review the rent and confirm below: your tenancy starts the moment you do. They will see your name, email and phone number, and can send you rent invoices. Your login and history stay yours.')
                : __('If you know them and agree, confirm below. They will see your name, email and phone number, and can send you rent invoices. Your login and history stay yours.');
            $sms     = __(':app: :owner wants to add you as a tenant. If you agree, confirm here: :url', ['app' => $app, 'owner' => $d['ownerName'], 'url' => $url]);
        }

        if (filter_var($user->email, FILTER_VALIDATE_EMAIL) && config('mail.status') == 1) {
            try {
                Mail::to($user->email)->send(new LifecycleMail($subject, [
                    'eyebrow'   => __('Account check'),
                    'title'     => $title,
                    'preheader' => $lead,
                    'blocks'    => [
                        ['type' => 'text', 'html' => e($lead)],
                        ['type' => 'text', 'html' => e($ask)],
                        ['type' => 'button', 'label' => __('Review and confirm'), 'url' => $url],
                    ],
                    'footnote'  => __('Not you? Open the link and choose “This wasn’t me”, or ignore this email: nothing is linked unless you confirm. The link works for :days days.', ['days' => self::TTL_DAYS]),
                ]));
                $sent = true;
            } catch (\Throwable $e) {
                Log::warning('Account confirmation email failed', ['claim' => $claim->id, 'error' => $e->getMessage()]);
            }
        }

        if (! empty($user->contact_number)) {
            try {
                SendSmsJob::dispatch([$user->contact_number], $sms, (int) $claim->owner_user_id);
                $sent = true;
            } catch (\Throwable $e) {
                Log::warning('Account confirmation SMS failed', ['claim' => $claim->id, 'error' => $e->getMessage()]);
            }
        }

        // Bell: their own dashboard carries the same Yes / "This wasn't me" (signed in = proof), so the request
        // reaches them even with no working email or phone. A system sender: a null sender never shows.
        try {
            $bellTitle = $claim->kind === AccountClaim::KIND_HOUSE_HUNT
                ? __('Did you apply for a home? Confirm it’s you')
                : __(':owner wants to add you as their tenant', ['owner' => $d['ownerName']]);
            $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $claim->owner_user_id);
            addNotification($bellTitle, $lead, route('tenant.dashboard'), null, (int) $user->id, $sender);
            $sent = true;
        } catch (\Throwable $e) {
            Log::warning('Account confirmation bell failed', ['claim' => $claim->id, 'error' => $e->getMessage()]);
        }

        if ($sent) {
            RateLimiter::hit($capKey, 86400);
            $claim->sent_at = now();
            $claim->save();
        }

        return $sent;
    }

    /** Landlord: bell + email (behind the email switch, like the rest of their notices). Never throws. */
    private function notifyOwner(int $ownerId, string $title, string $body, string $url, string $cta): void
    {
        try {
            $owner = User::find($ownerId);
            if (! $owner) {
                return;
            }
            $sender = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $ownerId);
            addNotification($title, $body, $url, null, $ownerId, $sender);
            $this->sendCs([$owner->email], $title, [
                'eyebrow' => __('Tenants'),
                'title'   => $title,
                'blocks'  => [
                    ['type' => 'text', 'html' => e($body)],
                    ['type' => 'button', 'label' => $cta, 'url' => $url],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Account-claim owner notice failed', ['owner' => $ownerId, 'error' => $e->getMessage()]);
        }
    }
}
