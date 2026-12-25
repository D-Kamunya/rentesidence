<?php

namespace App\Console\Commands;

use App\Models\FileManager;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * PERMANENTLY delete a TENANT account and everything that only exists because of it — for test
 * accounts on a live instance, so testing doesn't leave clutter behind.
 *
 *   php artisan tenant:purge someone@example.com            # shows what would go, asks to confirm
 *   php artisan tenant:purge someone@example.com --dry-run  # report only
 *   php artisan tenant:purge someone@example.com --force    # no prompt (scripts, or a web terminal that can't answer)
 *   php artisan tenant:purge --tenant-id=72 --dry-run       # by tenancy record — for one whose login row is already gone
 *
 * SAFETY:
 *  - Tenant accounts only (never an owner, admin, affiliate, caretaker or partner).
 *  - REFUSES when the account has real MONEY records — a paid invoice, a paid payment, a held deposit
 *    or settlement, a marketplace/utility purchase, or an owner-wallet credit from its payments.
 *    Those feed the owner's wallet ledger and reports; deleting them would make the books disagree.
 *    The refusal lists them so the case can be handled deliberately.
 *  - Unpaid invoices, abandoned (unpaid) payment attempts, agreements (incl. signed), applications,
 *    notices, notifications, tickets, uploads and logs ARE removed.
 *  - Never touches an owner's own records (e.g. the owner's screening log), only the tenant's.
 *  - Everything in one transaction: all of it goes, or none of it.
 *  - --tenant-id finds the tenancy record directly. If its login still exists it's the same as purging by
 *    email; if the login is gone (an orphan left by an old unit-wizard bug), the tenancy and everything tied
 *    to it is removed under the same money check.
 */
class PurgeTenantAccount extends Command
{
    protected $signature = 'tenant:purge {email? : The tenant account email} {--tenant-id= : A tenancy record id instead of an email (works when the login is already gone)} {--dry-run : Report only, delete nothing} {--force : Skip the confirmation prompt}';

    protected $description = 'Permanently delete a tenant account (e.g. a test account) and its footprint — refuses if it holds real money records';

    public function handle(): int
    {
        $email    = trim((string) $this->argument('email'));
        $tenantId = $this->option('tenant-id');
        if (($email === '') === ($tenantId === null || $tenantId === '')) {
            $this->error('Give either an email or --tenant-id=<id>, not both.');
            return self::FAILURE;
        }

        if ($email !== '') {
            $user = User::withTrashed()->where('email', $email)->first();
            if (! $user) {
                $this->error("No account found for {$email}. If its tenancy record is still there (the snapshot's \"no unit\" list), purge it with --tenant-id=<id>.");
                return self::FAILURE;
            }
        } else {
            $tenant = ctype_digit((string) $tenantId) ? DB::table('tenants')->where('id', (int) $tenantId)->first() : null;
            if (! $tenant) {
                $this->error("No tenancy record #{$tenantId}.");
                return self::FAILURE;
            }
            $user = $tenant->user_id ? User::withTrashed()->find($tenant->user_id) : null;
        }

        if ($user && (int) $user->role !== USER_ROLE_TENANT) {
            $this->error("{$user->email} is not a tenant account (role {$user->role}). This command only deletes tenants.");
            return self::FAILURE;
        }

        if ($user) {
            $uid   = (int) $user->id;
            $label = $user->email;
            $tids  = DB::table('tenants')->where('user_id', $uid)->pluck('id')->all();
            $this->info("Tenant account #{$uid} {$user->first_name} {$user->last_name} <{$label}> — " . count($tids) . ' tenancy record(s).');
        } else {
            // Orphan: the login row is gone. Take the tenancy, plus any other tenancy of that same missing login.
            $uid   = (int) ($tenant->user_id ?? 0);
            $tids  = $uid ? DB::table('tenants')->where('user_id', $uid)->pluck('id')->all() : [(int) $tenant->id];
            $label = "tenancy #{$tenant->id}";
            $this->info("Tenancy #{$tenant->id} — its login (user #" . ($uid ?: 'none') . ') no longer exists. ' . count($tids) . ' tenancy record(s): #' . implode(', #', $tids) . '.');
        }

        // ── Money check: refuse rather than break the owner's books ──────────────────────────────
        $blockers = $this->moneyRecords($uid, $tids);
        if ($blockers) {
            $this->error('Not deleted — this account has real money records:');
            foreach ($blockers as $label => $n) {
                $this->line("  • {$label}: {$n}");
            }
            $this->line('These feed the owner\'s wallet and reports. Handle them deliberately before purging.');
            return self::FAILURE;
        }

        $plan = $this->plan($uid, $user, $tids);
        $this->table(['What', 'Rows'], collect($plan)->map(fn ($p) => [$p['label'], $p['count']])->filter(fn ($r) => $r[1] > 0)->values()->all());

        if ($this->option('dry-run')) {
            $this->comment('Dry run — nothing deleted.');
            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm("Permanently delete {$label} and everything above? This cannot be undone.")) {
            // Some web terminals (cPanel's included) never pass the typed answer through, so "yes" reads as no.
            $this->comment('Cancelled — nothing deleted. If you answered yes, this terminal didn\'t pass it on: run the same command with --force.');
            return self::SUCCESS;
        }

        $files = [];
        DB::transaction(function () use ($plan, &$files) {
            foreach ($plan as $p) {
                if ($p['count'] > 0) {
                    if (! empty($p['files'])) {
                        $files = array_merge($files, $p['files']);
                    }
                    ($p['delete'])();
                }
            }
        });

        // Stored files go only after the rows are gone for good.
        foreach ($files as $path) {
            try {
                Storage::delete($path);
            } catch (\Throwable $e) {
                $this->warn("Could not remove file {$path}: " . $e->getMessage());
            }
        }

        $this->info("Deleted {$label} permanently.");
        $this->reportLeftovers($uid, $tids);
        return self::SUCCESS;
    }

    /** @return array<string,int> */
    private function moneyRecords(int $uid, array $tids): array
    {
        $out = [];
        $add = function (string $label, int $n) use (&$out) {
            if ($n > 0) {
                $out[$label] = $n;
            }
        };

        $invoiceIds = $tids ? DB::table('invoices')->whereIn('tenant_id', $tids)->pluck('id')->all() : [];
        $add('Paid invoices', $invoiceIds ? DB::table('invoices')->whereIn('id', $invoiceIds)->where('status', INVOICE_STATUS_PAID)->count() : 0);

        $paidOrders = DB::table('orders')->where('payment_status', ORDER_PAYMENT_STATUS_PAID)
            ->where(fn ($q) => $q->where('user_id', $uid)->when($invoiceIds, fn ($w) => $w->orWhereIn('invoice_id', $invoiceIds)))
            ->pluck('id')->all();
        $add('Paid payments (orders)', count($paidOrders));

        if (Schema::hasTable('wallet_transactions') && Schema::hasColumn('wallet_transactions', 'invoice_order_id')) {
            $orderIds = DB::table('orders')->where(fn ($q) => $q->where('user_id', $uid)->when($invoiceIds, fn ($w) => $w->orWhereIn('invoice_id', $invoiceIds)))->pluck('id')->all();
            $add('Owner wallet entries from its payments', $orderIds ? DB::table('wallet_transactions')->whereIn('invoice_order_id', $orderIds)->count() : 0);
        }
        if ($tids && Schema::hasTable('tenant_deposits')) {
            $add('Deposits (held or settled)', DB::table('tenant_deposits')->whereIn('tenant_id', $tids)->count());
        }
        if ($tids && Schema::hasTable('deposit_settlements')) {
            $add('Deposit settlements', DB::table('deposit_settlements')->whereIn('tenant_id', $tids)->count());
        }
        if (Schema::hasTable('product_orders')) {
            $add('Paid marketplace orders', DB::table('product_orders')->where('user_id', $uid)->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->count());
        }
        if (Schema::hasTable('token_purchases')) {
            $add('Utility token purchases', DB::table('token_purchases')->where('tenant_user_id', $uid)->count());
        }
        if (Schema::hasTable('utility_wallets')) {
            $add('Utility wallets with a balance', DB::table('utility_wallets')->where('tenant_user_id', $uid)->where('balance_units', '>', 0)->count());
        }
        if (Schema::hasTable('transactions')) {
            $add('Payment transactions', DB::table('transactions')->where('user_id', $uid)->count());
        }
        return $out;
    }

    /**
     * Everything to delete, child rows first. Each entry: label, count, delete() closure, optional files.
     *
     * @return array<int, array{label:string, count:int, delete:\Closure, files?:array}>
     */
    private function plan(int $uid, ?User $user, array $tids): array
    {
        $email = trim((string) ($user->email ?? ''));   // email-keyed rows only when there IS an email (never "email IS NULL")
        $plan = [];
        $q = function (string $table) {
            return Schema::hasTable($table) ? DB::table($table) : null;
        };
        $item = function (string $label, ?\Illuminate\Database\Query\Builder $builder, array $files = []) use (&$plan) {
            if (! $builder) {
                return;
            }
            $b = clone $builder;
            $plan[] = ['label' => $label, 'count' => (clone $b)->count(), 'delete' => fn () => (clone $b)->delete(), 'files' => $files];
        };

        // Invoices (all unpaid — the money check guarantees it) + their lines + abandoned payment attempts.
        $invoiceIds = $tids ? DB::table('invoices')->whereIn('tenant_id', $tids)->pluck('id')->all() : [];
        $item('Unpaid invoice lines', $invoiceIds ? $q('invoice_items')?->whereIn('invoice_id', $invoiceIds) : null);
        $orderIds = DB::table('orders')->where(fn ($w) => $w->where('user_id', $uid ?: -1)->when($invoiceIds, fn ($x) => $x->orWhereIn('invoice_id', $invoiceIds)))->pluck('id')->all();
        // STK status checks point at orders (FK) — remove them first.
        $item('Payment status checks', $orderIds && Schema::hasTable('payment_check') ? DB::table('payment_check')->whereIn('invoice_payment_id', $orderIds) : null);
        $item('Unpaid payment attempts', $orderIds ? $q('orders')->whereIn('id', $orderIds) : null);
        $item('Unpaid invoices', $invoiceIds ? $q('invoices')->whereIn('id', $invoiceIds) : null);

        // Agreements (incl. signed — a test account's paperwork) + their audit trail.
        $agreementIds = DB::table('agreements')->where('tenant_user_id', $uid)->pluck('id')->all();
        $item('Agreement audit events', $agreementIds ? $q('agreement_signature_events')?->whereIn('agreement_id', $agreementIds) : null);
        $item('Agreements', $agreementIds ? $q('agreements')->whereIn('id', $agreementIds) : null);

        // Applications + "notify me" captures under this email.
        $item('Tenant applications', $q('house_hunt_applications')?->where(fn ($w) => $w->where('user_id', $uid ?: -1)->orWhere('created_user_id', $uid ?: -1)->when($email !== '', fn ($x) => $x->orWhere('email', $email))->when($tids, fn ($x) => $x->orWhereIn('tenant_id', $tids))));
        $item('Vacancy notify-me requests', $q('vacancy_notify_requests')?->where(fn ($w) => $w->where('converted_user_id', $uid ?: -1)->when($email !== '', fn ($x) => $x->orWhere('email', $email))));

        // Tenancy-side records.
        if ($tids) {
            $kycFiles = [];
            $kycFileIds = [];
            if (Schema::hasTable('kyc_verifications')) {
                foreach (DB::table('kyc_verifications')->whereIn('tenant_id', $tids)->get(['front_id', 'back_id']) as $k) {
                    $kycFileIds = array_merge($kycFileIds, array_filter([$k->front_id, $k->back_id]));
                }
            }
            if ($kycFileIds) {
                foreach (FileManager::whereIn('id', $kycFileIds)->get() as $f) {
                    $kycFiles[] = 'public/' . $f->folder_name . '/' . $f->file_name;
                }
            }
            $item('KYC documents', $q('kyc_verifications')?->whereIn('tenant_id', $tids));
            $item('KYC document files', $kycFileIds ? $q('file_managers')->whereIn('id', $kycFileIds) : null, $kycFiles);
            $item('Notices to vacate', $q('vacation_notices')?->whereIn('tenant_id', $tids));
            $item('Unit transfers', $q('tenant_unit_transfers')?->whereIn('tenant_id', $tids));
            $item('Tenancy details', $q('tenant_details')?->whereIn('tenant_id', $tids));
        }

        // Tickets (+ replies), support conversations.
        $ticketIds = Schema::hasTable('tickets') ? DB::table('tickets')->where('user_id', $uid)->pluck('id')->all() : [];
        $item('Maintenance ticket replies', $q('ticket_replies')?->where(fn ($w) => $w->where('user_id', $uid)->when($ticketIds, fn ($x) => $x->orWhereIn('ticket_id', $ticketIds))));
        $item('Maintenance tickets', $ticketIds ? $q('tickets')->whereIn('id', $ticketIds) : null);
        $supportIds = Schema::hasTable('support_tickets') ? DB::table('support_tickets')->where('requester_user_id', $uid)->pluck('id')->all() : [];
        $item('Support replies', $q('support_ticket_replies')?->where(fn ($w) => $w->where('user_id', $uid)->when($supportIds, fn ($x) => $x->orWhereIn('support_ticket_id', $supportIds))));
        $item('Support tickets', $supportIds ? $q('support_tickets')->whereIn('id', $supportIds) : null);

        // Unpaid marketplace orders' lines (FK) — the orders themselves go in the loop below.
        $productOrderIds = Schema::hasTable('product_orders') ? DB::table('product_orders')->where('user_id', $uid)->pluck('id')->all() : [];
        $item('Unpaid marketplace order lines', $productOrderIds && Schema::hasTable('product_order_items') ? DB::table('product_order_items')->whereIn('product_order_id', $productOrderIds) : null);

        // Personal activity, notifications and logs.
        $item('Notifications', $q('notifications')?->where(fn ($w) => $w->where('user_id', $uid)->orWhere('sender_id', $uid)));
        foreach (['feature_announcement_user' => 'Announcement read marks', 'notice_user' => 'Notice-board read marks', 'user_tours' => 'Guided-tour progress',
                  'kb_article_views' => 'Help-article views', 'blog_comments' => 'Blog comments', 'blog_post_likes' => 'Blog likes', 'blog_post_shares' => 'Blog shares',
                  'mail_histories' => 'Email log', 'sms_histories' => 'SMS log', 'tenant_credit_disputes' => 'Rental-record disputes',
                  'oauth_access_tokens' => 'API tokens', 'oauth_auth_codes' => 'API auth codes', 'utility_wallets' => 'Empty utility wallets',
                  'product_orders' => 'Unpaid marketplace orders'] as $table => $label) {
            $col = $table === 'utility_wallets' ? 'tenant_user_id' : 'user_id';
            $item($label, Schema::hasTable($table) && Schema::hasColumn($table, $col) ? DB::table($table)->where($col, $uid) : null);
        }

        // Profile photo / uploads owned by the user.
        $userFiles = Schema::hasTable('file_managers')
            ? FileManager::where('origin_type', User::class)->where('origin_id', $uid)->get()
            : collect();
        $item('Uploaded files', $userFiles->isNotEmpty() ? DB::table('file_managers')->whereIn('id', $userFiles->pluck('id')) : null,
            $userFiles->map(fn ($f) => 'public/' . $f->folder_name . '/' . $f->file_name)->all());

        // Their rental-record profile (computed from their phone) — only if no one else uses that phone.
        if ($user && Schema::hasTable('tenant_credit_profiles') && $user->contact_number) {
            $phone = app(\App\Services\Screening\TenantCreditProfileService::class)->normalizePhone((string) $user->contact_number);
            $sharedPhone = \App\Support\PhoneNumber::whereLine(DB::table('users')->where('id', '!=', $uid), (string) $user->contact_number)->exists();
            if ($phone !== '' && ! $sharedPhone) {
                $item('Rental-record profile', DB::table('tenant_credit_profiles')->where('identity_key', $phone));
            }
        }

        // Finally the tenancies and the account itself.
        $item('Tenancy records', $tids ? $q('tenants')->whereIn('id', $tids) : null);
        $item('User account', $user ? DB::table('users')->where('id', $uid) : null);

        return $plan;
    }

    /** Anything still pointing at the deleted ids — reported, never silently ignored. */
    private function reportLeftovers(int $uid, array $tids): void
    {
        $checks = [
            'users' => ['created_by'], 'tenants' => ['user_id'], 'house_hunt_applications' => ['user_id', 'created_user_id'],
            'agreements' => ['tenant_user_id'], 'orders' => ['user_id'], 'notifications' => ['user_id', 'sender_id'],
            'tickets' => ['user_id'], 'support_tickets' => ['requester_user_id'],
        ];
        $left = [];
        foreach ($checks as $table => $cols) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($cols as $col) {
                if (Schema::hasColumn($table, $col) && ($n = DB::table($table)->where($col, $uid)->count())) {
                    $left[] = "{$table}.{$col}: {$n}";
                }
            }
        }
        foreach (['invoices', 'tenant_details', 'vacation_notices', 'kyc_verifications'] as $table) {
            if ($tids && Schema::hasTable($table) && ($n = DB::table($table)->whereIn('tenant_id', $tids)->count())) {
                $left[] = "{$table}.tenant_id: {$n}";
            }
        }
        $left ? $this->warn('Still referencing the deleted account: ' . implode(', ', $left)) : $this->info('No leftovers found.');
    }
}
