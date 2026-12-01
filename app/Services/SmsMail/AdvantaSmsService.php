<?php

namespace App\Services\SmsMail;

use App\Services\Sms\SmsCreditsService;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Services\Payment\MpesaHelper;
use App\Helper\SmsHelper;
use App\Models\User;

class AdvantaSmsService
{
    use ResponseTrait;
    use MpesaHelper;

    public static function sendSms($numbers = [], $message = null, $ownerUserId = null)
    {
        $apikey    = getOption('ADVANTA_API_KEY');
        $partnerID = getOption('ADVANTA_PARTNER_ID');
        $shortcode = getOption('ADVANTA_SHORT_CODE');
    
        if (getOption('ADVANTA_STATUS', 0) != 1) {
            return __('SMS setting not enabled');
        }
    
        if (!count($numbers)) {
            return __('No number found');
        }

        // Drop suppressed (test / seed / invalid) numbers before they reach the gateway — sending to
        // them gets the batch rejected and erodes our sender reputation / delivery rate.
        $numbers = SmsGuard::filter($numbers);
        if (!count($numbers)) {
            return __('No number found');
        }

        // GSM-7 safety net: downgrade smart punctuation (em/en dash, curly quotes, ellipsis, nbsp)
        // to plain ASCII BEFORE sending. A single non-GSM-7 char forces the whole message into
        // UCS-2 encoding, which halves the per-segment limit (70 vs 160) and silently doubles the
        // credit cost. Normalising here means no individual SMS string can ever regress that.
        $message = self::normalizeGsm7((string) $message);

        // Brand guard: every SMS leaves under the shared sender ID (currently CRYLAC), so the BODY must
        // say who it's from. Idempotent — a message that already names the app (the usual case) is
        // untouched, and a retry of an already-prefixed message is never double-prefixed.
        $message = self::ensureBrand($message);

        // Credit gate is only active for owner-initiated sends.
        // null  → system/platform SMS (e.g. Centresidence → owner) — skip gate
        // admin → role check fails                                  — skip gate
        // owner → role check passes                                 — apply gate
        $creditCheckEnabled = false;
    
        if (!is_null($ownerUserId)) {
            $user               = User::find($ownerUserId);
            $creditCheckEnabled = $user && $user->role == USER_ROLE_OWNER;
        }
    
        $sentCount        = 0;
        $failedCount      = 0;
        $blockedByCredits = 0;
        $failureReasons   = []; // per-number failure messages, to tell "bad numbers" from "gateway down"
    
        foreach ($numbers as $number) {
    
            // ── Credit gate ───────────────────────────────────────
            if ($creditCheckEnabled) {
                $canSend = SmsCreditsService::deductOne(
                    $ownerUserId,
                    'SMS to ' . $number . ' — ' . mb_substr($message, 0, 60)
                );
    
                if (!$canSend) {
                    $blockedByCredits++;
                    SmsHelper::historyStore(
                        $ownerUserId, $shortcode, $apikey, $partnerID,
                        $number, $message, SMS_STATUS_FAILED,
                        'Insufficient SMS credits'
                    );
                    Log::channel('sms-mail')->warning(
                        "SMS blocked — insufficient credits for owner_user_id={$ownerUserId}, number={$number}"
                    );
                    continue;
                }
            }
    
            // ── Send ──────────────────────────────────────────────
            try {
                $payload = [
                    'apikey'    => $apikey,
                    'partnerID' => $partnerID,
                    'message'   => $message,
                    'shortcode' => $shortcode,
                    'mobile'    => (new self())->phoneValidator($number),
                ];
    
                $response = Http::post('https://quicksms.advantasms.com/api/services/sendsms/', $payload);
    
                if ($response->ok() && isset($response['responses'][0])) {
                    $responseData = $response['responses'][0];
    
                    if ($responseData['response-code'] == 200) {
                        Log::channel('sms-mail')->info('SMS sent successfully: ' . json_encode($responseData));
                        SmsHelper::historyStore($ownerUserId, $shortcode, $apikey, $partnerID, $number, $message, SMS_STATUS_DELIVERED);
                        $sentCount++;
                    } else {
                        throw new Exception('SMS failed: ' . $responseData['response-description']);
                    }
                } else {
                    throw new Exception('Unexpected API response: ' . $response->body());
                }
    
            } catch (Exception $e) {
                // Refund the credit if the send itself failed after deduction
                if ($creditCheckEnabled) {
                    SmsCreditsService::addCredits(
                        $ownerUserId, 1, 'refund', 0, '',
                        'Refund — send failed for ' . $number
                    );
                }
                SmsHelper::historyStore($ownerUserId, $shortcode, $apikey, $partnerID, $number, $message, SMS_STATUS_FAILED, $e->getMessage());
                Log::channel('sms-mail')->error('Error sending SMS: ' . $e->getMessage());
                $failureReasons[] = $e->getMessage();
                $failedCount++;
            }
        }
    
        // ── Notify owner if any were blocked ─────────────────────
        if ($creditCheckEnabled && $blockedByCredits > 0) {
            SmsCreditsService::notifySendSummary($ownerUserId, $sentCount, $failedCount, $blockedByCredits);
        }

        // SMS-infrastructure incident: a whole batch failed to send with NOTHING getting
        // through and nothing merely credit-blocked — that's the gateway being down / a bad
        // API key, not one stray invalid number. This is where credential/OTP/reminder SMS
        // all die silently otherwise. Genuine-not-transient is handled downstream: it opens
        // as critical but only pages once it has happened twice (threshold), and repeats
        // aggregate onto one growing incident. Fail-safe — never breaks the send path.
        if ($sentCount === 0 && $failedCount > 0 && $blockedByCredits === 0) {
            try {
                // Name the REAL cause. A transport-level error ("Unexpected API response") means the
                // gateway/key is the problem; a per-recipient rejection ("SMS failed: …") means the
                // GATEWAY REJECTED THE NUMBERS — most often invalid / unreachable / test numbers. The
                // old message always blamed the gateway, which misled when the numbers were the issue.
                $transportErrors  = count(array_filter($failureReasons, fn ($r) => str_starts_with((string) $r, 'Unexpected API response')));
                $numberRejections = $failedCount - $transportErrors;
                $sample           = (string) ($failureReasons[0] ?? '');

                if ($transportErrors === 0 && $numberRejections > 0) {
                    $title = 'SMS delivery is failing — recipient numbers rejected';
                    $desc  = 'An SMS batch failed because the gateway REJECTED every recipient number — '
                        . 'most often that means the numbers are invalid, unreachable, or test/fake numbers. '
                        . 'If the numbers are genuine, check the country-code format or the gateway/API key. '
                        . 'Gateway said: "' . \Illuminate\Support\Str::limit(preg_replace('/^SMS failed:\s*/', '', $sample), 140) . '".';
                } else {
                    $title = 'SMS delivery is failing';
                    $desc  = 'An SMS batch failed to send with nothing delivered — the SMS gateway may be down or the '
                        . 'API key rejected. Credential, OTP and reminder texts are affected.';
                }

                app(\App\Services\SystemIncidentService::class)->report(
                    \App\Models\SystemIncident::TYPE_COMMS_FAILURE,
                    \App\Models\SystemIncident::SEVERITY_CRITICAL,
                    $title,
                    $desc,
                    ['failed' => $failedCount, 'number_rejections' => $numberRejections, 'transport_errors' => $transportErrors, 'sample' => $sample],
                    \App\Models\SystemIncident::TYPE_COMMS_FAILURE . ':sms',
                    2 // page only after it recurs — a single transient batch failure won't
                );
            } catch (\Throwable $e) {
                // incident recording must never disrupt SMS sending
            }
        }

        return 'success';
    }

    /**
     * Make sure an SMS names the platform. Prefixes "<App>: " only when the body doesn't already
     * mention it. Cost note: an owner pays ONE credit per SMS whatever its length; only the 160-char
     * GSM-7 segment count (our gateway cost) moves, and only for messages that were already >145 chars.
     */
    public static function ensureBrand(string $message): string
    {
        $brand = trim((string) getOption('app_name')) ?: 'Centresidence';
        if (stripos($message, $brand) !== false || stripos($message, 'centresidence') !== false) {
            return $message;
        }
        return $brand . ': ' . ltrim($message);
    }

    /**
     * Map the common non-GSM-7 "smart" punctuation that sneaks in from copy-paste/typography to
     * its plain-ASCII equivalent, so an SMS stays on the 160-char GSM-7 segment size instead of
     * collapsing to UCS-2's 70. Punctuation-only — it never touches legitimate message content
     * (e.g. a non-Latin locale still encodes as it must); it only removes needless cost.
     */
    public static function normalizeGsm7(string $message): string
    {
        return strtr($message, [
            "\u{2014}" => '-',    // — em dash
            "\u{2013}" => '-',    // – en dash
            "\u{2018}" => "'",    // ‘ left single quote
            "\u{2019}" => "'",    // ’ right single quote / apostrophe
            "\u{201C}" => '"',    // “ left double quote
            "\u{201D}" => '"',    // ” right double quote
            "\u{2026}" => '...',  // … ellipsis
            "\u{00A0}" => ' ',    // non-breaking space
        ]);
    }
}