<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\AffiliateCommissionPayment;
use App\Models\AffiliateWithdrawal;
use App\Models\OwnerWallet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Admin → Wallets & Withdrawals: the searchable, paginated balances list and the side drawer, for
 * owners and affiliates alike. Read-only. Both sides return the SAME shapes, so one list partial and
 * one drawer partial serve both tabs and they can't drift apart into two designs.
 */
class AdminWalletAccountsService
{
    public const PER_PAGE  = 15;
    public const PAGE_NAME = 'accounts'; // separate from the page's own ?page= (transactions / requests)

    /** Reserved = money already spoken for; the same set AffiliateCommissionService::getReservedWithdrawals uses. */
    private const AFFILIATE_RESERVED = [
        AFFILIATE_WITHDRAWAL_APPROVED, AFFILIATE_WITHDRAWAL_PROCESSING, AFFILIATE_WITHDRAWAL_PENDING,
    ];

    // ── Balances lists ─────────────────────────────────────────

    /**
     * Owner wallets, biggest balance first. OwnerWallet::forUser() creates a wallet on demand, so an
     * admin who once opened an owner wallet page got an empty one: EMPTY non-owner wallets are hidden,
     * any wallet holding money or history always stays listed (never hide money).
     */
    public function owners(?string $search = null): LengthAwarePaginator
    {
        $query = OwnerWallet::with('user')
            ->where(function ($q) {
                $q->whereHas('user', fn ($u) => $u->where('role', USER_ROLE_OWNER))
                  ->orWhere('balance', '!=', 0)
                  ->orWhereHas('transactions');
            })
            ->withSum(['transactions as earned' => fn ($q) => $q->income()], 'net_amount')
            ->withSum('transactions as commission', 'commission_amount')
            ->withSum(['withdrawals as withdrawn' => fn ($q) => $q->where('status', 'approved')], 'amount')
            ->withCount(['withdrawals as pending_count' => fn ($q) => $q->where('status', 'pending')])
            ->orderByDesc('balance')->orderBy('id');

        return $this->paginate($this->search($query, $search));
    }

    /** Every affiliate who has earned or withdrawn anything, biggest balance first. */
    public function affiliates(?string $search = null): LengthAwarePaginator
    {
        $earned = fn () => AffiliateCommissionPayment::query()
            ->selectRaw('COALESCE(SUM(total_commission_payout), 0)')->whereColumn('affiliate_id', 'affiliates.id');
        $withdrawals = fn (array $statuses) => AffiliateWithdrawal::query()
            ->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('affiliate_id', 'affiliates.id')->whereIn('status', $statuses);

        $query = Affiliate::with('user')
            ->select('affiliates.*')
            ->selectSub($earned(), 'earned')
            ->selectSub($withdrawals(self::AFFILIATE_RESERVED), 'reserved')
            ->selectSub($withdrawals([AFFILIATE_WITHDRAWAL_APPROVED]), 'withdrawn')
            ->withCount(['withdrawals as pending_count' => fn ($q) => $q->where('status', AFFILIATE_WITHDRAWAL_PENDING)])
            ->where(function ($q) {
                $q->whereHas('withdrawals')
                  ->orWhereIn('affiliates.id', AffiliateCommissionPayment::query()->select('affiliate_id')->where('total_commission_payout', '>', 0));
            })
            ->orderByRaw('(earned - reserved) DESC')->orderBy('affiliates.id');

        $page = $this->paginate($this->search($query, $search, 'referral_code'));
        $page->getCollection()->each(fn ($a) => $a->balance = round((float) $a->earned - (float) $a->reserved, 2));

        return $page;
    }

    /** Platform-wide affiliate money, for the KPI strip. Archived affiliates are included: money is never hidden. */
    public function affiliateTotals(): array
    {
        $earned   = (float) AffiliateCommissionPayment::sum('total_commission_payout');
        $reserved = (float) AffiliateWithdrawal::whereIn('status', self::AFFILIATE_RESERVED)->sum('amount');

        return [
            'earned'    => $earned,
            'balance'   => round($earned - $reserved, 2),
            'withdrawn' => (float) AffiliateWithdrawal::where('status', AFFILIATE_WITHDRAWAL_APPROVED)->sum('amount'),
        ];
    }

    /** Every typed word must match the name, email or phone (or $extraColumn), so "ada mwangi" finds Ada Mwangi. */
    private function search(Builder $query, ?string $search, ?string $extraColumn = null): Builder
    {
        foreach (array_slice(preg_split('/\s+/', trim((string) $search), -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $word) {
            // 0712…, +254712… and 712… are the same phone however it was saved.
            $phone = preg_match('/^\+?[\d-]{4,}$/', $word) ? preg_replace('/^(254|0)/', '', preg_replace('/\D/', '', $word)) : $word;

            $query->where(function ($q) use ($word, $phone, $extraColumn) {
                $q->whereHas('user', fn ($u) => $u->where(fn ($w) => $w
                    ->where('first_name', 'like', "%{$word}%")
                    ->orWhere('last_name', 'like', "%{$word}%")
                    ->orWhere('email', 'like', "%{$word}%")
                    ->orWhere('contact_number', 'like', "%{$phone}%")));
                if ($extraColumn) {
                    $q->orWhere($extraColumn, 'like', "%{$word}%");
                }
            });
        }

        return $query;
    }

    private function paginate(Builder $query): LengthAwarePaginator
    {
        return $query->paginate(self::PER_PAGE, ['*'], self::PAGE_NAME)->withQueryString()->fragment('accounts');
    }

    // ── Drawer payloads (same shape for both) ──────────────────

    public function ownerDrawer(OwnerWallet $wallet): array
    {
        $pending = $wallet->withdrawals()->where('status', 'pending');
        $tones   = ['pending' => 'amber', 'processing' => 'blue', 'approved' => 'green', 'rejected' => 'red', 'failed' => 'red'];

        return [
            'name'  => trim((string) optional($wallet->user)->name) ?: '—',
            'sub'   => (string) optional($wallet->user)->email,
            'stats' => [
                $this->stat(__('Available Balance'), $wallet->balance, 'blue'),
                $this->stat(__('Lifetime Earned'), $wallet->earnedTotal(), 'green'),
                $this->stat(__('Total Withdrawn'), $wallet->withdrawnTotal(), 'purple'),
                $this->stat(__('Platform Commission'), $wallet->transactions()->sum('commission_amount'), 'amber'),
            ],
            'pending'  => $this->pending((clone $pending)->count(), (float) $pending->sum('amount')),
            'sections' => [
                [
                    'title' => __('Recent Transactions'),
                    'head'  => [__('Date'), __('Source'), __('Type'), __('Net'), __('Description')],
                    'empty' => __('No transactions yet'),
                    'rows'  => $wallet->transactions()->latest()->latest('id')->take(10)->get()->map(fn ($t) => [
                        $this->date($t->created_at),
                        $t->transaction_source === 'rent' ? __('Rent') : __('Marketplace'),
                        ['text' => ucfirst((string) $t->type), 'tone' => $t->type === 'credit' ? 'green' : 'red'],
                        $this->money($t->net_amount),
                        (string) $t->description,
                    ])->all(),
                ],
                [
                    'title' => __('Recent Withdrawals'),
                    'head'  => [__('Date'), __('Amount'), __('Status'), __('M-Pesa ref')],
                    'empty' => __('No withdrawals yet'),
                    'rows'  => $wallet->withdrawals()->latest()->latest('id')->take(10)->get()->map(fn ($w) => [
                        $this->date($w->created_at),
                        $this->money($w->amount),
                        ['text' => ucfirst((string) $w->status), 'tone' => $tones[$w->status] ?? 'amber'],
                        $w->mpesa_reference ?: '—',
                    ])->all(),
                ],
            ],
            'link' => ['label' => __('Full transaction history'), 'url' => route('admin.wallet.owner', $wallet->id)],
        ];
    }

    public function affiliateDrawer(Affiliate $affiliate): array
    {
        $svc     = app(AffiliateCommissionService::class);
        $pending = AffiliateWithdrawal::where('affiliate_id', $affiliate->id)->where('status', AFFILIATE_WITHDRAWAL_PENDING);
        $status  = [
            AFFILIATE_WITHDRAWAL_PENDING    => [__('Pending'), 'amber'],
            AFFILIATE_WITHDRAWAL_PROCESSING => [__('Processing'), 'blue'],
            AFFILIATE_WITHDRAWAL_APPROVED   => [__('Approved'), 'green'],
            AFFILIATE_WITHDRAWAL_REJECTED   => [__('Rejected'), 'red'],
            AFFILIATE_WITHDRAWAL_FAILED     => [__('Failed'), 'red'],
        ];
        $line = fn ($amount) => (float) $amount > 0 ? $this->money($amount) : '—';

        $months = AffiliateCommissionPayment::where('affiliate_id', $affiliate->id)
            ->orderByDesc('period_year')->orderByDesc('period_month')->take(12)->get();

        return [
            'name'  => trim((string) optional($affiliate->user)->name) ?: '—',
            'sub'   => trim(optional($affiliate->user)->email . ($affiliate->referral_code ? ' · ' . __('Ref') . ': ' . $affiliate->referral_code : ''), ' ·'),
            'stats' => [
                $this->stat(__('Available Balance'), $svc->getAvailableBalance($affiliate->id), 'blue'),
                $this->stat(__('Lifetime Earned'), $svc->getLifeTimeGrossCommissions($affiliate->id), 'green'),
                $this->stat(__('Total Withdrawn'), AffiliateWithdrawal::where('affiliate_id', $affiliate->id)->where('status', AFFILIATE_WITHDRAWAL_APPROVED)->sum('amount'), 'purple'),
                $this->stat(__('This Month'), $svc->getLatestPeriodPayout($affiliate->id, (int) now()->format('n'), (int) now()->format('Y')), 'amber'),
            ],
            'pending'  => $this->pending((clone $pending)->count(), (float) $pending->sum('amount')),
            'sections' => [
                [
                    'title' => __('Monthly Commissions (Last 12 Months)'),
                    'head'  => [__('Period'), __('Subscriptions'), __('Rent'), __('Marketplace'), __('Other'), __('Total')],
                    'empty' => __('No commission history'),
                    'rows'  => $months->map(function ($row) use ($line) {
                        // The total also carries the usage lines (screening/agreement/financing), which have
                        // no column of their own. "Other" keeps the columns adding up to the total.
                        $subscription = $row->new_commission_payout + $row->recurring_commission_payout;
                        $other = max(0, $row->total_commission_payout - $subscription - $row->rent_commission_payout - $row->marketplace_commission_payout);

                        return [
                            \Carbon\Carbon::createFromDate($row->period_year, $row->period_month, 1)->format('M Y'),
                            $line($subscription), $line($row->rent_commission_payout),
                            $line($row->marketplace_commission_payout), $line($other),
                            ['text' => $this->money($row->total_commission_payout), 'strong' => true],
                        ];
                    })->all(),
                ],
                [
                    'title' => __('Recent Withdrawals'),
                    'head'  => [__('Date'), __('Amount'), __('Status'), __('Notes')],
                    'empty' => __('No withdrawals yet'),
                    'rows'  => AffiliateWithdrawal::where('affiliate_id', $affiliate->id)->latest()->latest('id')->take(10)->get()->map(fn ($w) => [
                        $this->date($w->created_at),
                        $this->money($w->amount),
                        ['text' => $status[(int) $w->status][0] ?? '—', 'tone' => $status[(int) $w->status][1] ?? 'amber'],
                        $w->notes ?: '—',
                    ])->all(),
                ],
            ],
            'link' => ['label' => __('Full earnings page'), 'url' => route('admin.affiliates.earnings', $affiliate->id)],
        ];
    }

    private function stat(string $label, $amount, string $tone): array
    {
        return ['label' => $label, 'value' => $this->money($amount), 'tone' => $tone];
    }

    private function pending(int $count, float $amount): ?string
    {
        return $count ? __(':count withdrawal(s) awaiting approval: :amount', ['count' => $count, 'amount' => $this->money($amount)]) : null;
    }

    private function money($amount): string
    {
        return 'KSh ' . number_format((float) $amount, 2);
    }

    private function date($at): string
    {
        return $at ? $at->format('d M Y, H:i') : '—';
    }
}
