<?php

namespace App\Services\Payment;

class MpesaB2CService
{
    use MpesaHelper;

    public function __construct()
    {
        $this->url = config('mpesa.environment') === 'sandbox'
            ? 'https://sandbox.safaricom.co.ke'
            : 'https://api.safaricom.co.ke';

        $this->consumer_key    = config('mpesa.mpesa_consumer_key');
        $this->consumer_secret = config('mpesa.mpesa_consumer_secret');
    }

    /** M-Pesa took the request: the money is on its way; the ResultURL will confirm. */
    public const ACCEPTED = 'accepted';
    /** M-Pesa answered and refused it: no money moved, safe to try again. */
    public const REJECTED = 'rejected';
    /** It never left this server (certificate, credentials, token, no connection): no money moved. */
    public const NOT_SENT = 'not_sent';
    /**
     * We can't tell: the request may have reached M-Pesa (a read timeout, a server error, an answer we
     * can't read). Money MAY move, so the payout must stay in progress and never be sent again until
     * the result callback or a person (payouts:settle, after checking the statement) decides it.
     */
    public const UNKNOWN = 'unknown';

    /**
     * Our own id for one payout attempt. It is stored on the payout BEFORE the request goes out and sent
     * as the OriginatorConversationID (B2C v3 echoes it in the result and timeout callbacks), so a result
     * can always be matched, even when the answer to the request itself was lost.
     */
    public static function newReference(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    /**
     * Send one B2C payment. Never throws. Returns ['outcome' => ACCEPTED|REJECTED|NOT_SENT|UNKNOWN,
     * 'success' => accepted?, 'message', 'reference', 'response']. 'reference' is what the callbacks will
     * carry: M-Pesa's OriginatorConversationID when it answered (equal to $reference on v3), otherwise
     * $reference itself.
     */
    public function send(string $phone, float $amount, string $remarks = 'Owner wallet withdrawal', string $occasion = 'OwnerWithdrawal', ?string $reference = null): array
    {
        $reference = $reference ?: self::newReference();
        $answer    = fn (string $outcome, string $message, ?string $ref = null, array $response = []) => [
            'outcome'   => $outcome,
            'success'   => $outcome === self::ACCEPTED,
            'message'   => $message,
            'reference' => $ref ?: $reference,
            'response'  => $response,
        ];

        // Everything that can fail BEFORE the request leaves: nothing was sent.
        try {
            // Embed a server-only secret in the callback URLs so B2CResult/B2CTimeout can
            // authenticate that a result genuinely came from Safaricom (only Safaricom is
            // given these URLs) — a forged callback can't carry the token. Prevents a
            // beneficiary from faking a payout failure to restore their reserved balance.
            $token = b2cCallbackSecret();

            $payload = [
                'OriginatorConversationID' => $reference,
                'InitiatorName'      => config('mpesa.initiator_name'),
                'SecurityCredential' => $this->encryptInitiatorPassword(config('mpesa.initiator_password')),
                'CommandID'          => 'BusinessPayment',
                'Amount'             => (int) round($amount),
                'PartyA'             => config('mpesa.b2c_shortcode') ?: config('mpesa.shortcode'),
                'PartyB'             => $this->phoneValidator($phone),
                'Remarks'            => $remarks,
                'QueueTimeOutURL'    => $this->withCallbackToken(config('mpesa.b2c_timeout_url'), $token),
                'ResultURL'          => $this->withCallbackToken(config('mpesa.b2c_result_url'), $token),
                'Occasion'           => $occasion,
            ];
            $this->generateAccessToken(); // fetched (or read from cache) now, so a token failure means "not sent"
        } catch (\Throwable $e) {
            return $answer(self::NOT_SENT, $e->getMessage());
        }

        try {
            $response = $this->MpesaRequest($this->url . config('mpesa.b2c_path', '/mpesa/b2c/v3/paymentrequest'), $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // cURL 6 (host not found) and 7 (could not connect): the request never reached M-Pesa.
            // Anything else (a timeout while waiting for the answer) may have been received.
            return preg_match('/cURL error (6|7):/', $e->getMessage())
                ? $answer(self::NOT_SENT, $e->getMessage())
                : $answer(self::UNKNOWN, $e->getMessage());
        } catch (\Throwable $e) {
            return $answer(self::UNKNOWN, $e->getMessage());
        }

        $result = $response->json() ?? [];
        $ref    = $result['OriginatorConversationID'] ?? $result['ConversationID'] ?? null;

        if ($response->successful() && isset($result['ResponseCode']) && (string) $result['ResponseCode'] === '0') {
            return $answer(self::ACCEPTED, (string) ($result['ResponseDescription'] ?? 'Accepted'), $ref, $result);
        }

        // A clear refusal: M-Pesa answered with its own error (a 4xx, or a non-zero ResponseCode).
        $message = (string) ($result['ResponseDescription'] ?? $result['errorMessage'] ?? $response->body());
        if ($response->clientError() || (isset($result['ResponseCode']) && (string) $result['ResponseCode'] !== '0')) {
            return $answer(self::REJECTED, $message, null, $result);
        }

        // A server error or an answer we can't read: M-Pesa may have taken it.
        return $answer(self::UNKNOWN, 'HTTP ' . $response->status() . ': ' . mb_substr($message, 0, 200), null, $result);
    }

    /** Append the callback authenticity token to a B2C Result/Timeout URL. */
    private function withCallbackToken(?string $url, string $token): ?string
    {
        if (empty($url)) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'token=' . urlencode($token);
    }

    private function encryptInitiatorPassword(string $plainPassword): string
    {
        $certPath = config('mpesa.environment') === 'sandbox'
            ? storage_path('app/mpesa/sandbox.cer')
            : storage_path('app/mpesa/production.cer');
    
        if (!file_exists($certPath)) {
            throw new \Exception("B2C certificate not found at: {$certPath}");
        }
    
        $cert   = file_get_contents($certPath);
        $pubKey = openssl_get_publickey($cert);
    
        if (!$pubKey) {
            throw new \Exception("B2C certificate could not be parsed at: {$certPath}");
        }
    
        openssl_public_encrypt($plainPassword, $encrypted, $pubKey, OPENSSL_PKCS1_PADDING);
    
        return base64_encode($encrypted);
    }

}
