<?php

namespace App\Services;

use App\Jobs\SendSmsJob;
use App\Mail\Concerns\SendsCsMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The owner-facing messages for the lapse → grace → pause cycle and the marketplace suspension.
 * Bell (with a system sender — the bell inner-joins sender_id) + email for everything; SMS for the
 * three lapse steps, PLATFORM-PAID (null owner) because the owner's own SMS credit may well be 0.
 *
 * Wording rule: there is no auto-renew, so a lapse is "didn't renew", never "payment failed".
 */
class OwnerStandingNotifier
{
    use SendsCsMail;

    public function graceStarted(User $owner, array $standing): void
    {
        $plan = $standing['plan']->name ?? __('your plan');
        $days = (int) ($standing['days_left'] ?? 0);
        $until = optional($standing['grace_ends_at'])->format('j M');

        $this->send($owner,
            __('Your :plan plan has ended', ['plan' => $plan]),
            __('Your :plan plan ended and hasn\'t been renewed. Your account keeps running until :until; after that it pauses — no new invoices or bookings until you renew or switch plan. Your homes stay on show and applications wait for you. Tenants can always pay invoices already issued.', ['plan' => $plan, 'until' => $until]),
            __(':app: your :plan plan has ended. Renew within :days days to keep invoicing and bookings running, or switch to Transaction (no upfront payment): :url', [
                'app' => $this->app(), 'plan' => $plan, 'days' => $days, 'url' => $this->renewUrl()]));
    }

    public function graceMidway(User $owner, array $standing): void
    {
        $days = (int) ($standing['days_left'] ?? 0);
        $until = optional($standing['grace_ends_at'])->format('j M');

        $this->send($owner,
            trans_choice('{1} 1 day left before your account pauses|[2,*] :count days left before your account pauses', $days, ['count' => $days]),
            __('Your plan hasn\'t been renewed yet. On :until your account pauses: auto-invoicing, bookings and your marketplace stop until you renew or switch plan. Your homes stay on show and applications wait for you. Your data stays safe and tenants can still pay invoices already issued.', ['until' => $until]),
            __(':app: :days day(s) left before your account pauses. Renew or switch to Transaction (no upfront payment): :url', [
                'app' => $this->app(), 'days' => $days, 'url' => $this->renewUrl()]));
    }

    public function paused(User $owner, array $standing = []): void
    {
        if (($standing['reason'] ?? null) === OwnerStandingService::REASON_OVER_FREE_CAP) {
            $units = ownerUnitCount($owner->id);
            $cap = (int) freeTierUnitCap();
            $this->send($owner,
                __('Your account is paused'),
                __('You have :u units and the Free plan covers :c, so your account is paused: no new invoices, bookings or marketplace orders. Your homes stay on show and new applications wait for you. Everything you have is safe and viewable, and tenants can still pay invoices already issued. Choose a plan, or switch to the Transaction plan (no upfront payment), to carry on.', ['u' => $units, 'c' => $cap]),
                __(':app: your account is paused: :u units is over the Free plan\'s :c. Choose a plan or switch to Transaction (no upfront payment): :url', [
                    'app' => $this->app(), 'u' => $units, 'c' => $cap, 'url' => $this->renewUrl()]));
            return;
        }
        $this->send($owner,
            __('Your account is paused'),
            __('Your plan wasn\'t renewed, so your account is paused: no new invoices, bookings or marketplace orders. Your homes stay on show and new applications wait for you. Everything you have is safe and viewable, tenants can still pay invoices already issued, and tickets, notices and withdrawals keep working. Renew, or switch to the Transaction plan (no upfront payment), to carry on — nothing is back-billed for the paused months.'),
            __(':app: your account is paused because your plan wasn\'t renewed. Renew or switch to Transaction (no upfront payment) to carry on: :url', [
                'app' => $this->app(), 'url' => $this->renewUrl()]));
    }

    public function marketplaceSuspended(User $owner, string $reason): void
    {
        $this->send($owner,
            __('Your marketplace has been suspended'),
            __('Your marketplace has been suspended by Centresidence. Reason: :reason. Tenants can\'t see or order your products until it\'s lifted. Orders already paid still need to be completed or refunded. To appeal, open a support ticket.', ['reason' => $reason]),
            null, route('owner.products.index'));
    }

    public function marketplaceLifted(User $owner): void
    {
        $this->send($owner,
            __('Your marketplace is open again'),
            __('The suspension on your marketplace has been lifted. Tenants can see and order your products again.'),
            null, route('owner.products.index'));
    }

    private function send(User $owner, string $title, string $body, ?string $sms, ?string $url = null): void
    {
        $url = $url ?? $this->renewUrl();
        try {
            $systemSenderId = (int) (User::where('role', USER_ROLE_ADMIN)->min('id') ?? $owner->id);
            addNotification($title, $body, $url, null, $owner->id, $systemSenderId);
        } catch (\Throwable $e) {
            Log::warning('OwnerStandingNotifier bell failed: ' . $e->getMessage());
        }

        try {
            $this->sendCs([$owner->email], $title, [
                'eyebrow'   => __('Your account'),
                'title'     => $title,
                'preheader' => $title,
                'blocks'    => [
                    ['type' => 'text', 'html' => e($body)],
                    ['type' => 'button', 'label' => $url === $this->renewUrl() ? __('Renew or switch plan') : __('Open Marketplace'), 'url' => $url],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('OwnerStandingNotifier email failed: ' . $e->getMessage());
        }

        if ($sms && ! empty($owner->contact_number)) {
            // Platform-paid (null) — never the owner's credits, which may be exhausted.
            SendSmsJob::dispatch([$owner->contact_number], $sms, null);
        }
    }

    private function renewUrl(): string
    {
        return route('owner.subscription.index');
    }

    private function app(): string
    {
        return getOption('app_name') ?: 'Centresidence';
    }
}
