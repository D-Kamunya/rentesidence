<?php


namespace App\Services\Payment;

use App\Services\Payment\MpesaHelper;

class MpesaService extends BasePaymentService
{
    
    use MpesaHelper;
    public $url;
    public $consumer_key;
    public $consumer_secret;
    public $shortcode;
    public $passkey;
    public $stkcallback;
    public $payment;

    public function __construct($method, $object)
    {
        parent::__construct($method, $object);
        $this->url = config('mpesa.environment') == 'sandbox'
            ? 'https://sandbox.safaricom.co.ke'
            : 'https://api.safaricom.co.ke';
        $this->payment = $object;
        $this->consumer_key = config('mpesa.mpesa_consumer_key');
        $this->consumer_secret = config('mpesa.mpesa_consumer_secret');
        $this->shortcode = config('mpesa.shortcode');
        $this->passkey = config('mpesa.passkey');
        $this->stkcallback = config('mpesa.callback_url');
        
    }

    public function makePayment($paymentData)
    {
        $customerPhoneNumber = $paymentData['phone'] 
            ?? $paymentData['mpesaNumber'] 
            ?? auth()->user()->contact_number;

        $this->setAmount($paymentData['amount']);
        $mpesaAccount    = $paymentData['mpesaAccount'];
        $amount          = $this->amount;
        // TransactionDesc is a short, restricted Safaricom field (≤13 chars, alphanumeric).
        // A raw routing type like "credit:agreement" (colon and >13 chars) can make Daraja
        // ACCEPT the request yet never deliver the STK prompt. Sanitize to a safe form for
        // the push only — the callback routing below still uses the untouched payment['type'].
        $transaction_desc = substr(preg_replace('/[^A-Za-z0-9 ]/', '', (string) $this->payment['type']), 0, 13) ?: 'Payment';
        $callbackurl     = $this->callbackUrl;

        $callbackWithParams = config('mpesa.callback_url')
            . '?type=' . urlencode($this->payment['type'])
            . '&id='   . urlencode($this->payment['id'])
            // Server-only authenticity token (same secret the B2C/Centresidence callbacks use). The
            // CheckoutRequestID alone is NOT proof: checkout hands it back to the payer's browser,
            // so a payer could otherwise forge a "paid" callback for their own cancelled push.
            . '&token=' . urlencode(b2cCallbackSecret());

        // Money-routing audit trail: WHERE each STK sends money (PartyB) and for what, so routing can
        // always be checked against the books. No phone number (privacy); never blocks the payment.
        try {
            \Illuminate\Support\Facades\Log::info('M-Pesa STK destination', [
                'type'             => $this->payment['type'] ?? null,
                'id'               => $this->payment['id'] ?? null,
                'mpesa_account_id' => $mpesaAccount->id ?? null,
                'account_owner'    => $mpesaAccount->owner_user_id ?? null,
                'party_b'          => ($mpesaAccount->account_type ?? null) === 'PAYBILL'
                    ? 'Paybill ' . ($mpesaAccount->paybill ?? '?') . ' / Acc ' . ($mpesaAccount->account_name ?? '')
                    : 'Till ' . ($mpesaAccount->till_number ?? '?'),
                'amount'           => $amount,
            ]);
        } catch (\Throwable $e) {
        }

        $data['success']      = false;
        $data['redirect_url'] = $callbackurl;
        $data['payment_id']   = '';
        $data['message']      = __(SOMETHING_WENT_WRONG);
        // UNKNOWN = the request may have reached Safaricom (a read timeout, a 5xx, an unreadable answer), so a
        // prompt may still arrive and be paid. The caller must not close the attempt: the signed callback then
        // records it (MpesaController::adoptLostReference). Money sweep round 2, pass 2, 2026-12-27. Before, a
        // timeout threw: the tenant saw an error page and often paid again.
        $data['unknown']      = false;

        try {
            $response = $this->stkpush(
                $customerPhoneNumber,
                $amount,
                $mpesaAccount,
                $transaction_desc,
                $callbackWithParams
            );
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // cURL 6/7 (no DNS / no connection): the request never left, a plain failure. Anything else
            // (28 = timed out waiting for the answer) may have been received.
            $neverSent = (bool) preg_match('/cURL error (6|7)\b/', $e->getMessage());
            $data['unknown'] = ! $neverSent;
            $data['message'] = $neverSent
                ? __('We could not reach M-Pesa. Please try again in a minute.')
                : self::unknownSendMessage();

            return $data;
        }

        $result = json_decode((string)$response, true);
        if (! is_array($result) || (method_exists($response, 'status') && $response->status() >= 500)) {
            $data['unknown'] = true;
            $data['message'] = self::unknownSendMessage();

            return $data;
        }

        try {
            if (isset($result['ResponseCode']) && $result['ResponseCode'] == DEACTIVATE) {
                $data['merchant_request_id'] = $result['MerchantRequestID'];
                $data['checkout_request_id'] = $result['CheckoutRequestID'];
                $data['payment_id']          = $result['CheckoutRequestID'];
                $data['success']             = true;
            } elseif (isset($result['errorMessage'])) {
                $data['message'] = __($result['errorMessage']);
            }
            return $data;
        } catch (\Exception $ex) {
            $data['message'] = $ex->getMessage();
            return $data;
        }
    }

    public static function unknownSendMessage(): string
    {
        return __('We could not confirm that the M-Pesa prompt was sent. Check your phone: if a prompt arrives, approve it and the payment will be recorded. If nothing arrives within a minute, try again.');
    }

    public function paymentConfirmation($checkout_id,$payer_id = null)
    {

        $data['success'] = false;
        $data['data'] = null;

        if ($checkout_id) {

            try{
                $response=$this->stkquery($checkout_id);

                $result = json_decode((string)$response);
                if ($result->ResultCode == DEACTIVATE) {
                    $data['success'] = true;
                    $data['data']['payment_status'] = 'success';
                    $data['data']['payment_method'] = MPESA;
                }elseif ($result->ResultCode != DEACTIVATE && isset($result->ResultDesc)) {
                    $data['data']['error'] = $result->ResultDesc;
                }
            
                return $data;
            }catch(\Exception $e) {
                $data['data']['error'] = $e->getMessage();
                return $data;
            }
        }
        return $data;
    }

}
