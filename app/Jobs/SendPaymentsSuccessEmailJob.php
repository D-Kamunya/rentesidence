<?php

namespace App\Jobs;

use App\Services\SmsMail\MailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\EmailTemplate;

class SendPaymentsSuccessEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $emails, $subject, $message, $title, $method, $status, $amount, $paymentType, $duration, $order;

    /**
     * Create a new job instance.
     */
    public function __construct($emails, $subject, $message, $title, $method, $status, $amount,$paymentType, $order = null, $duration = null)
    {
        $this->emails = $emails;
        $this->subject = $subject;
        $this->message = $message;
        $this->title = $title;
        $this->method = $method;
        $this->status = $status;
        $this->amount = $amount;
        $this->duration = $duration;
        $this->order = $order;
        $this->paymentType = $paymentType;
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        $mailService = new MailService;

        if ($this->paymentType == 'subscription') {
            $ownerUserId = $this->order->user_id;
            $template = EmailTemplate::where('owner_user_id', $ownerUserId)
                ->where('category', EMAIL_TEMPLATE_SUBSCRIPTION_SUCCESS)
                ->where('status', ACTIVE)
                ->first();

            if ($template) {
                $customizedFieldsArray = [
                    '{{amount}}' => $this->amount,
                    '{{status}}' => $this->status,
                    '{{duration}}' => $this->duration,
                    '{{gateway}}' => $this->method,
                    '{{app_name}}' => getOption('app_name'),
                ];
                $content = getEmailTemplate($template->body, $customizedFieldsArray);
                $mailService->sendCustomizeMail($this->emails, $template->subject, $content);
            }else {
                $mailService->sendSubscriptionSuccessMail(
                    $this->order->user_id, $this->emails, $this->subject,
                    $this->message, $this->title, $this->method, 
                    $this->status, $this->amount, $this->duration
                );
            }
        }  elseif ($this->paymentType == 'ProductOrder') {
                // Summarise the ordered items (name × qty + thumbnail) so the receipt isn't a bare
                // amount — the buyer sees WHAT they paid for. Guarded: a missing product/image just
                // drops that line, never breaks the receipt.
                $items = [];
                try {
                    $order = $this->order->relationLoaded('orderItems')
                        ? $this->order
                        : \App\Models\ProductOrder::with('orderItems.product')->find($this->order->id);
                    foreach ($order?->orderItems ?? [] as $it) {
                        $items[] = [
                            'name'  => $it->product->name ?? __('Item'),
                            'qty'   => (int) ($it->quantity ?? 1),
                            'image' => $it->product->first_image_url ?? null,
                        ];
                    }
                } catch (\Throwable $e) {
                    $items = [];
                }
                $mailService->sendProductOrderSuccessMail(
                    $this->order->user_id, $this->emails, $this->subject,
                    $this->message, $this->title, $this->method,
                    $this->status, $this->amount, $items
                );
            } elseif ($this->paymentType == 'RentBundle') {
                // One-PIN bundle: ONE email for the whole payment, one PDF receipt per month attached.
                $bundle   = $this->order; // a PaymentBundle
                $invoices = \App\Models\Invoice::whereIn('id', \App\Models\Order::where('bundle_id', $bundle->id)
                        ->where('payment_status', ORDER_PAYMENT_STATUS_PAID)->pluck('invoice_id'))
                    ->orderBy('due_date')->orderBy('id')->get();
                if ($invoices->isNotEmpty()) {
                    $mailService->sendRentPaymentSuccessMail(
                        $bundle->user_id, $this->emails, $this->subject,
                        $this->message, $this->title, $this->method,
                        $this->status, $this->amount,
                        $invoices->pluck('invoice_no')->implode(', '),
                        $invoices->pluck('month')->implode(', '),
                        $bundle->mpesa_transaction_code,
                        $invoices->first()->id,
                        $invoices->pluck('id')->all()
                    );
                }
            } elseif ($this->paymentType == 'RentPayment') {
                // Rent receipt email (mirrors the product order success email). Pull the
                // invoice for the receipt fields; the M-Pesa code lives on the order.
                $invoice = $this->order->invoice ?? \App\Models\Invoice::find($this->order->invoice_id);
                $mailService->sendRentPaymentSuccessMail(
                    $this->order->user_id, $this->emails, $this->subject,
                    $this->message, $this->title, $this->method,
                    $this->status, $this->amount,
                    $invoice?->invoice_no,
                    $invoice?->month,
                    $this->order->mpesa_transaction_code,
                    $invoice?->id
                );
            }
    }
}
