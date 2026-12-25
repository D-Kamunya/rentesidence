<?php

namespace App\Http\Controllers\Saas;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Requests\OwnerSelfRegisterRequest;
use App\Models\Owner;
use App\Models\Package;
use App\Models\User;
use App\Services\SmsMail\MailService;
use App\Services\UserEmailVerifyService;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class OwnerAuthController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Public landlord self-signup (owner_register_form / owner_register_store) is open to
        // guests — it's the ad-landing "Start free" path, guarded by the dedicated
        // OwnerSelfRegisterRequest (unique + password + honeypot + optional reCAPTCHA) and a
        // route throttle. Any other action on this controller stays admin-only.
        $this->middleware(function ($request, $next) {
            if (auth()->guest() || auth()->user()->role !== USER_ROLE_ADMIN) {
                return redirect()->route('login');
            }
            return $next($request);
        })->except(['logout', 'owner_register_form', 'owner_register_store']);
    }

    public function owner_register_form()
    {
        return view('auth.owner_register_form');
    }

    public function owner_register_store(OwnerSelfRegisterRequest $request)
    {
        DB::beginTransaction();
        try {
            $user = new User();
            $user->first_name = $request->first_name;
            $user->last_name = $request->last_name;
            $user->contact_number = $request->contact_number;
            $user->email = $request->email;
            $user->password = Hash::make($request->password);
            $user->forceFill(UserEmailVerifyService::newAccount());
            $user->role = USER_ROLE_OWNER;
            $user->verify_token = UserEmailVerifyService::newToken();
            $user->save();

            // Came through an affiliate's link? Credit them, exactly as the contact form does.
            $referrer = \App\Support\AffiliateReferral::resolve($request);

            $owner = new Owner();
            $owner->user_id = $user->id;
            $owner->affiliate_id = $referrer?->id;
            // Self-signed: their homes go public after an admin's check (OwnerPublicCheck).
            app(\App\Services\OwnerPublicCheck::class)->startSelfSignup($owner);
            $owner->save();

            // Free-first: an owner who self-registers lands on the permanent FREE plan (50-year
            // duration = open-ended), NOT a trial. Trials are granted deliberately, not on signup.
            $freePackage = defaultFreePackage();
            if ($freePackage) {
                setUserPackage($user->id, $freePackage, 365 * 50, 1);
                // One-time SMS taste (Free has no recurring grant). While email confirmation is on it
                // arrives with the confirmation instead (TenantLoginHold::emailConfirmed), so a made-up
                // account never gets free texts to send.
                if ($user->email_verified_at) {
                    grantFreeWelcomeSms($user->id);
                }
            }

            setOwnerGateway($user->id);
            
            setOwnerInvoiceType($user->id);

            setOwnerDefaultMaintenanceIssue($user->id);

            setOwnerDefaultTicketTopics($user->id);

            setOwnerDefaultDocumentConfig($user->id);

            DB::commit();

            // Meta Pixel: flag this request's next page (the terms page) to fire a CompleteRegistration conversion event — so Facebook
            // can optimise ads toward real landlord signups, not just page views. Fail-safe.
            session()->flash('fb_complete_registration', true);

            // In-app heads-up for admins (no email) — so you see every landlord who comes through
            // the door and can reach out to help them activate. Fail-safe, real system sender.
            try {
                $adminIds = User::where('role', USER_ROLE_ADMIN)->pluck('id');
                $systemSender = $adminIds->first();
                if ($systemSender) {
                    $who = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email;
                    $waiting = $owner->signup_source === 'self' && $owner->public_verified_at === null;
                    // Waiting for the check: the bell opens the queue with the Verify button, and says so.
                    $url = $waiting && \Illuminate\Support\Facades\Route::has('admin.owner.awaiting-check')
                        ? route('admin.owner.awaiting-check')
                        : (\Illuminate\Support\Facades\Route::has('admin.owner.index') ? route('admin.owner.index') : url('/admin'));
                    $body = $waiting
                        ? __(':who just created a free account from the website. Their homes stay off House Hunt until someone checks them: open to check.', ['who' => $who])
                        : __(':who just created a free account from the website.', ['who' => $who]);
                    foreach ($adminIds as $adminId) {
                        addNotification(__('New landlord signup: :who', ['who' => $who]), $body, $url, null, (int) $adminId, (int) $systemSender);
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('New owner signup admin notify failed: ' . $e->getMessage());
            }

            if ($referrer) {
                \App\Support\AffiliateReferral::notify($referrer, __('Someone you referred just signed up'),
                    __(':who created a free landlord account through your referral link. They are credited to you.', ['who' => trim($user->first_name . ' ' . $user->last_name)]));
            }

            // In-app welcome for the owner (points to their first step + Support). Idempotent + fail-safe.
            \App\Services\OwnerWelcomeService::send($user);

            if (getOption('send_email_status', 0) == ACTIVE) {
                // One email, not two: the confirmation email also tells them the account is open.
                if (UserEmailVerifyService::isOn()) {
                    app(UserEmailVerifyService::class)->send($user);
                } else {
                    (new MailService)->sendWelcomeMail([$user->email], getOption('app_name') . ' ' . __('welcome you'), __('You have successfully been registered'), $user->id);
                }
            }

            Auth::login($user);
            $request->session()->regenerate();
            $user->forceFill(['last_login_at' => now()])->saveQuietly();

            // Straight to the terms page (the dashboard would bounce there): the ad conversion flag above only
            // survives one page load.
            return redirect()->route(EnsureTermsAccepted::columnsReady() ? 'owner.terms.show' : 'owner.dashboard')
                ->with('success', __('Your account is open. Welcome!'));
        } catch (Exception $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }
}
