<?php

namespace App\Services\Sms;

use App\Models\Owner;
use App\Models\SmsHistory;
use App\Jobs\SendSmsCreditsEmailJob;
use App\Services\Credit\CreditService;
use Illuminate\Support\Facades\Log;

/**
 * SMS-credit domain facade over the shared money rail (CreditService, bucket 'sms'). The
 * atomic balance mechanics, the granted/purchased pool split and idempotent top-ups all
 * live in CreditService; what stays here is SMS-specific: low/zero-balance notifications,
 * the monthly package-grant reset, retry lists, and pricing helpers.
 */
class SmsCreditsService
{
    private const BUCKET = 'sms';

    public static function getOwner(?int $ownerUserId): ?Owner
    {
        return CreditService::getOwner($ownerUserId);
    }

    /** Current credit balance for an owner. */
    public static function balance(?int $ownerUserId): int
    {
        return CreditService::balance(self::BUCKET, $ownerUserId);
    }

    /**
     * Pre-flight check: does the owner have enough SMS credit to cover `$need` messages?
     * Standalone installs (no owner) are unmetered → always true. Use this to warn the
     * owner on the CURRENT page before an owner-initiated send, since the actual deduction
     * happens later in a queued job and would otherwise fail silently.
     */
    public static function hasCredits(?int $ownerUserId, int $need = 1): bool
    {
        if ($ownerUserId === null) {
            return true;
        }

        return self::balance($ownerUserId) >= max(1, $need);
    }

    /**
     * Flash a one-line "SMS not sent — out of credits" warning to the owner on their
     * CURRENT page, for an owner-initiated action whose SMS goes out via a queued job and
     * would otherwise fail silently. Call it right where the SMS is dispatched, passing
     * whether a text was actually attempted (recipient has a phone).
     *
     * No-op unless it's an owner-facing HTTP request that's out of credit: queued jobs and
     * the scheduler run in the console (no page to warn on), and it merges with any warning
     * already flashed so it never clobbers another message. Surfaces via toastr.warning.
     */
    public static function warnIfExhausted(?int $ownerUserId, bool $smsAttempted, ?string $notice = null): void
    {
        if (! $smsAttempted || $ownerUserId === null || app()->runningInConsole()) {
            return;
        }
        if (self::hasCredits($ownerUserId)) {
            return;
        }

        // The toast is for the OWNER (or their caretaker) on their own page. When someone else's
        // request triggered the send — an applicant's instant booking, a tenant's action — it must
        // never land in THEIR session (it showed on an applicant's login screen). Tell the owner
        // through the bell + email instead, at most once a day.
        $actor = auth()->user();
        $ownersSide = $actor && ((int) $actor->id === (int) $ownerUserId
            || ((int) $actor->role === USER_ROLE_MAINTAINER && (int) $actor->owner_user_id === (int) $ownerUserId));
        if (! $ownersSide) {
            self::notifySkippedTexts((int) $ownerUserId);
            return;
        }

        $notice ??= __('Your SMS credit balance is 0, so the text message was not sent. Top up SMS credits to enable text delivery.');
        $existing = trim((string) session()->get('warning'));

        // De-dupe: a bulk action (e.g. invoicing every unit) calls this in a loop — flag once.
        if ($existing !== '' && str_contains($existing, $notice)) {
            session()->flash('warning', $existing); // keep it alive for this redirect
            return;
        }

        session()->flash('warning', $existing !== '' ? $existing . ' ' . $notice : $notice);
    }

    /**
     * Deduct one credit atomically. Returns true on success, false if insufficient. Fires
     * low/zero-balance notifications against a consistent before/after, inside the lock.
     */
    public static function deductOne(int $ownerUserId, string $description = ''): bool
    {
        return CreditService::deductOne(self::BUCKET, $ownerUserId, $description, function ($owner, $before, $after) {
            $threshold = (int) getOption('sms_low_credit_threshold', 30);
            if ($after <= $threshold && $before > $threshold) {
                self::notifyLowCredits($owner, $after);
            }
            if ($after === 0) {
                self::notifyZeroCredits($owner);
            }
        });
    }

    /**
     * Add credits — purchase, manual top-up, or refund. Credits land in the non-expiring
     * purchased pool. Returns the new balance.
     */
    public static function addCredits(
        int    $ownerUserId,
        int    $quantity,
        string $type = 'purchase',
        float  $amountPaid = 0,
        string $reference = '',
        string $description = '',
        ?int   $existingTransactionId = null
    ): int {
        return CreditService::addCredits(self::BUCKET, $ownerUserId, $quantity, [
            'type'                    => $type,
            'amount_paid'             => $amountPaid > 0 ? $amountPaid : null,
            'reference'               => $reference !== '' ? $reference : null,
            'description'             => $description,
            'existing_transaction_id' => $existingTransactionId,
        ]);
    }

    /**
     * RESET the owner's granted (package) SMS allowance for a new period — it does NOT roll
     * over. Purchased credits are untouched. `$credits` may be 0 to clear a leftover
     * allowance. Safe to call on every renewal.
     */
    public static function grantPackageCredits(int $ownerUserId, int $credits, string $packageName): void
    {
        $credits = max(0, $credits);
        CreditService::resetGrantedAllowance(
            self::BUCKET,
            $ownerUserId,
            $credits,
            "Monthly allowance reset to {$credits} from {$packageName} package"
        );
        Log::info("SmsCreditsService: reset granted allowance to {$credits} for owner_user_id={$ownerUserId} from package {$packageName}");
    }

    /**
     * Balance broken into its two pools for display: the resetting monthly allowance and the
     * owner's non-expiring purchased credits (+ the total).
     */
    public static function breakdown(?int $ownerUserId): array
    {
        return CreditService::breakdown(self::BUCKET, $ownerUserId);
    }

    /**
     * Retryable failed messages — blocked by insufficient credits, last N days.
     */
    public static function getRetryableFailed(int $ownerUserId, int $days = 30): \Illuminate\Support\Collection
    {
        return self::blockedQuery($days)->where('owner_user_id', $ownerUserId)
            ->orderByDesc('created_at')
            ->get();
    }

    /** Paginated for the SMS Credits page so a long blocked backlog doesn't overstretch it. */
    public static function getRetryableFailedPaginated(int $ownerUserId, int $perPage = 10, int $days = 30): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return self::blockedQuery($days)->where('owner_user_id', $ownerUserId)
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'failed_page');
    }

    /**
     * Advisory estimate of credits to keep so a full rent cycle reaches every tenant. Per active
     * tenant we assume `sms_advisory_per_tenant` credits (invoice notification ≈2 segments + ~1
     * reminder) plus a `sms_advisory_margin_percent` buffer — both config knobs. Returns the tenant
     * count, suggested balance, current balance and whether they're covered.
     */
    public static function suggestedCredits(int $ownerUserId): array
    {
        $tenants   = \App\Models\Tenant::where('owner_user_id', $ownerUserId)
            ->where('status', TENANT_STATUS_ACTIVE)->count();
        $perTenant = (float) getOption('sms_advisory_per_tenant', 3);
        $marginPct = (float) getOption('sms_advisory_margin_percent', 20);
        $suggested = (int) ceil($tenants * $perTenant * (1 + $marginPct / 100));
        $balance   = self::balance($ownerUserId);

        return [
            'tenants'   => $tenants,
            'suggested' => $suggested,
            'balance'   => $balance,
            'covered'   => ($tenants === 0 || $balance >= $suggested),
            'shortfall' => max(0, $suggested - $balance),
        ];
    }

    /**
     * Invoice-run pre-flight: after a rent-invoice batch, nudge any owner whose SMS balance won't
     * cover one message per invoiced tenant, so they top up and the blocked texts can be retried.
     * Throttled to once/day per owner. Email + in-app (platform → owner), fail-safe.
     *
     * @param array<int,int> $ownerInvoiceCounts owner_user_id => invoices generated this run
     */
    public static function preflightInvoiceRun(array $ownerInvoiceCounts): void
    {
        foreach ($ownerInvoiceCounts as $ownerUserId => $count) {
            if ($count <= 0) {
                continue;
            }
            try {
                $balance = self::balance((int) $ownerUserId);
                if ($balance >= $count) {
                    continue; // enough to reach everyone
                }
                $cacheKey = 'sms_invoice_preflight_' . $ownerUserId;
                if (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
                    continue;
                }
                \Illuminate\Support\Facades\Cache::put($cacheKey, 1, now()->addDay());

                $owner = self::getOwner((int) $ownerUserId);
                if (! $owner || ! $owner->user) {
                    continue;
                }

                $title   = __('Low SMS credits for this invoice run');
                $body    = __('Rent invoices were generated for :count tenant(s), but your SMS balance is :bal — some invoice texts may not send. Top up to reach everyone.', ['count' => $count, 'bal' => $balance]);
                $subject = __('Top up SMS — some invoice notifications may not reach your tenants');
                $message = __('Your monthly rent invoices were generated for :count tenant(s), but your SMS credit balance is :bal, so some invoice-notification texts may not have reached all tenants. Top up your SMS credits to re-send the rest.', ['count' => $count, 'bal' => $balance]);

                SendSmsCreditsEmailJob::dispatch(
                    $owner->user,
                    (object) ['subject' => $subject, 'message' => $message],
                    (object) ['title'   => $title,   'body'    => $body, 'url' => route('owner.sms.credits.index')],
                );
            } catch (\Throwable $e) {
                Log::error('SmsCreditsService: invoice-run pre-flight failed – ' . $e->getMessage());
            }
        }
    }

    /**
     * Owners with a paused SMS backlog — at least one message blocked by insufficient credits in
     * the last N days — as [owner_user_id => blocked_count]. Feeds the scheduled re-engagement
     * digest (SmsPausedDigest): the caller still filters to those STILL out of credit + throttles.
     */
    public static function ownersWithPausedBacklog(int $days): \Illuminate\Support\Collection
    {
        return self::blockedQuery($days)
            ->selectRaw('owner_user_id, COUNT(*) as blocked_count')
            ->groupBy('owner_user_id')
            ->pluck('blocked_count', 'owner_user_id');
    }

    /** Base query: SMS blocked specifically by insufficient credits within the window. */
    private static function blockedQuery(int $days): \Illuminate\Database\Eloquent\Builder
    {
        return SmsHistory::query()
            ->where('status', SMS_STATUS_FAILED)
            ->where('error', 'Insufficient SMS credits')
            ->where('created_at', '>=', now()->subDays(max(1, $days)));
    }

    /**
     * Scheduled re-engagement digest for an owner sitting out of SMS credits with a backlog of
     * messages that couldn't be sent over the last N days. Distinct from the one-time zero-credit
     * notice (fires once at the crossing) and the per-batch summary (fires only when a batch runs):
     * this re-surfaces the growing backlog so a days-stuck owner tops up to resume. Email + in-app
     * only (the owner has no SMS credit to notify by SMS anyway, and it's a platform→owner nudge).
     */
    public static function notifyPausedBacklog(int $ownerUserId, int $count, int $days): void
    {
        try {
            $owner = self::getOwner($ownerUserId);
            if (! $owner || ! $owner->user) {
                return;
            }

            $title   = __('SMS paused — top up to resume');
            $body    = __(':count tenant message(s) could not be sent in the last :days days because your SMS credits ran out. Top up to resume automatic notifications.', ['count' => $count, 'days' => $days]);
            $url     = route('owner.sms.credits.index');
            $subject = __('Your tenant SMS notifications are paused');
            $message = __('Over the last :days days, :count message(s) to your tenants could not be sent because your SMS credit balance is 0. Top up your SMS credits to resume automatic rent reminders and notifications.', ['days' => $days, 'count' => $count]);

            SendSmsCreditsEmailJob::dispatch(
                $owner->user,
                (object) ['subject' => $subject, 'message' => $message],
                (object) ['title'   => $title,   'body'    => $body, 'url' => $url],
            );
        } catch (\Exception $e) {
            Log::error('SmsCreditsService: paused-backlog digest failed – ' . $e->getMessage());
        }
    }

    /**
     * KES amount → how many credits. Priced per the owner's plan (paid domains cheaper);
     * defaults to the signed-in owner so credit surfaces show that owner's rate.
     */
    public static function creditsForAmount(float $amount, ?int $ownerUserId = null): int
    {
        return CreditService::creditsForAmount(self::BUCKET, $amount, $ownerUserId ?? auth()->id());
    }

    /**
     * N credits → KES cost, priced per the owner's plan (defaults to the signed-in owner).
     */
    public static function amountForCredits(int $credits, ?int $ownerUserId = null): float
    {
        return CreditService::amountForCredits(self::BUCKET, $credits, $ownerUserId ?? auth()->id());
    }

    /** KES price per SMS credit for an owner's plan (defaults to the signed-in owner). */
    public static function pricePerUnit(?int $ownerUserId = null): float
    {
        return CreditService::pricePerUnit(self::BUCKET, $ownerUserId ?? auth()->id());
    }

    private static function notifyLowCredits(Owner $owner, int $remaining): void
    {
        try {
            $title   = __('SMS Credits Running Low');
            $body    = __('You have :count SMS credits remaining. Top up to avoid interruptions.', ['count' => $remaining]);
            $url     = route('owner.sms.credits.index');
            $subject = __('Action Required: Your SMS Credits Are Running Low');
            $message = __('You have :count SMS credits remaining. Please top up soon to ensure your tenant notifications continue without interruption.', ['count' => $remaining]);

            SendSmsCreditsEmailJob::dispatch(
                $owner->user,
                (object) ['subject' => $subject, 'message' => $message],
                (object) ['title'   => $title,   'body'    => $body, 'url' => $url],
            );
        } catch (\Exception $e) {
            Log::error('SmsCreditsService: low-credits notify failed – ' . $e->getMessage());
        }
    }

    private static function notifyZeroCredits(Owner $owner): void
    {
        try {
            $title   = __('SMS Credits Exhausted');
            $body    = __('You have 0 SMS credits. Tenant SMS notifications are paused until you top up.');
            $url     = route('owner.sms.credits.index');
            $subject = __('Urgent: SMS Credits Exhausted');
            $message = __('Your SMS credit balance has reached zero. Tenant SMS notifications are currently paused. Top up now to resume sending.');

            SendSmsCreditsEmailJob::dispatch(
                $owner->user,
                (object) ['subject' => $subject, 'message' => $message],
                (object) ['title'   => $title,   'body'    => $body, 'url' => $url],
            );
        } catch (\Exception $e) {
            Log::error('SmsCreditsService: zero-credits notify failed – ' . $e->getMessage());
        }
    }

    /**
     * A text to a tenant was skipped (0 credit) while the owner wasn't the one acting — e.g. an
     * instant booking's login, agreement or pay-now SMS. Bell + email, throttled to once a day so a
     * busy day doesn't flood them.
     */
    private static function notifySkippedTexts(int $ownerUserId): void
    {
        try {
            if (! \Illuminate\Support\Facades\Cache::add('sms-skipped-notice:' . $ownerUserId, 1, now()->addDay())) {
                return;
            }
            $owner = self::getOwner($ownerUserId);
            if (! $owner || ! $owner->user) {
                return;
            }
            $body = __('A text to one of your tenants or applicants wasn\'t sent because your SMS credit is 0. They still got it by email and in the app. Top up so texts go out too.');
            SendSmsCreditsEmailJob::dispatch(
                $owner->user,
                (object) ['subject' => __('Texts to your tenants are being skipped'), 'message' => $body],
                (object) ['title' => __('Texts skipped — SMS credit is 0'), 'body' => $body, 'url' => route('owner.sms.credits.index')],
            );
        } catch (\Throwable $e) {
            Log::error('SmsCreditsService: skipped-texts notify failed – ' . $e->getMessage());
        }
    }

    public static function notifySendSummary(int $ownerUserId, int $sent, int $failed, int $blocked): void
    {
        try {
            $owner = self::getOwner($ownerUserId);
            if (!$owner) return;

            $total   = $sent + $failed + $blocked;
            $title   = __('SMS Send Summary');
            $body    = __(
                ':total SMS attempted — :sent sent, :blocked paused (no credits), :failed failed.',
                ['total' => $total, 'sent' => $sent, 'blocked' => $blocked, 'failed' => $failed]
            );
            $url     = route('owner.sms.credits.index');
            $subject = __('SMS Send Summary: :total Messages Attempted', ['total' => $total]);
            $message = __(
                'Here is a summary of your latest SMS batch: :total attempted, :sent delivered, :blocked paused due to insufficient credits, :failed failed.',
                ['total' => $total, 'sent' => $sent, 'blocked' => $blocked, 'failed' => $failed]
            );

            SendSmsCreditsEmailJob::dispatch(
                $owner->user,
                (object) ['subject' => $subject, 'message' => $message],
                (object) ['title'   => $title,   'body'    => $body, 'url' => $url],
            );
        } catch (\Exception $e) {
            Log::error('SmsCreditsService: send-summary notify failed – ' . $e->getMessage());
        }
    }
}
