<?php

namespace App\Services\Payment;

use App\Models\SystemIncident;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Payment-channel health on the System Health (incidents) page (user request 2026-12-17, after
 * Safaricom's firewall blocked our status queries): when a payment provider is unreachable, blocks
 * us, errors on its side or refuses our credentials, record ONE incident per channel + operation
 * (repeats fold into its count, escalating to critical, which texts the admin); the next success
 * resolves it automatically, so the page shows the channel's CURRENT state.
 *
 * Provider-neutral: M-Pesa (Daraja) reports through MpesaHelper today; a card/bank provider reports
 * the same way with its own channel name. Business refusals (invalid phone, insufficient funds) are
 * not channel failures and must not be reported here.
 */
class PaymentChannelHealth
{
    public const FIREWALL       = 'firewall';
    public const UNREACHABLE    = 'unreachable';
    public const PROVIDER_ERROR = 'provider_error';
    public const AUTH           = 'authentication';

    /** Customer-facing operations go critical (admin texted) sooner than background ones. */
    private const ESCALATE_AT = ['payment prompts' => 3, 'sign-in' => 3, 'payouts' => 3, 'status checks' => 10];

    public function failure(string $channel, string $operation, string $kind, string $detail = ''): void
    {
        try {
            $key = $this->key($channel, $operation);
            $why = match ($kind) {
                self::FIREWALL       => __('the provider’s firewall is blocking our requests'),
                self::UNREACHABLE    => __('the provider cannot be reached (network or timeout)'),
                self::AUTH           => __('the provider refused our credentials'),
                default              => __('the provider returned an error'),
            };

            app(\App\Services\SystemIncidentService::class)->report(
                SystemIncident::TYPE_PAYMENT_CHANNEL,
                SystemIncident::SEVERITY_WARNING,
                __(':channel :operation failing', ['channel' => $channel, 'operation' => $operation]),
                ucfirst($why) . '.' . ($detail !== '' ? ' ' . mb_substr($detail, 0, 300) : '')
                    . ' ' . __('This resolves itself as soon as the next request succeeds.'),
                ['channel' => $channel, 'operation' => $operation, 'kind' => $kind],
                $key,
                1,
                self::ESCALATE_AT[$operation] ?? 5
            );
            Cache::put($this->flag($key), true, now()->addDays(7));
        } catch (\Throwable $e) {
            Log::warning('PaymentChannelHealth::failure could not record: ' . $e->getMessage());
        }
    }

    /** A request on this channel + operation worked: close its open incident, if there is one. */
    public function ok(string $channel, string $operation): void
    {
        $key = $this->key($channel, $operation);
        if (! Cache::get($this->flag($key))) {
            return; // nothing open: no query on the hot path
        }
        try {
            SystemIncident::where('dedup_key', $key)
                ->where('status', '!=', SystemIncident::STATUS_RESOLVED)
                ->get()
                ->each(fn (SystemIncident $i) => $i->forceFill([
                    'status'      => SystemIncident::STATUS_RESOLVED,
                    'resolved_at' => now(),
                    'message'     => trim(($i->message ?? '') . ' ' . __('Recovered automatically at :time.', ['time' => now()->format('j M H:i')])),
                ])->save());
            Cache::forget($this->flag($key));
        } catch (\Throwable $e) {
            Log::warning('PaymentChannelHealth::ok could not resolve: ' . $e->getMessage());
        }
    }

    private function key(string $channel, string $operation): string
    {
        return SystemIncident::TYPE_PAYMENT_CHANNEL . ':' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $channel . '-' . $operation));
    }

    private function flag(string $key): string
    {
        return 'payment-channel-open:' . $key;
    }
}
