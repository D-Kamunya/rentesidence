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
     * A landlord asks to add someone who already has an account. Nothing is created until they accept;
     * $payload is what the landlord typed (used for the draft tenancy, never written onto the account).
     *
     * @return array{claim:AccountClaim, sent:bool, created:bool}
     */
    public function requestForOwnerAdd(int $ownerId, User $target, array $payload): array
    {
        $live = AccountClaim::pending()->where('kind', AccountClaim::KIND_OWNER_ADD)
            ->where('owner_user_id', $ownerId)->where('user_id', $target->id)
            ->where('expires_at', '>', now())->first();
        if ($live) {
            $live->payload = $payload; // the latest details the landlord typed
            $live->save();
            return ['claim' => $live, 'sent' => (bool) $live->sent_at, 'created' => false];
        }

        $token = Str::random(48);
        $claim = AccountClaim::create([
            'user_id'       => $target->id,
            'owner_user_id' => $ownerId,
            'kind'          => AccountClaim::KIND_OWNER_ADD,
            'payload'       => $payload,
            'token_hash'    => AccountClaim::hashToken($token),
            'status'        => AccountClaim::STATUS_PENDING,
            'expires_at'    => now()->addDays(self::TTL_DAYS),
        ]);

        return ['claim' => $claim, 'sent' => $this->send($claim, $token), 'created' => true];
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
        $token = Str::random(48);
        $claim->token_hash = AccountClaim::hashToken($token);
        $claim->expires_at = now()->addDays(self::TTL_DAYS);
        $claim->save();

        return $this->send($claim, $token);
    }

    /** Landlord withdraws an owner-add request, or an application is dropped. */
    public function cancel(AccountClaim $claim): void
    {
        if ($claim->isPending()) {
            $claim->status       = AccountClaim::STATUS_CANCELLED;
            $claim->responded_at = now();
            $claim->save();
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
        $claim = $this->findByToken($token);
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
            } else {
                $claim->tenant_id = $this->makeDraftFromClaim($claim, $user)->id;
            }

            $claim->status       = AccountClaim::STATUS_ACCEPTED;
            $claim->responded_at = now();
            $claim->save();

            return ['ok' => true, 'claim' => $claim, 'user' => $user];
        });

        if (! $done['ok']) {
            if (! empty($done['void'])) {
                $this->cancel($claim->fresh());
            }
            return ['ok' => false, 'kind' => $claim->kind, 'message' => $done['reason']];
        }

        $this->afterAccept($done['claim'], $done['user']);

        return ['ok' => true, 'kind' => $claim->kind, 'message' => ''];
    }

    /** "This wasn't me." Nothing is linked; the landlord is told so they can decide. */
    public function decline(string $token): array
    {
        $claim = $this->findByToken($token);
        if (! $claim || ! $claim->isLive()) {
            return ['ok' => false, 'kind' => (string) optional($claim)->kind];
        }
        $claim->status       = AccountClaim::STATUS_DECLINED;
        $claim->responded_at = now();
        $claim->save();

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
        if ($claim->kind === AccountClaim::KIND_HOUSE_HUNT && $claim->house_hunt_application_id) {
            $app = HouseHuntApplication::withTrashed()->find($claim->house_hunt_application_id);
            $unit = $app ? PropertyUnit::with('property')->find($app->property_unit_id) : null;
        }

        return [
            'kind'      => $claim->kind,
            'ownerName' => $ownerName !== '' ? $ownerName : __('A landlord'),
            'unit'      => $unit ? ($unit->unit_name ?: __('Unit')) : null,
            'property'  => $unit && $unit->property ? $unit->property->name : null,
        ];
    }

    /* ─────────────────────────── Internals ─────────────────────────── */

    /** The owner-add draft: a NEW tenancy with what the landlord typed; the account itself is untouched. */
    private function makeDraftFromClaim(AccountClaim $claim, User $user): Tenant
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
            return $existing;
        }

        $p = (array) $claim->payload;
        $tenant                = new Tenant();
        $tenant->user_id       = $user->id;
        $tenant->owner_user_id = $ownerId;
        $tenant->job           = $p['job'] ?? null;
        $tenant->age           = $p['age'] ?? null;
        $tenant->family_member = $p['family_member'] ?? null;
        $tenant->status        = TENANT_STATUS_DRAFT;
        $tenant->save();

        $details = new TenantDetails();
        $details->tenant_id = $tenant->id;
        foreach (['permanent_country_id', 'permanent_state_id', 'permanent_city_id', 'permanent_address', 'permanent_zip_code',
                  'previous_country_id', 'previous_state_id', 'previous_city_id', 'previous_address', 'previous_zip_code'] as $f) {
            if (array_key_exists($f, $p)) {
                $details->{$f} = $p[$f];
            }
        }
        $details->save();

        return $tenant;
    }

    private function afterAccept(AccountClaim $claim, User $user): void
    {
        $ownerId = (int) $claim->owner_user_id;
        $name = trim($user->first_name . ' ' . $user->last_name) ?: $this->typedName($claim);

        if ($claim->kind === AccountClaim::KIND_OWNER_ADD) {
            $this->notifyOwner($ownerId,
                __(':name accepted — finish adding them', ['name' => $name]),
                __(':name confirmed it’s them and agreed to be your tenant. Their account is now linked to you as a draft: choose the unit and rent to finish.', ['name' => $name]),
                route('owner.tenant.edit', $claim->tenant_id), __('Finish adding :name', ['name' => $name]));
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
            $lead    = __(':owner wants to add you as their tenant on :app, using the email or phone number on your account.', ['owner' => $d['ownerName'], 'app' => $app]);
            $ask     = __('If you know them and agree, confirm below. They will see your name, email and phone number, and can send you rent invoices. Your login and history stay yours.');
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
