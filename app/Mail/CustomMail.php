<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class CustomMail extends Mailable
{
    use Queueable, SerializesModels;
    public $content, $subject;

    /**
     * $content['subject'], $content['message'] (HTML).
     * Optional $content['sender'] = ['name' => …, 'email' => …] — set ONLY for mail an owner
     * writes themselves (the manual "Email tenants" tool). It attributes the message to the
     * owner: From reads "<Owner> via <App>", Reply-To goes to the owner, and the body carries
     * an authorship footer — so the platform is never presented as the author.
     */
    public function __construct($content)
    {
        $this->content = $content;
        $this->subject = $content['subject'];
    }

    public function build()
    {
        $mail = $this->view('mail.custom')
            ->subject($this->subject)
            ->with('content', $this->content);

        $sender = $this->content['sender'] ?? null;
        if (!empty($sender['name'])) {
            $app = getOption('app_name') ?: 'Centresidence';
            // Keep OUR address as the envelope sender (SPF/DKIM stay valid); only the display
            // name names the owner. Reply-To routes replies to the owner, not our inbox.
            $mail->from(config('mail.from.address'), $sender['name'] . ' via ' . $app);
            if (!empty($sender['email']) && filter_var($sender['email'], FILTER_VALIDATE_EMAIL)) {
                $mail->replyTo($sender['email'], $sender['name']);
            }
        }

        return $mail;
    }
}
