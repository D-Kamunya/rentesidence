<?php

namespace App\Jobs;

use App\Mail\CustomMail;
use App\Services\SmsMail\MailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * One owner-written email to one recipient ("Email Tenants"). Dispatched with a delay by
 * MailService::sendOwnerMail so owner mail trickles out at a paced rate (60/hour default, like Admin →
 * Affiliates → Outreach) instead of bursting past the host's hourly sending cap. The every-minute queue worker
 * picks each job up as its delay matures. Records the mail history on the actual send.
 */
class SendOwnerMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public function __construct(
        public string $email,
        public array $details,
        public int $ownerUserId,
        public string $plainMessage,
    ) {
    }

    public function handle(): void
    {
        try {
            Mail::to($this->email)->send(new CustomMail($this->details));
            Log::channel('sms-mail')->info('owner-mail owner:' . $this->ownerUserId . ' email:' . $this->email . ' subject:' . $this->details['subject']);
            MailService::historyStore($this->ownerUserId, $this->email, $this->details['subject'], $this->plainMessage, SMS_STATUS_DELIVERED);
        } catch (\Throwable $e) {
            Log::channel('sms-mail')->info($e->getMessage());
            MailService::historyStore($this->ownerUserId, $this->email, $this->details['subject'], $this->plainMessage, SMS_STATUS_FAILED, $e->getMessage());
        }
    }
}
