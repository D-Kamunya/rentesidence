<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Models\AffiliateWithdrawal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendWalletNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public object $emailData,
        public object $notificationData,
        public WithdrawalRequest|AffiliateWithdrawal|null $withdrawal = null,
        public bool $sendSms = true   // affiliate flows pass false to stay email-only (SMS cost)
    ) {}

    /**
     * Queue it, but never let a queue problem surface as a money failure. By the time we notify, the
     * balance has already moved: telling the owner "failed, try again" would have them withdraw twice.
     */
    public static function notify(...$args): void
    {
        try {
            static::dispatch(...$args);
        } catch (\Throwable $e) {
            Log::error('Wallet notification could not be queued: ' . $e->getMessage());
        }
    }

    public function handle(): void
    {
        try {
            // ── In-app notification ──────────────────────────────────
            DB::table('notifications')->insert([
                'title'      => $this->notificationData->title,
                'body'       => $this->notificationData->body,
                'url'        => $this->notificationData->url,
                'is_seen'    => 0,
                'user_id'    => $this->recipient->id,
                'sender_id'  => $this->recipient->id, // system-to-self; adjust if you have a system user id
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // ── Email notification (branded CS shell, respects mail gate) ──
            if ($this->recipient->email) {
                \App\Services\SmsMail\MailService::sendMail(
                    [$this->recipient->email],
                    $this->emailData->subject,
                    $this->emailData->message,
                    null
                );
            }

            // ── SMS notification (skipped when sendSms=false, e.g. affiliate) ──
            $phone = $this->sendSms
                ? ($this->recipient->contact_number ?: getOption('app_contact_number'))
                : null;

            if (!empty($phone)) {
                // Cost discipline: keep the SMS link-free (≤1 segment). The email + in-app
                // notification already carry the wallet deep-link; a full URL here would push
                // the message to multiple segments and burn extra credits.
                SendSmsJob::dispatch(
                    [$phone],
                    $this->emailData->message,
                    $this->recipient->id
                );
            }

        } catch (\Exception $e) {
            Log::error('SendWalletNotificationJob failed: ' . $e->getMessage(), [
                'recipient_id'  => $this->recipient->id,
                'withdrawal_id' => $this->withdrawal?->id,
            ]);
        }
    }
}