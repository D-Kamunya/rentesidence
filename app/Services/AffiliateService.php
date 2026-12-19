<?php

namespace App\Services;

use App\Models\User;
use App\Models\Affiliate;
use App\Services\SmsMail\MailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Carbon\Carbon;

class AffiliateService
{


    /**
     * The SINGLE source of truth for affiliate creation — used by the admin add form AND the
     * one-click "approve application" path. Self-contained (owns its own transaction), so any
     * caller can use it safely: creates the user + affiliate with a system-generated temporary
     * password, then (after commit) delivers the credentials by email + SMS. The affiliate must
     * set their own password on first login (must_change_password → ForcePasswordChange).
     * Returns the created User.
     */
    public function registerAffiliate($data): User
    {
        $plainPassword = Str::random(10);

        DB::beginTransaction();
        try {
            $user = new User();
            $user->first_name = $data['first_name'];
            $user->last_name =  $data['last_name'];
            $user->contact_number =  $data['contact_number'];
            $user->email =  $data['email'];
            $user->password = Hash::make($plainPassword);
            $user->status = USER_STATUS_UNVERIFIED;
            $user->role = USER_ROLE_AFFILIATE;
            $user->must_change_password = 1;
            $user->verify_token = str_replace('-', '', Str::uuid()->toString());
            $user->save();

            $affiliate = new Affiliate();
            $affiliate->user_id = $user->id;
            $affiliate->referral_code = strtoupper(Str::random(12));
            // Structured location (from the application) → powers the admin coverage analytics.
            $affiliate->country = $data['country'] ?? null;
            $affiliate->county  = $data['county'] ?? null;
            $affiliate->town    = $data['town'] ?? null;
            // Team program: a brand-new account created from a team link is linked to that team
            // lead (one level). Resolved + validated upstream (AffiliateTeamService::recruiterForLink).
            if (! empty($data['recruited_by_affiliate_id'])) {
                $affiliate->recruited_by_affiliate_id = (int) $data['recruited_by_affiliate_id'];
                $affiliate->recruited_at = now();
            }
            $affiliate->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // After the commit: welcome/verification mail + credential delivery (email + SMS).
        // FAIL-SAFE: the account is already committed, so a delivery problem (a suppressed/invalid
        // email, the SMS gateway down, a rejected API key) must NEVER fail account creation — it
        // would otherwise throw here and leave a committed-but-unlinked orphan that the caller then
        // can't re-create ("already exists"). Log and carry on; the admin can resend credentials.
        try {
            // Team program: the welcome email names the team lead (openness — nothing hidden).
            $teamLead = $affiliate->recruited_by_affiliate_id
                ? trim((string) optional(optional(Affiliate::find($affiliate->recruited_by_affiliate_id))->user)->name)
                : null;
            $this->handlePostRegistration($user, $teamLead ?: null);
            sendLoginDetails($user, $plainPassword);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'Affiliate credential delivery failed (account still created): ' . $e->getMessage(),
                ['user_id' => $user->id]
            );
        }

        // In-app welcome support thread (points them to the academy → first lead). Idempotent +
        // fail-safe (the service swallows its own errors), so it never affects account creation.
        \App\Services\AffiliateWelcomeService::send($user);

        // Team program: tell the team lead their recruit's account is live (fail-safe).
        if ($affiliate->recruited_by_affiliate_id) {
            app(AffiliateTeamService::class)->announceJoin($affiliate);
        }

        return $user;
    }

    protected function handlePostRegistration(User $user, ?string $teamLead = null)
    {
        if (getOption('send_email_status', 0) == ACTIVE) {
            $emails = [$user->email];
            $mailService = new MailService;

            // Welcome email
            $mailService->sendWelcomeMail($emails, getOption('app_name') . ' ' . __('welcomes you'), __('You have successfully been registered'), $user->id, $teamLead ? ['team_lead' => $teamLead] : []);

            // Email verification
            if (getOption('email_verification_status', 0) == ACTIVE) {
                $subject = __('Account Verification') . ' ' . getOption('app_name');
                $message = __('Thank you for creating a new account. Please verify your account');

                // BUGFIX: Replaced undefined variable $affiliateUserId with $user->id.
                // The previous variable caused a Fatal Error (Undefined Variable) in environments 
                // with strict error reporting or PHP 8+, preventing the registration flow 
                // from completing when email verification is enabled.
                $mailService->sendUserEmailVerificationMail($emails, $subject, $message, $user, $user->id);
                return redirect()->route('user.email.verify', $user->verify_token);
            
            } else {
                $user->status = USER_STATUS_ACTIVE;
                $user->email_verified_at = Carbon::now()->format("Y-m-d H:i:s");
                $user->save();
            }
        } else {
            $user->status = USER_STATUS_ACTIVE;
            $user->email_verified_at = Carbon::now()->format("Y-m-d H:i:s");
            $user->save();
        }
    }

    /**
     * What history an affiliate has — the things a PERMANENT delete would destroy or orphan. Empty
     * means a clean record (test row, duplicate, approved by mistake) that is safe to delete for good.
     * Raw table reads on purpose: they count soft-deleted rows too.
     *
     * @return string[] human labels, e.g. ['commissions', 'owners']
     */
    public function historyReasons(int $affiliateId, ?int $userId): array
    {
        $id = $affiliateId;
        $checks = [
            'commissions'    => fn () => DB::table('affiliate_commissions')->where('affiliate_id', $id)->orWhere('recruit_affiliate_id', $id)->exists(),
            'payout records' => fn () => DB::table('affiliate_commission_payments')->where('affiliate_id', $id)->exists(),
            'withdrawals'    => fn () => DB::table('affiliate_withdrawals')->where('affiliate_id', $id)->exists(),
            'owners'         => fn () => DB::table('owners')->where('affiliate_id', $id)->exists(),
            'team recruits'  => fn () => DB::table('affiliates')->where('recruited_by_affiliate_id', $id)->exists(),
            // leads.affiliate_id holds the affiliate's USER id.
            'leads'          => fn () => $userId && DB::table('leads')->where('affiliate_id', $userId)->exists(),
        ];

        return array_keys(array_filter(array_map(fn ($check) => (bool) $check(), $checks)));
    }

    public function getAllData($request)
    {
        if ($request->query('view') === 'archived') {
            return $this->getArchivedData();
        }

        $affiliates = Affiliate::query()
            ->join('users', 'affiliates.user_id', '=', 'users.id')
            ->select('users.*', 'affiliates.referral_code', 'affiliates.status as affiliate_status', 'affiliates.id as affiliate_id')
            ->orderBy('affiliates.id', 'desc');

        return datatables($affiliates)
            ->addIndexColumn()
            ->addColumn('name', function ($affiliate) {
                return $affiliate->first_name . ' ' . $affiliate->last_name;
            })
            ->addColumn('email', function ($affiliate) {
                return $affiliate->email;
            })
            ->addColumn('contact_number', function ($affiliate) {
                return $affiliate->contact_number;
            })
            ->addColumn('referral_code', function ($affiliate) {
                return $affiliate->referral_code;
            })
            ->addColumn('status', function ($affiliate) {
                // Archive (soft-delete) — for clearing out stale/test records. The controller
                // blocks it on any unpaid balance or in-flight withdrawal, so funds are never
                // orphaned; history is preserved by the soft delete. Shown in either state.
                $archiveBtn = '
                    <form action="' . route('admin.affiliates.delete', $affiliate->affiliate_id) . '" method="POST" style="display:inline;"
                        data-cs-confirm="' . __('Archive this affiliate? Use this when the relationship is over: they left, went quiet, or broke the rules. They lose access and stop earning new commission. All their history is kept, and you can restore them later. Blocked while they have an unpaid balance or a withdrawal in progress.') . '"
                        data-cs-confirm-title="' . __('Archive affiliate?') . '"
                        data-cs-confirm-ok="' . __('Yes, archive') . '"
                        data-cs-confirm-tone="danger">
                        ' . csrf_field() . '
                        <button type="submit" class="btn" style="display:inline-flex; align-items:center; gap:5px; background:#F4F5F7; border:0.5px solid #D9DEE6; color:#4B5563; border-radius:99px; font-size:11px; font-weight:500; padding:4px 11px; white-space:nowrap; cursor:pointer; line-height:1.4;">
                            <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M3 5h10M6 5V3.5h4V5M5 5l.4 8h5.2l.4-8" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            Archive
                        </button>
                    </form>';

                // Edit contact details (name/email/phone — never the password). Shown in both
                // states so an admin can fix a demo/typo email or changed number for any affiliate.
                $editBtn = '
                    <a href="' . route('admin.affiliates.edit', $affiliate->affiliate_id) . '" class="btn"
                        title="' . __('Edit contact details') . '"
                        style="display:inline-flex; align-items:center; gap:5px; background:#EEF4FB; border:0.5px solid #BCD5EE; color:#185FA5; border-radius:99px; font-size:11px; font-weight:500; padding:4px 11px; white-space:nowrap; cursor:pointer; line-height:1.4; text-decoration:none;">
                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M11.5 2.5l2 2L6 12l-2.5.5L4 10l7.5-7.5z" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Edit
                    </a>';

                // Earnings — admin sees this affiliate's commission/balance for ANY affiliate (not
                // only those who have withdrawn).
                $earningsBtn = '
                    <a href="' . route('admin.affiliates.earnings', $affiliate->affiliate_id) . '" class="btn"
                        title="' . __('View earnings') . '"
                        style="display:inline-flex; align-items:center; gap:5px; background:#E6F6EE; border:0.5px solid #9FE1CB; color:#0F6E56; border-radius:99px; font-size:11px; font-weight:500; padding:4px 11px; white-space:nowrap; cursor:pointer; line-height:1.4; text-decoration:none;">
                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><path d="M2 13h12M4 13V8M8 13V4M12 13V6" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
                        Earnings
                    </a>';

                // Message — admin-initiated contact (support thread + bell + badge + email). Opens the
                // shared user-message modal; $affiliate->id is the affiliate's USER id (select is users.*).
                $messageBtn = '
                    <button type="button" class="btn js-message-user"
                        data-user-id="' . $affiliate->id . '"
                        data-user-name="' . e(trim(($affiliate->first_name ?? '') . ' ' . ($affiliate->last_name ?? ''))) . '"
                        title="' . __('Message this affiliate') . '"
                        style="display:inline-flex; align-items:center; gap:5px; background:#F3EEFB; border:0.5px solid #D6C6F2; color:#6B3FA0; border-radius:99px; font-size:11px; font-weight:500; padding:4px 11px; white-space:nowrap; cursor:pointer; line-height:1.4;">
                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none"><rect x="2" y="3.5" width="12" height="9" rx="1.5" stroke="currentColor" stroke-width="1.3"/><path d="M3 5l5 3.5L13 5" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Message
                    </button>';

                if ($affiliate->affiliate_status == AFFILIATE_STATUS_ACTIVE) {
                    return '
                        <div style="display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <span class="status-btn status-btn-green font-13 radius-4">Active</span>' . $editBtn . $earningsBtn . $messageBtn . '
                            <form action="' . route('admin.affiliates.suspend', $affiliate->affiliate_id) . '" method="POST" style="display:inline;"
                                data-cs-confirm="' . (\App\Services\AffiliateCommissionService::suspendedAccrues()
                                    ? __('Suspend this affiliate while you decide? They immediately lose access until you reinstate them. Commission keeps building in their balance (your Suspension setting), withdrawable once reinstated. Their owners and history are kept.')
                                    : __('Suspend this affiliate while you decide? They immediately lose access and stop earning new commission until you reinstate them. What they already earned, their owners and their history are kept.')) . '"
                                data-cs-confirm-title="' . __('Suspend affiliate?') . '"
                                data-cs-confirm-ok="' . __('Yes, suspend') . '"
                                data-cs-confirm-tone="danger">
                                ' . csrf_field() . '
                                <button type="submit" class="btn deactivate"
                                    style="display: inline-flex; align-items: center; gap: 5px;
                                        background: #FDF4F1; border: 0.5px solid #F5C4B3;
                                        color: #712B13; border-radius: 99px;
                                        font-size: 11px; font-weight: 500;
                                        padding: 4px 11px; white-space: nowrap;
                                        cursor: pointer; line-height: 1.4;">
                                    <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                        <path d="M4 4l8 8M12 4l-8 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                                    </svg>
                                    Suspend
                                </button>
                            </form>' . $archiveBtn . '
                        </div>';
                }

                return '
                    <div style="display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span class="status-btn status-btn-orange font-13 radius-4">Suspended</span>' . $editBtn . $earningsBtn . $messageBtn . '
                        <form action="' . route('admin.affiliates.reinstate', $affiliate->affiliate_id) . '" method="POST" style="display:inline;"
                            data-cs-confirm="' . (\App\Services\AffiliateCommissionService::suspendedAccrues()
                                ? __('Reinstate this affiliate? They get their access back, including what built up in their balance while suspended.')
                                : __('Reinstate this affiliate? They get their access back and earn commission again from now on. Nothing is back-paid for the suspended period.')) . '"
                            data-cs-confirm-title="' . __('Reinstate affiliate?') . '"
                            data-cs-confirm-ok="' . __('Yes, reinstate') . '">
                            ' . csrf_field() . '
                            <button type="submit" class="btn activate"
                                style="display: inline-flex; align-items: center; gap: 5px;
                                    background: #F0F9F4; border: 0.5px solid #9FE1CB;
                                    color: #085041; border-radius: 99px;
                                    font-size: 11px; font-weight: 500;
                                    padding: 4px 11px; white-space: nowrap;
                                    cursor: pointer; line-height: 1.4;">
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none">
                                    <path d="M3 8.5l3.5 3.5 6.5-7" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                Reinstate
                            </button>
                        </form>' . $archiveBtn . '
                    </div>';
            })
            ->rawColumns(['name', 'status', 'trail', 'action'])
            ->make(true);
    }

    /** The Archived view: earnings (read-only history), Restore, and Delete permanently when clean. */
    private function getArchivedData()
    {
        $affiliates = Affiliate::onlyTrashed()
            ->join('users', 'affiliates.user_id', '=', 'users.id')
            ->select('users.*', 'affiliates.referral_code', 'affiliates.status as affiliate_status',
                'affiliates.id as affiliate_id', 'affiliates.user_id as affiliate_user_id', 'affiliates.deleted_at as archived_at')
            ->orderBy('affiliates.deleted_at', 'desc');

        $pill = 'display:inline-flex; align-items:center; gap:5px; border-radius:99px; font-size:11px; font-weight:500; padding:4px 11px; white-space:nowrap; cursor:pointer; line-height:1.4; text-decoration:none;';

        return datatables($affiliates)
            ->addIndexColumn()
            ->addColumn('name', fn ($a) => e($a->first_name . ' ' . $a->last_name))
            ->addColumn('email', fn ($a) => $a->email)
            ->addColumn('contact_number', fn ($a) => $a->contact_number)
            ->addColumn('referral_code', fn ($a) => $a->referral_code)
            ->addColumn('status', function ($a) use ($pill) {
                $archivedOn = $a->archived_at ? Carbon::parse($a->archived_at)->format('j M Y') : '';

                $earnings = '<a href="' . route('admin.affiliates.earnings', $a->affiliate_id) . '" class="btn" style="' . $pill . ' background:#E6F6EE; border:0.5px solid #9FE1CB; color:#0F6E56;">' . __('Earnings') . '</a>';

                $restore = '
                    <form action="' . route('admin.affiliates.restore', $a->affiliate_id) . '" method="POST" style="display:inline;"
                        data-cs-confirm="' . __('Restore this affiliate? They become Active again: access back and earning commission from now on. Nothing is back-paid for the archived period.') . '"
                        data-cs-confirm-title="' . __('Restore affiliate?') . '"
                        data-cs-confirm-ok="' . __('Yes, restore') . '">
                        ' . csrf_field() . '
                        <button type="submit" class="btn" style="' . $pill . ' background:#F0F9F4; border:0.5px solid #9FE1CB; color:#085041;">' . __('Restore') . '</button>
                    </form>';

                // Permanent delete is offered ONLY for a record with no history; otherwise say why not.
                $history = $this->historyReasons((int) $a->affiliate_id, $a->affiliate_user_id ? (int) $a->affiliate_user_id : null);
                $purge = $history
                    ? '<span style="font-size:11px; color:#6B7280;" title="' . e(__('Has history: :what', ['what' => implode(', ', $history)])) . '">' . __('History kept') . '</span>'
                    : '
                    <form action="' . route('admin.affiliates.purge', $a->affiliate_id) . '" method="POST" style="display:inline;"
                        data-cs-confirm="' . __('Delete this affiliate permanently? This record has no commissions, payouts, withdrawals, owners, recruits or leads. Their login stops working. This cannot be undone.') . '"
                        data-cs-confirm-title="' . __('Delete permanently?') . '"
                        data-cs-confirm-ok="' . __('Yes, delete forever') . '"
                        data-cs-confirm-tone="danger">
                        ' . csrf_field() . '
                        <button type="submit" class="btn" style="' . $pill . ' background:#FDF4F1; border:0.5px solid #F5C4B3; color:#712B13;">' . __('Delete permanently') . '</button>
                    </form>';

                return '
                    <div style="display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span class="status-btn font-13 radius-4" style="background:#F4F5F7; color:#4B5563;">' . __('Archived') . ($archivedOn ? ' · ' . $archivedOn : '') . '</span>'
                        . $earnings . $restore . $purge . '
                    </div>';
            })
            ->rawColumns(['name', 'status'])
            ->make(true);
    }

    public function getAll()
    {
        $affiliates = Affiliate::query()
            ->join('users', 'affiliates.user_id', '=', 'users.id')
            ->select('users.*')
            ->orderBy('affiliates.id', 'desc')
            ->get();
        return $affiliates->makeHidden(['created_at', 'updated_at', 'deleted_at']);
    }

    public function getAllActive()
    {
        return Affiliate::query()
        ->leftJoin('users', 'affiliates.user_id', '=', 'users.id')
        ->where('affiliates.status', AFFILIATE_STATUS_ACTIVE)
        ->orderBy('users.first_name', 'asc')
        ->select('affiliates.*', 'users.first_name', 'users.last_name', 'users.email')
        ->get();
    }

}
