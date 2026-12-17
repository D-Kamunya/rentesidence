<?php

namespace App\Services\Payment\Status;

use App\Services\Payment\MpesaStkService;
use Illuminate\Support\Facades\Log;

/**
 * M-Pesa STK push: asks Safaricom (stkpushquery) with the PLATFORM credentials, because every STK
 * push is sent from the platform shortcode whichever account receives the money.
 *
 * Only codes known to be final count as FAILED; anything unrecognised is UNKNOWN, so a code we
 * haven't seen can never cancel an order that might have been paid.
 */
class MpesaStkStatusChecker implements PaymentStatusChecker
{
    /** Final "no money moved" result codes. */
    private const FAILED_CODES = [
        '1',    // insufficient balance
        '1001', // another transaction already in process for this subscriber
        '1019', // transaction expired
        '1025', // error sending the push
        '1032', // cancelled by the payer
        '1037', // payer unreachable / no answer
        '2001', // wrong PIN
        '9999', // error sending the push
    ];

    /** "Still processing" answers. */
    private const PENDING_CODES = ['4999'];
    private const PENDING_ERROR_CODES = ['500.001.1001'];

    public function supports(string $gatewaySlug, string $reference): bool
    {
        // Every STK CheckoutRequestID starts ws_CO_. Anything else (a typed M-Pesa code, another
        // provider's id) is not ours to query.
        return strtolower($gatewaySlug) === 'mpesa' && str_starts_with($reference, 'ws_CO_');
    }

    public function check(string $reference): PaymentStatus
    {
        try {
            $raw = app(MpesaStkService::class)->stkquery($reference);
            $r   = json_decode((string) $raw);
        } catch (\Throwable $e) {
            Log::warning('M-Pesa STK status query failed', ['reference' => $reference, 'error' => $e->getMessage()]);

            return PaymentStatus::unknown(null, $e->getMessage());
        }

        if (! is_object($r)) {
            // Safaricom's Incapsula firewall answers with an HTML page when it thinks we're too chatty.
            return stripos((string) $raw, '<html') !== false
                ? PaymentStatus::unknown(PaymentStatus::BLOCKED, 'provider firewall blocked the query')
                : PaymentStatus::unknown(null, 'unreadable answer');
        }

        if (isset($r->ResultCode)) {
            $code = (string) $r->ResultCode;
            $desc = isset($r->ResultDesc) ? (string) $r->ResultDesc : null;

            return match (true) {
                $code === '0'                              => PaymentStatus::paid($code, $desc),
                in_array($code, self::FAILED_CODES, true)  => PaymentStatus::failed($code, $desc),
                in_array($code, self::PENDING_CODES, true) => PaymentStatus::pending($code, $desc),
                default                                    => PaymentStatus::unknown($code, $desc),
            };
        }

        $errorCode = isset($r->errorCode) ? (string) $r->errorCode : null;
        $errorDesc = isset($r->errorMessage) ? (string) $r->errorMessage : null;

        return in_array($errorCode, self::PENDING_ERROR_CODES, true)
            ? PaymentStatus::pending($errorCode, $errorDesc)
            : PaymentStatus::unknown($errorCode, $errorDesc);
    }
}
