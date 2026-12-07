<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** A tenant's personal rent pay link, re-sent from the property pay card (PayCardService::sendLink). */
class PayLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $propertyName, public string $payUrl)
    {
    }

    public function build()
    {
        return $this->view('mail.pay-link')
            ->subject(__('Your rent payment link · :property', ['property' => $this->propertyName]))
            ->with(['propertyName' => $this->propertyName, 'payUrl' => $this->payUrl]);
    }
}
