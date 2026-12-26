<?php

namespace App\Services\Ops;

use App\Models\SystemIncident;
use App\Services\SystemIncidentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Nightly books check (money-safety sweep round 4, 2026-12-26): do the stored money figures agree
 * with the records they are made of? Each rule lists the record numbers that disagree, never names
 * or amounts per person. A broken rule opens ONE System Health incident (repeats fold into it); the
 * first run where the rule holds again resolves it, so the page shows the books' current state.
 *
 * Read-only: it never repairs anything. A mismatch is for a person to look at, because the right fix
 * depends on which side is wrong.
 *
 * Every rule guards its own tables (an install without a module skips that rule) and runs on its own:
 * one rule crashing is reported and the others still run.
 */
class BooksCheck
{
    /** Amounts are stored to the cent; anything under a cent is rounding, not money. */
    private const CENT = 0.009;

    /** How many record numbers an incident or report line shows. */
    public const SHOW_IDS = 20;

    /** Records from before this day are not judged by the per-record rules (setting books_check_since). */
    public const DEFAULT_SINCE = '2026-12-10';

    /**
     * rule => [severity, what holds (report line), what broke (incident title)].
     * Rent/shop/wallet errors mean someone's money is wrong now: they text the admin.
     */
    private const RULES = [
        'wallet_ledger'      => [SystemIncident::SEVERITY_CRITICAL, 'Owner wallets = their ledgers', 'Owner wallet balance differs from its ledger'],
        'wallet_withdrawals' => [SystemIncident::SEVERITY_CRITICAL, 'Owner withdrawals = withdrawal requests', 'Owner wallet withdrawals differ from the withdrawal requests'],
        'rent_credits'       => [SystemIncident::SEVERITY_CRITICAL, 'Rent paid to the platform credited once', 'Rent paid to the platform not credited exactly once'],
        'shop_credits'       => [SystemIncident::SEVERITY_CRITICAL, 'Shop credits match the order state', 'Shop order credits do not match the order state'],
        'token_credits'      => [SystemIncident::SEVERITY_WARNING, 'Token credits = token sales', 'Utility token credits differ from token sales'],
        'affiliate_periods'  => [SystemIncident::SEVERITY_WARNING, 'Affiliate monthly totals = their commissions', 'Affiliate monthly totals differ from their commissions'],
        'affiliate_balances' => [SystemIncident::SEVERITY_WARNING, 'Affiliate balances not below zero', 'Affiliate balance below zero'],
        'affiliate_cut'      => [SystemIncident::SEVERITY_WARNING, 'Affiliate cut within the platform\'s commission', 'Affiliate earned more than the platform on a sale'],
        'financing'          => [SystemIncident::SEVERITY_WARNING, 'Financing collections = their transactions', 'Financing collections differ from their transactions'],
        'invoices_paid'      => [SystemIncident::SEVERITY_WARNING, 'Paid invoices = payments received', 'Invoice paid status differs from the payments'],
        'payouts_waiting'    => [SystemIncident::SEVERITY_CRITICAL, 'No M-Pesa payout waiting over a day', 'M-Pesa payout still unconfirmed after a day'],
    ];

    /** The first day the per-record rules judge (rent, shop, tokens, affiliate cut, invoices). */
    private string $since = self::DEFAULT_SINCE;

    public function since(): string
    {
        return $this->since;
    }

    /**
     * Run every rule. Each result: rule, title, severity, status (ok|mismatch|skipped|error), ids
     * (the disagreeing records, as labels like "wallet 12"), note.
     *
     * Records older than $since (default: the books_check_since setting, else DEFAULT_SINCE) are left
     * out of the per-record rules: before the 10 Dec 2026 routing fix a request flag decided crediting,
     * so older rows can't be judged by today's rules. Whole-history rules (wallets, affiliate totals,
     * financing) always look at everything.
     *
     * @return list<array{rule:string,name:string,title:string,severity:string,status:string,ids:list<string>,note:string}>
     */
    public function run(?string $since = null): array
    {
        $since = $since ?: (string) (getOption('books_check_since') ?: self::DEFAULT_SINCE);
        $this->since = \Carbon\Carbon::parse($since)->startOfDay()->toDateTimeString();

        $results = [];
        foreach (self::RULES as $rule => [$severity, $name, $title]) {
            $result = ['rule' => $rule, 'name' => $name, 'title' => $title, 'severity' => $severity, 'status' => 'ok', 'ids' => [], 'note' => ''];
            try {
                $ids = $this->{'check' . str_replace('_', '', ucwords($rule, '_'))}();
                if ($ids === null) {
                    $result['status'] = 'skipped';
                    $result['note']   = 'tables not installed';
                } elseif ($ids !== []) {
                    $result['status'] = 'mismatch';
                    $result['ids']    = array_values(array_unique($ids));
                }
            } catch (\Throwable $e) {
                $result['status'] = 'error';
                $result['note']   = mb_substr($e->getMessage(), 0, 300);
                Log::error("books:check rule {$rule} failed: " . $e->getMessage());
            }
            $results[] = $result;
        }

        return $results;
    }

    /** Open (or fold into) an incident per broken rule; resolve the incident of every rule that holds. */
    public function record(array $results): void
    {
        $incidents = app(SystemIncidentService::class);
        foreach ($results as $r) {
            $key = 'books_mismatch:' . $r['rule'];
            if ($r['status'] === 'mismatch') {
                $count = count($r['ids']);
                $incidents->report(
                    SystemIncident::TYPE_BOOKS_MISMATCH,
                    $r['severity'],
                    $r['title'],
                    trans_choice(':count record disagrees|:count records disagree', $count, ['count' => $count]) . ': '
                        . implode(', ', array_slice($r['ids'], 0, self::SHOW_IDS)) . ($count > self::SHOW_IDS ? ' …' : '')
                        . '. ' . __('Found by the nightly books check; it clears itself once the books agree.'),
                    ['rule' => $r['rule'], 'count' => $count, 'ids' => array_slice($r['ids'], 0, 100)],
                    $key
                );
            } elseif ($r['status'] === 'error') {
                $incidents->report(
                    SystemIncident::TYPE_BOOKS_MISMATCH,
                    SystemIncident::SEVERITY_WARNING,
                    __('Books check could not run: :title', ['title' => $r['title']]),
                    $r['note'],
                    ['rule' => $r['rule']],
                    $key . ':error'
                );
            } elseif ($r['status'] === 'ok') {
                $this->resolve($key);
                $this->resolve($key . ':error');
            }
        }
    }

    private function resolve(string $key): void
    {
        if (! Schema::hasTable('system_incidents')) {
            return;
        }
        SystemIncident::where('dedup_key', $key)
            ->where('status', '!=', SystemIncident::STATUS_RESOLVED)
            ->get()
            ->each(fn (SystemIncident $i) => $i->forceFill([
                'status'      => SystemIncident::STATUS_RESOLVED,
                'resolved_at' => now(),
                'message'     => trim(($i->message ?? '') . ' ' . __('The books agreed again at :time.', ['time' => now()->format('j M H:i')])),
            ])->save());
    }

    // ── 1. Owner wallet: stored balance = credits − debits in its ledger ─────────────────────────

    private function checkWalletLedger(): ?array
    {
        if (! $this->has('owner_wallets', 'wallet_transactions')) {
            return null;
        }
        $ledger = $this->ledgerByWallet();

        return DB::table('owner_wallets')->get(['id', 'balance'])
            ->filter(fn ($w) => $this->differs((float) $w->balance, $ledger[$w->id] ?? 0.0))
            ->map(fn ($w) => "wallet {$w->id}")->values()->all();
    }

    /** wallet id => credits/refunds minus debits (refund rows are stored negative, so they add as-is). */
    private function ledgerByWallet(): array
    {
        return DB::table('wallet_transactions')
            ->selectRaw("owner_wallet_id, SUM(CASE WHEN type = 'debit' THEN -net_amount WHEN type IN ('credit', 'refund') THEN net_amount ELSE 0 END) AS total")
            ->groupBy('owner_wallet_id')
            ->pluck('total', 'owner_wallet_id')->map(fn ($v) => (float) $v)->all();
    }

    // ── 2. Owner wallet: withdrawal rows = requests still out or paid ───────────────────────────

    private function checkWalletWithdrawals(): ?array
    {
        if (! $this->has('owner_wallets', 'wallet_transactions', 'withdrawal_requests')) {
            return null;
        }
        // A request takes its amount off with one debit row; a rejected/failed one gives it back with a
        // credit that carries no gross amount. What is left out = pending + processing + approved.
        $taken = DB::table('wallet_transactions')
            ->selectRaw("owner_wallet_id, SUM(CASE WHEN type = 'debit' THEN net_amount WHEN type = 'credit' AND gross_amount IS NULL THEN -net_amount ELSE 0 END) AS total")
            ->groupBy('owner_wallet_id')
            ->pluck('total', 'owner_wallet_id')->map(fn ($v) => (float) $v)->all();
        $requested = DB::table('withdrawal_requests')
            ->whereIn('status', ['pending', 'processing', 'approved'])
            ->selectRaw('owner_wallet_id, SUM(amount) AS total')
            ->groupBy('owner_wallet_id')
            ->pluck('total', 'owner_wallet_id')->map(fn ($v) => (float) $v)->all();

        $bad = [];
        foreach (array_unique(array_merge(array_keys($taken), array_keys($requested))) as $walletId) {
            if ($this->differs($taken[$walletId] ?? 0.0, $requested[$walletId] ?? 0.0)) {
                $bad[] = "wallet {$walletId}";
            }
        }

        return $bad;
    }

    // ── 3. Rent: a paid order on the platform's gateway has one credit for its full amount ──────

    private function checkRentCredits(): ?array
    {
        if (! $this->has('orders', 'invoices', 'gateways', 'wallet_transactions')) {
            return null;
        }
        // Platform-routed = the order's gateway is not the invoice owner's own (Order::isPlatformRoutedRent).
        // Trashed gateways and invoices still count: the money went where it went.
        $orders = DB::table('orders')
            ->join('gateways', 'gateways.id', '=', 'orders.gateway_id')
            ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
            ->where('orders.created_at', '>=', $this->since)
            ->selectRaw('orders.id, orders.payment_status, orders.transaction_amount, CASE WHEN gateways.owner_user_id = invoices.owner_user_id THEN 0 ELSE 1 END AS platform')
            ->get()->keyBy('id');
        $credits = DB::table('wallet_transactions')
            ->where('type', 'credit')->where('transaction_source', 'rent')->whereNotNull('invoice_order_id')
            ->where('created_at', '>=', $this->since)
            ->get(['invoice_order_id', 'gross_amount'])->groupBy('invoice_order_id');

        $bad = [];
        foreach ($orders as $order) {
            $mine = $credits->get($order->id, collect());
            $mustHaveOne = (int) $order->platform === 1 && (int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID;
            if ($mustHaveOne && ($mine->count() !== 1 || $this->differs((float) $mine->first()->gross_amount, (float) $order->transaction_amount))) {
                $bad[] = "order {$order->id}";
            } elseif (! $mustHaveOne && $mine->isNotEmpty()) {
                $bad[] = "order {$order->id}";       // credited for money the platform never received
            }
        }
        foreach ($credits->keys() as $orderId) {
            // A recent credit on an order we didn't look at: an older order (judged on its own date)
            // is fine; one with no order on a known gateway is not.
            if (! $orders->has($orderId) && ! DB::table('orders')->where('id', $orderId)->where('created_at', '<', $this->since)->exists()) {
                $bad[] = "order {$orderId}";
            }
        }

        return $bad;
    }

    // ── 4. Shop: the order's state decides how many credits and reversals it may have ───────────

    private function checkShopCredits(): ?array
    {
        if (! $this->has('product_orders', 'wallet_transactions')) {
            return null;
        }
        $rows = DB::table('wallet_transactions')
            ->where('transaction_source', 'marketplace')->whereNotNull('product_order_id')->whereIn('type', ['credit', 'refund'])
            ->get(['product_order_id', 'type', 'net_amount'])->groupBy('product_order_id');

        $bad = [];
        $orders = DB::table('product_orders')->where('created_at', '>=', $this->since)->get(['id', 'payment_status', 'settlement_status', 'refund_status']);
        foreach ($orders as $o) {
            $mine     = $rows->get($o->id, collect());
            $credits  = $mine->where('type', 'credit');
            $reversed = $mine->where('type', 'refund');
            $paid     = (string) $o->payment_status === (string) PRODUCT_ORDER_STATUS_PAID
                || (string) $o->payment_status === (string) PRODUCT_ORDER_STATUS_REFUND_PENDING;
            $refunded = $o->settlement_status === SETTLEMENT_STATUS_REFUNDED || $o->refund_status === REFUND_STATUS_REFUNDED;

            $wrong = $credits->count() > 1
                || $reversed->count() > $credits->count()
                || ($o->settlement_status === SETTLEMENT_STATUS_RELEASED && $credits->count() !== 1)
                || ($o->settlement_status === SETTLEMENT_STATUS_HELD && $credits->isNotEmpty())
                // A standing credit (not reversed) needs a paid order behind it.
                || ($credits->count() > $reversed->count() && ! $paid)
                // Refunded after the owner was credited: the reversal must cancel the credit exactly.
                || ($refunded && $credits->isNotEmpty() && ($reversed->count() !== 1
                    || $this->differs((float) $credits->sum('net_amount') + (float) $reversed->sum('net_amount'), 0.0)));
            if ($wrong) {
                $bad[] = "shop order {$o->id}";
            }
        }
        $older = DB::table('product_orders')->where('created_at', '<', $this->since)->pluck('id')->flip();
        foreach ($rows->keys() as $orderId) {
            if (! $orders->contains('id', $orderId) && ! $older->has($orderId)) {
                $bad[] = "shop order {$orderId}";    // ledger rows for an order that doesn't exist
            }
        }

        return $bad;
    }

    // ── 5. Utility tokens: per owner, token credits = completed token sales ─────────────────────

    private function checkTokenCredits(): ?array
    {
        if (! $this->has('token_purchases', 'property_modules', 'owner_wallets', 'wallet_transactions')) {
            return null;
        }
        $sold = DB::table('token_purchases')
            ->join('property_modules', 'property_modules.id', '=', 'token_purchases.property_module_id')
            ->where('token_purchases.status', 'completed')->where('token_purchases.owner_revenue_net', '>', 0)
            ->where('token_purchases.purchased_at', '>=', $this->since)
            ->selectRaw('property_modules.owner_id AS owner, SUM(token_purchases.owner_revenue_net) AS total')
            ->groupBy('property_modules.owner_id')
            ->pluck('total', 'owner')->map(fn ($v) => (float) $v)->all();
        $credited = DB::table('wallet_transactions')
            ->join('owner_wallets', 'owner_wallets.id', '=', 'wallet_transactions.owner_wallet_id')
            ->where('wallet_transactions.transaction_source', 'token')->where('wallet_transactions.type', 'credit')
            ->where('wallet_transactions.created_at', '>=', $this->since)
            ->selectRaw('owner_wallets.user_id AS owner, SUM(wallet_transactions.net_amount) AS total')
            ->groupBy('owner_wallets.user_id')
            ->pluck('total', 'owner')->map(fn ($v) => (float) $v)->all();

        $bad = [];
        foreach (array_unique(array_merge(array_keys($sold), array_keys($credited))) as $owner) {
            if ($this->differs($sold[$owner] ?? 0.0, $credited[$owner] ?? 0.0)) {
                $bad[] = "owner user {$owner}";
            }
        }

        return $bad;
    }

    // ── 6. Affiliates ────────────────────────────────────────────────────────────────────────────

    /** Each month's summary row = the sum of that month's commission rows (all sources). */
    private function checkAffiliatePeriods(): ?array
    {
        if (! $this->has('affiliate_commissions', 'affiliate_commission_payments')) {
            return null;
        }
        $key = fn ($r) => "{$r->affiliate_id}:{$r->period_year}-{$r->period_month}";
        $earned = $this->live(DB::table('affiliate_commissions'), 'affiliate_commissions')
            ->selectRaw('affiliate_id, period_year, period_month, SUM(commission_amount) AS total')
            ->groupBy('affiliate_id', 'period_year', 'period_month')->get()
            ->mapWithKeys(fn ($r) => [$key($r) => (float) $r->total])->all();
        $summed = DB::table('affiliate_commission_payments')
            ->selectRaw('affiliate_id, period_year, period_month, SUM(total_commission_payout) AS total')
            ->groupBy('affiliate_id', 'period_year', 'period_month')->get()
            ->mapWithKeys(fn ($r) => [$key($r) => (float) $r->total])->all();

        $bad = [];
        foreach (array_unique(array_merge(array_keys($earned), array_keys($summed))) as $k) {
            if ($this->differs($earned[$k] ?? 0.0, $summed[$k] ?? 0.0)) {
                [$affiliate, $period] = explode(':', $k);
                $bad[] = "affiliate {$affiliate} ({$period})";
            }
        }

        return $bad;
    }

    /** Earned minus money spoken for (pending, processing, paid) never goes below zero. */
    private function checkAffiliateBalances(): ?array
    {
        if (! $this->has('affiliate_commission_payments', 'affiliate_withdrawals')) {
            return null;
        }
        $earned = DB::table('affiliate_commission_payments')
            ->selectRaw('affiliate_id, SUM(total_commission_payout) AS total')->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')->map(fn ($v) => (float) $v)->all();
        $reserved = DB::table('affiliate_withdrawals')
            ->whereIn('status', [AFFILIATE_WITHDRAWAL_PENDING, AFFILIATE_WITHDRAWAL_PROCESSING, AFFILIATE_WITHDRAWAL_APPROVED])
            ->selectRaw('affiliate_id, SUM(amount) AS total')->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')->map(fn ($v) => (float) $v)->all();

        $bad = [];
        foreach (array_unique(array_merge(array_keys($earned), array_keys($reserved))) as $affiliate) {
            if (($earned[$affiliate] ?? 0.0) - ($reserved[$affiliate] ?? 0.0) < -self::CENT) {
                $bad[] = "affiliate {$affiliate}";
            }
        }

        return $bad;
    }

    /**
     * An affiliate's cut is a share of OUR commission on the sale, so it can never be larger than what
     * the platform booked on that order (rent: the 1% on the rent portion; shop: the category rate).
     */
    private function checkAffiliateCut(): ?array
    {
        if (! $this->has('affiliate_commissions', 'wallet_transactions') || ! Schema::hasColumn('affiliate_commissions', 'order_id')) {
            return null;
        }
        $ours = [
            AFFILIATE_COMMISSION_SOURCE_RENT => DB::table('wallet_transactions')
                ->where('type', 'credit')->where('transaction_source', 'rent')->whereNotNull('invoice_order_id')
                ->selectRaw('invoice_order_id AS id, SUM(commission_amount) AS total')->groupBy('invoice_order_id')
                ->pluck('total', 'id')->map(fn ($v) => (float) $v)->all(),
            AFFILIATE_COMMISSION_SOURCE_MARKETPLACE => DB::table('wallet_transactions')
                ->where('type', 'credit')->where('transaction_source', 'marketplace')->whereNotNull('product_order_id')
                ->selectRaw('product_order_id AS id, SUM(commission_amount) AS total')->groupBy('product_order_id')
                ->pluck('total', 'id')->map(fn ($v) => (float) $v)->all(),
        ];

        $bad = [];
        $theirs = $this->live(DB::table('affiliate_commissions'), 'affiliate_commissions')
            ->whereIn('source', array_keys($ours))->whereNotNull('order_id')
            ->where('created_at', '>=', $this->since)
            ->selectRaw('source, order_id, SUM(commission_amount) AS total')->groupBy('source', 'order_id')->get();
        foreach ($theirs as $c) {
            // Positive only: a clawed-back order nets to zero or below, which is always allowed.
            if ((float) $c->total > ($ours[$c->source][$c->order_id] ?? 0.0) + self::CENT) {
                $bad[] = ($c->source === AFFILIATE_COMMISSION_SOURCE_RENT ? 'rent order ' : 'shop order ') . $c->order_id;
            }
        }

        return $bad;
    }

    // ── 7. Financing: each cycle's collected = its settlement lines; nothing owed below zero ─────

    private function checkFinancing(): ?array
    {
        if (! $this->has('settlement_cycles', 'settlement_transactions', 'finance_facilities')) {
            return null;
        }
        $lines = DB::table('settlement_transactions')->whereNotNull('settlement_cycle_id')
            ->selectRaw('settlement_cycle_id, SUM(amount) AS total')->groupBy('settlement_cycle_id')
            ->pluck('total', 'settlement_cycle_id')->map(fn ($v) => (float) $v)->all();

        $bad = DB::table('settlement_cycles')->get(['id', 'collected_amount'])
            ->filter(fn ($c) => $this->differs((float) $c->collected_amount, $lines[$c->id] ?? 0.0))
            ->map(fn ($c) => "cycle {$c->id}")->values()->all();

        $owed = DB::table('finance_facilities')
            ->where(fn ($q) => $q->where('outstanding_principal', '<', -self::CENT)
                ->orWhere('outstanding_interest', '<', -self::CENT)
                ->orWhere('outstanding_penalty', '<', -self::CENT))
            ->pluck('id')->map(fn ($id) => "facility {$id}")->all();

        return array_merge($bad, $owed);
    }

    // ── 8. Invoices: paid ⇔ a paid order (or a deposit that settled it) ─────────────────────────

    private function checkInvoicesPaid(): ?array
    {
        if (! $this->has('invoices', 'orders')) {
            return null;
        }
        $paidOrderInvoices = DB::table('orders')->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->whereNotNull('invoice_id')
            ->pluck('invoice_id')->flip()->all();
        $depositSettled = $this->has('deposit_settlement_items')
            ? DB::table('deposit_settlement_items')->whereNotNull('invoice_id')->pluck('invoice_id')->flip()->all()
            : [];

        $bad = [];
        // Judged when touched since the cut-off: an old invoice marked paid today is still checked.
        $invoices = $this->live(DB::table('invoices'), 'invoices')->where('updated_at', '>=', $this->since)->get(['id', 'status'])->keyBy('id');
        foreach ($invoices as $invoice) {
            if ((int) $invoice->status === INVOICE_STATUS_PAID && ! isset($paidOrderInvoices[$invoice->id]) && ! isset($depositSettled[$invoice->id])) {
                $bad[] = "invoice {$invoice->id}";   // marked paid with nothing received behind it
            }
        }
        foreach (array_keys($paidOrderInvoices) as $invoiceId) {
            $invoice = $invoices->get($invoiceId);
            if ($invoice && (int) $invoice->status !== INVOICE_STATUS_PAID) {
                $bad[] = "invoice {$invoiceId}";     // money received, invoice still open
            }
        }

        return $bad;
    }

    // ── 11. B2C payouts: none still waiting for M-Pesa's answer after a day ───────────────────────
    // A payout stays "in progress" until M-Pesa's result (or a person with the statement) decides it;
    // a lost or timed-out answer must not sit there unseen. Fix: php artisan payouts:settle <kind> <id>.

    private function checkPayoutsWaiting(): ?array
    {
        $cutoff = now()->subDay();
        $bad    = [];
        $tables = [
            'withdrawal_requests'   => ['owner-withdrawal', 'status', 'processing'],
            'affiliate_withdrawals' => ['affiliate-withdrawal', 'status', AFFILIATE_WITHDRAWAL_PROCESSING],
            'product_orders'        => ['refund', 'refund_status', REFUND_STATUS_PROCESSING],
            'referral_payouts'      => ['referral', 'status', 'processing'],
        ];
        $any = false;
        foreach ($tables as $table => [$kind, $column, $value]) {
            if (! $this->has($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $any = true;
            foreach (DB::table($table)->where($column, $value)->where('updated_at', '<', $cutoff)->pluck('id') as $id) {
                $bad[] = "{$kind} {$id}";
            }
        }

        return $any ? $bad : null;
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────

    private function has(string ...$tables): bool
    {
        foreach ($tables as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    /** Leave out soft-deleted rows where the table has them. */
    private function live($query, string $table)
    {
        return Schema::hasColumn($table, 'deleted_at') ? $query->whereNull("{$table}.deleted_at") : $query;
    }

    private function differs(float $a, float $b): bool
    {
        return abs(round($a - $b, 2)) > self::CENT;
    }
}
