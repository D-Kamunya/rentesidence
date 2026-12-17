<?php

namespace App\Services\Payment;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;

trait MpesaHelper
{

    public $url;
    public $consumer_key;
    public $consumer_secret;
    public $shortcode;
    public $passkey;
    public $stkcallback;

    public function __construct()
    {
        $this->url = config('mpesa.environment') == 'sandbox'
            ? 'https://sandbox.safaricom.co.ke'
            : 'https://api.safaricom.co.ke';

        $this->consumer_key = config('mpesa.mpesa_consumer_key');
        $this->consumer_secret = config('mpesa.mpesa_consumer_secret');
        $this->shortcode = config('mpesa.shortcode');
        $this->passkey = config('mpesa.passkey');
        $this->stkcallback = config('mpesa.callback_url');
    }

    public function confirm (Request $request){
        Log::info($request->getContent());
        error_log($request->all());
    }

    /**
     * Daraja OAuth token, CACHED until shortly before it expires (tokens live 3599 s). Fetching one on
     * every call doubled our traffic and tripped Safaricom's Incapsula firewall (2026-12-17), which then
     * answers with an HTML block page instead of JSON. The cache key includes the environment URL and
     * the consumer key, so sandbox/production or rotated credentials never reuse a stale token. A failed
     * fetch is never cached. $fresh forces a new token (after Safaricom rejects the cached one).
     */
    public function generateAccessToken(bool $fresh = false)
    {
        $consumer_key    = config('mpesa.mpesa_consumer_key');
        $consumer_secret = config('mpesa.mpesa_consumer_secret');
        $cacheKey        = self::accessTokenCacheKey((string) $this->url, (string) $consumer_key);

        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $url    = $this->url . '/oauth/v1/generate?grant_type=client_credentials';
        $health = app(PaymentChannelHealth::class);

        try {
            $response = Http::withBasicAuth($consumer_key, $consumer_secret)->get($url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $health->failure('M-Pesa', 'sign-in', PaymentChannelHealth::UNREACHABLE, $e->getMessage());
            throw $e;
        }

        $result = json_decode($response);
        $token  = data_get($result, 'access_token');

        if (is_string($token) && $token !== '') {
            $life = (int) (data_get($result, 'expires_in') ?: 3599);
            Cache::put($cacheKey, $token, now()->addSeconds(max(60, $life - 300)));
            $health->ok('M-Pesa', 'sign-in');
        } else {
            Cache::forget($cacheKey);
            $health->failure('M-Pesa', 'sign-in', $this->failureKind($response) ?? PaymentChannelHealth::AUTH, 'HTTP ' . $response->status());
        }

        return $token;
    }

    public static function accessTokenCacheKey(string $baseUrl, string $consumerKey): string
    {
        return 'mpesa:token:' . sha1($baseUrl . '|' . $consumerKey);
    }

    public function LipaNaMpesaPassword()
    {
        $timestamp = Carbon::rawParse('now')->format('YmdHis');

        return base64_encode($this->shortcode . $this->passkey . $timestamp);
    }

    /**
     * The account reference the payer sees in the STK prompt for a TILL payment. Daraja allows 12
     * characters, and it must never read like an agency ("we are infrastructure, not management"):
     * a short, neutral label for WHAT is being paid. (Paybills keep the owner's own account name.)
     */
    public function stkAccountReference(?string $purpose): string
    {
        $p = strtolower((string) $purpose);
        foreach ([
            'rent' => 'RENT', 'product' => 'MARKETPLACE', 'subscription' => 'SUBSCRIPTION',
            'credit' => 'CREDITS', 'token' => 'TOKENS', 'settle' => 'REPAYMENT',
            'down' => 'DOWN PAYMENT', 'infra' => 'BILL', 'bill' => 'BILL',
        ] as $needle => $label) {
            if (str_contains($p, $needle)) {
                return $label;
            }
        }

        return 'PAYMENT';
    }

        public function stkpush($phonenumber, $amount, $mpesa_account, $transaction_desc, $callbackurl = null)
    {
        $url = $this->url . '/mpesa/stkpush/v1/processrequest';
        $transactionType = $mpesa_account->account_type == 'PAYBILL' ? 'CustomerPayBillOnline' : 'CustomerBuyGoodsOnline';
        $partyB = $mpesa_account->account_type == 'PAYBILL' ? $mpesa_account->paybill : $mpesa_account->till_number;
        $accountReference = $mpesa_account->account_type == 'PAYBILL' ? $mpesa_account->account_name : $this->stkAccountReference($transaction_desc);
        $data = [
            'BusinessShortCode' => $this->shortcode, 
            'Password' => $this->lipaNaMpesaPassword(),
            'Timestamp' => Carbon::rawParse('now')->format('YmdHis'),
            'Amount' => (int) $amount,
            'PhoneNumber' => $this->phoneValidator($phonenumber),
            'PartyA' => $this->phoneValidator($phonenumber),
            'TransactionDesc' => $transaction_desc, 
            'TransactionType' => $transactionType,
            'PartyB' =>$partyB,
            'AccountReference' =>$accountReference, 
        ];

        if (!is_null($callbackurl) && is_null($this->stkcallback)) {
            $data += [
                'CallBackURL' => $callbackurl,
            ];
        } elseif (is_null($callbackurl) && !is_null($this->stkcallback)) {
            $data += [
                'CallBackURL' => $this->stkcallback,
            ];
        } elseif (!is_null($callbackurl) && !is_null($this->stkcallback)) {
            $data += [
                'CallBackURL' => $callbackurl,
            ];
        } else {
            throw CallbackException::make(
                'callback_url',
                'Ensure you have set a Callback URL in the mpesa config file'
            );
        }

        return $this->MpesaRequest($url, $data);
    }

    public function MpesaRequest($url, $body)
    {
        $health    = app(PaymentChannelHealth::class);
        $operation = self::operationOf((string) $url);

        try {
            $response = Http::withToken((string) $this->generateAccessToken())
                ->acceptJson()
                ->post($url, $body);

            // Safaricom rejected the cached token (revoked, expired early, credentials rotated): fetch a
            // fresh one and retry ONCE.
            if ($this->tokenRejected($response)) {
                $response = Http::withToken((string) $this->generateAccessToken(true))
                    ->acceptJson()
                    ->post($url, $body);
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $health->failure('M-Pesa', $operation, PaymentChannelHealth::UNREACHABLE, $e->getMessage());
            throw $e;
        }

        // System Health: a channel failure (firewall, provider down, credentials) opens/updates an
        // incident; a normal answer, even a business refusal, means the channel works.
        if ($kind = $this->failureKind($response)) {
            $health->failure('M-Pesa', $operation, $kind, 'HTTP ' . $response->status());
        } else {
            $health->ok('M-Pesa', $operation);
        }

        return $response;
    }

    /** Which part of the M-Pesa channel a Daraja URL belongs to, in words for the incidents page. */
    public static function operationOf(string $url): string
    {
        return match (true) {
            str_contains($url, 'stkpushquery') => 'status checks',
            str_contains($url, 'stkpush')      => 'payment prompts',
            str_contains($url, '/b2c/')        => 'payouts',
            str_contains($url, '/b2b/')        => 'business payments',
            default                            => 'requests',
        };
    }

    /**
     * Null when the channel answered normally (incl. a business refusal like a bad phone number);
     * otherwise what kind of channel failure this is.
     */
    private function failureKind($response): ?string
    {
        $body = (string) $response->body();
        if (stripos($body, '<html') !== false || stripos($body, 'Incapsula') !== false) {
            return PaymentChannelHealth::FIREWALL;
        }
        if ($response->status() === 401 || $response->status() === 403) {
            return PaymentChannelHealth::AUTH;
        }
        if ($response->status() >= 500 && ! str_starts_with((string) data_get(json_decode($body), 'errorCode', ''), '500.001.1001')) {
            return PaymentChannelHealth::PROVIDER_ERROR; // (500.001.1001 = "still processing", a normal answer)
        }

        return null;
    }

    private function tokenRejected($response): bool
    {
        if ($response->status() === 401) {
            return true;
        }
        $code = (string) data_get(json_decode((string) $response->body()), 'errorCode', '');

        return $code === '404.001.03'; // "Invalid Access Token"
    }

    public function phoneValidator($phoneno)
    {
        // Some validations for the phonenumber to format it to the required format
        $phoneno = (substr($phoneno, 0, 1) == '+') ? str_replace('+', '', $phoneno) : $phoneno;
        $phoneno = (substr($phoneno, 0, 1) == '0') ? preg_replace('/^0/', '254', $phoneno) : $phoneno;
        $phoneno = (substr($phoneno, 0, 1) == '7') ? "254{$phoneno}" : $phoneno;
        return $phoneno;
    }

    public function stkquery($checkoutRequestId)
    {
        $post_data = [
            'BusinessShortCode' => $this->shortcode,
            'Password' => $this->lipaNaMpesaPassword(),
            'Timestamp' => Carbon::rawParse('now')->format('YmdHis'),
            'CheckoutRequestID' => $checkoutRequestId,
        ];

        $url = $this->url . '/mpesa/stkpushquery/v1/query';

        return $this->MpesaRequest($url, $post_data);
    }
}
