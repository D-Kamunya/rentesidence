<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AffiliateService;
use Illuminate\Http\Request;
use App\Http\Requests\AffiliateRegisterRequest;
use App\Models\Affiliate;
use App\Models\User;
use App\Services\SmsMail\MailService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;


class AffiliateController extends Controller
{
    public $affiliateService;
    public function __construct()
    {
        $this->affiliateService = new AffiliateService;
    }

    public function index(Request $request)
    {
        if ($request->ajax()) {
            return $this->affiliateService->getAllData($request);
        } else {
            $data['pageTitle'] = __('Affiliates');
            $data['coverage']  = $this->buildCoverage();
            $data['view']      = $request->query('view') === 'archived' ? 'archived' : 'active';
            $data['archivedCount'] = Affiliate::onlyTrashed()->count();
            return view('admin.affiliates.index', $data);
        }
    }

    /**
     * Where our affiliates actually are — counts by county (+ country) and, crucially, the counties
     * we're NOT yet represented in, so the team can aim targeted recruitment campaigns at the gaps.
     * Reads the market list from config so it stays correct as we expand.
     */
    private function buildCoverage(): array
    {
        // Count only affiliates whose USER is live, so this total always agrees with the dashboard's
        // "Total Affiliates". Archived affiliates (soft-deleted) drop out via the model scope; a
        // soft-deleted V1 affiliate USER can still leave a live affiliates row, so scoping to live
        // affiliate users keeps the two admin surfaces from drifting apart.
        $base = Affiliate::query()
            ->whereIn('user_id', User::where('role', USER_ROLE_AFFILIATE)->select('id'));

        $total      = (clone $base)->count();
        $unassigned = (clone $base)->where(fn ($q) => $q->whereNull('county')->orWhere('county', ''))->count();

        $byCounty = (clone $base)->whereNotNull('county')->where('county', '!=', '')
            ->selectRaw('county, count(*) as c')->groupBy('county')->orderByDesc('c')->pluck('c', 'county');

        $byCountry = (clone $base)->whereNotNull('country')->where('country', '!=', '')
            ->selectRaw('country, count(*) as c')->groupBy('country')->orderByDesc('c')->pluck('c', 'country');

        // Primary market (first configured) drives the "represented vs not" gap view.
        $markets     = csMarkets();
        $primary     = $markets ? reset($markets) : ['name' => null, 'divisions' => [], 'divisions_label' => 'County'];
        $divisions   = (array) ($primary['divisions'] ?? []);
        $represented = array_values(array_intersect($divisions, $byCounty->keys()->all()));
        $notRepresented = array_values(array_diff($divisions, $byCounty->keys()->all()));

        return [
            'total'           => $total,
            'located'         => $total - $unassigned,
            'unassigned'      => $unassigned,
            'byCounty'        => $byCounty,            // county => count, desc
            'byCountry'       => $byCountry,           // country => count, desc
            'divisionsLabel'  => $primary['divisions_label'] ?? 'County',
            'countiesTotal'   => count($divisions),
            'countiesCovered' => count($represented),
            'notRepresented'  => $notRepresented,      // the gaps
            'multiCountry'    => $byCountry->count() > 1,
        ];
    }

    public function affiliate_register_form()
    {
        $data['pageTitle'] = __('Add Affiliate');
        $data['navAffiliatesAddMMShowClass'] = 'active';
        return view('admin.affiliates.add', $data);
    }

    public function affiliate_register_store(AffiliateRegisterRequest $request)
    {
        // registerAffiliate owns its own transaction now (single source of truth), so the
        // controller just surfaces the outcome.
        try {
            $this->affiliateService->registerAffiliate($request->validated());
            return back()->with('success', __("AFFILIATE REGISTERED SUCCESSFULLY"));
        } catch (Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Edit an affiliate's CONTACT DETAILS only (name / email / phone) — for special cases like a
     * demo/typo email or a changed number where the affiliate can't reach their own Profile. The
     * PASSWORD is deliberately NOT here: it stays the affiliate's own domain (they set it on first
     * login and reset it via forgot-password), so an admin can never set or see it.
     */
    public function edit($id)
    {
        $affiliate = Affiliate::with('user')->findOrFail($id);
        if (! $affiliate->user) {
            return redirect()->route('admin.affiliates.index')->with('error', __('This affiliate has no linked account to edit.'));
        }
        $data['pageTitle'] = __('Edit Affiliate');
        $data['affiliate'] = $affiliate;
        $data['user']      = $affiliate->user;
        return view('admin.affiliates.edit', $data);
    }

    public function update(Request $request, $id)
    {
        $affiliate = Affiliate::with('user')->findOrFail($id);
        $user = $affiliate->user;
        if (! $user) {
            return redirect()->route('admin.affiliates.index')->with('error', __('This affiliate has no linked account to edit.'));
        }

        // Uniqueness excludes this user's own row. No password field by design.
        $validated = $request->validate([
            'first_name'     => ['required', 'string', 'max:255'],
            'last_name'      => ['required', 'string', 'max:255'],
            'contact_number' => ['required', 'string', new \App\Rules\PhoneNotTaken((int) $user->id)],
            'email'          => ['required', 'string', 'email', 'max:255', 'unique:users,email,' . $user->id],
            // Location (optional) — feeds the coverage report; county must belong to the chosen country.
            'country'        => ['nullable', 'string', \Illuminate\Validation\Rule::in(csMarketCountries())],
            'county'         => ['nullable', 'string', \Illuminate\Validation\Rule::in(csMarketDivisions($request->input('country')))],
            'town'           => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $user->first_name     = $validated['first_name'];
            $user->last_name      = $validated['last_name'];
            $user->contact_number = $validated['contact_number'];
            $user->email          = $validated['email'];
            $user->save();
            if ($user->wasChanged('email')) {
                app(\App\Services\UserEmailVerifyService::class)->send($user->refresh());
            }

            $affiliate->country = $validated['country'] ?? null;
            $affiliate->county  = $validated['county'] ?? null;
            $affiliate->town    = $validated['town'] ?? null;
            $affiliate->save();

            return redirect()->route('admin.affiliates.index')->with('success', __('Affiliate details updated.'));
        } catch (Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    /**
     * Admin view of ONE affiliate's earnings — available balance, lifetime earned, total withdrawn,
     * this-month payout, and a 12-month per-source breakdown. Reachable for EVERY affiliate from the
     * Affiliates list (the Accounts & Withdrawals "View earnings" overlay only lists affiliates who
     * have made a withdrawal, so an affiliate who earned but never withdrew was invisible to admin).
     */
    public function earnings($id)
    {
        // withTrashed: an archived affiliate's earnings stay viewable from the Archived list.
        $affiliate = \App\Models\Affiliate::withTrashed()->with('user')->findOrFail($id);
        $svc = app(\App\Services\AffiliateCommissionService::class);

        $data['pageTitle']          = __('Affiliate Earnings');
        $data['affiliate']          = $affiliate;
        $data['availableBalance']   = $svc->getAvailableBalance((int) $id);
        $data['lifetimeEarned']     = $svc->getLifeTimeGrossCommissions((int) $id);
        $data['totalWithdrawn']     = (float) \App\Models\AffiliateWithdrawal::where('affiliate_id', $id)
            ->where('status', AFFILIATE_WITHDRAWAL_APPROVED)->sum('amount');
        $data['currentMonthPayout'] = $svc->getLatestPeriodPayout((int) $id, (int) now()->format('n'), (int) now()->format('Y'));

        $data['monthly'] = \App\Models\AffiliateCommissionPayment::where('affiliate_id', $id)
            ->whereIn('id', function ($q) use ($id) {
                $q->selectRaw('MAX(id)')->from('affiliate_commission_payments')
                  ->where('affiliate_id', $id)->groupBy('period_year', 'period_month');
            })
            ->orderByDesc('period_year')->orderByDesc('period_month')->take(12)->get()
            ->map(function ($row) {
                $subscription = $row->new_commission_payout + $row->recurring_commission_payout;
                $other = max(0, $row->total_commission_payout - $subscription
                    - $row->rent_commission_payout - $row->marketplace_commission_payout);
                return (object) [
                    'period'       => \Carbon\Carbon::createFromDate($row->period_year, $row->period_month, 1)->format('M Y'),
                    'subscription' => $subscription,
                    'rent'         => $row->rent_commission_payout,
                    'marketplace'  => $row->marketplace_commission_payout,
                    'other'        => $other,
                    'total'        => $row->total_commission_payout,
                ];
            });

        $data['recentWithdrawals'] = \App\Models\AffiliateWithdrawal::where('affiliate_id', $id)
            ->latest()->take(10)->get();

        return view('admin.affiliates.earnings', $data);
    }

    /**
     * Suspend an affiliate: a PAUSE while a decision is pending (complaint, suspected abuse, a
     * breach under review). Reversible. Blocks their access at the affiliate middleware. New
     * commission stops, or keeps accruing, per Affiliate Settings → "Commission while suspended"
     * (AffiliateCommissionService::isEarning). Everything already earned, their owners' attribution
     * and their history are kept. Ends in Reinstate or Archive.
     */
    public function suspend($id)
    {
        $affiliate = Affiliate::findOrFail($id);
        $affiliate->status = AFFILIATE_STATUS_INACTIVE;
        $affiliate->save();

        return back()->with('success', \App\Services\AffiliateCommissionService::suspendedAccrues()
            ? __('Affiliate suspended. They have lost access; commission keeps building in their balance and they can withdraw it once reinstated.')
            : __('Affiliate suspended. They have lost access and stop earning new commission until you reinstate them.'));
    }

    /**
     * Reinstate a suspended affiliate — restores access. With accrual off, earning resumes from now
     * on (no back-pay); with it on, what accrued while suspended becomes withdrawable.
     */
    public function reinstate($id)
    {
        $affiliate = Affiliate::findOrFail($id);
        $affiliate->status = AFFILIATE_STATUS_ACTIVE;
        $affiliate->save();

        return back()->with('success', \App\Services\AffiliateCommissionService::suspendedAccrues()
            ? __('Affiliate reinstated. They have access again, including to what they earned while suspended.')
            : __('Affiliate reinstated. They have access again and earn commission from now on.'));
    }

    /**
     * ARCHIVE = the relationship is over (left, gone quiet, or broke the rules). A real soft delete:
     * hidden from the working list and every count, no access ("account closed"), no new
     * commission, and ALL history kept — commissions, payouts, withdrawals, owner attribution.
     * Restorable from the Archived view. Guarded HARD on money: refuses while there is any unpaid
     * balance or an in-flight withdrawal, so funds are never left stranded.
     *
     * (Route is still named `delete` for compatibility. Until 2026-12-19 this HARD-deleted the row
     * because the model lacked SoftDeletes, and the FKs cascaded the commission ledger away.)
     */
    public function destroy($id)
    {
        $affiliate = Affiliate::findOrFail($id);

        $balance = app(\App\Services\AffiliateCommissionService::class)->getAvailableBalance((int) $affiliate->id);
        if ($balance > 0) {
            return back()->with('error', __('Can\'t archive — this affiliate still has an unpaid balance of :amt. Settle or zero it first.', ['amt' => number_format($balance, 2)]));
        }

        $inFlight = \App\Models\AffiliateWithdrawal::where('affiliate_id', $affiliate->id)
            ->whereIn('status', [AFFILIATE_WITHDRAWAL_PENDING, AFFILIATE_WITHDRAWAL_PROCESSING])
            ->exists();
        if ($inFlight) {
            return back()->with('error', __('Can\'t archive — this affiliate has a withdrawal in progress. Wait for it to clear first.'));
        }

        DB::transaction(function () use ($affiliate) {
            $affiliate->status = AFFILIATE_STATUS_INACTIVE;
            $affiliate->save();
            $affiliate->delete(); // SoftDeletes → sets deleted_at; nothing is removed
        });

        return back()->with('success', __('Affiliate archived. They no longer have access or earn commission. All their history is kept, and you can restore them from the Archived list.'));
    }

    /**
     * Bring an archived affiliate back: un-archive and make them Active again (access + earning
     * from now on; nothing is back-paid for the archived period).
     */
    public function restore($id)
    {
        $affiliate = Affiliate::onlyTrashed()->with(['user' => fn ($q) => $q->withTrashed()])->findOrFail($id);

        if (! $affiliate->user || $affiliate->user->trashed()) {
            return back()->with('error', __('Can\'t restore — this affiliate\'s login account no longer exists.'));
        }
        if (Affiliate::where('user_id', $affiliate->user_id)->exists()) {
            return back()->with('error', __('Can\'t restore — this person already has a live affiliate record.'));
        }

        DB::transaction(function () use ($affiliate) {
            $affiliate->restore();
            $affiliate->status = AFFILIATE_STATUS_ACTIVE;
            $affiliate->save();
        });

        return back()->with('success', __('Affiliate restored. They have access again and earn commission from now on.'));
    }

    /**
     * DELETE PERMANENTLY — only for an archived record with NO history at all (a test record, a
     * duplicate, someone approved by mistake who never did anything). Anything with money,
     * owners, recruits or leads is refused and stays archived: records of money earned or paid are
     * never destroyed, even for an affiliate who broke the rules. Must be archived first, so it is
     * always a deliberate second step.
     */
    public function purge($id)
    {
        $affiliate = Affiliate::onlyTrashed()->with(['user' => fn ($q) => $q->withTrashed()])->findOrFail($id);

        $history = $this->affiliateService->historyReasons((int) $affiliate->id, $affiliate->user_id ? (int) $affiliate->user_id : null);
        if ($history) {
            return back()->with('error', __('Can\'t delete permanently — this affiliate has history (:what). They stay archived so that record is kept.', ['what' => implode(', ', $history)]));
        }

        DB::transaction(function () use ($affiliate) {
            \App\Models\AffiliateProduct::where('affiliate_id', $affiliate->id)->delete(); // no FK cascade on this table
            $user = $affiliate->user;
            $affiliate->forceDelete(); // academy progress cascades; nothing else references it (checked above)

            if ($user && ! $user->trashed()) {
                if ($affiliate->origin_tenant_user_id && (int) $affiliate->origin_tenant_user_id === (int) $user->id) {
                    // Older shared-login graduate: this login IS their tenant account. Revert, never delete.
                    $user->role = USER_ROLE_TENANT;
                    $user->save();
                } else {
                    // A standalone affiliate login, or a graduate's separate ALIAS login (their tenant
                    // account is a different user and is never touched). Soft delete, like the V1 wipe.
                    $user->delete();
                }
            }
        });

        return back()->with('success', __('Affiliate deleted permanently.'));
    }
}
