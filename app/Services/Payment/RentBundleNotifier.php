<?php

namespace App\Services\Payment;

use App\Jobs\SendPaymentsSuccessEmailJob;
use App\Models\PaymentBundle;
use App\Models\User;
use Illuminate\Support\Collection;

/** The tenant-facing email for a paid one-PIN bundle: ONE email, one PDF receipt per month. */
class RentBundleNotifier
{
    public function paid(PaymentBundle $bundle, Collection $settledOrders): void
    {
        if ((int) getOption('send_email_status', 0) !== ACTIVE || $settledOrders->isEmpty()) {
            return;
        }
        $email = optional(User::find($bundle->user_id))->email;
        if (! $email) {
            return;
        }

        $count = $settledOrders->count();
        SendPaymentsSuccessEmailJob::dispatch(
            [$email],
            trans_choice('{1} Rent paid: 1 month|[2,*] Rent paid: :count months', $count, ['count' => $count]),
            trans_choice('{1} Your payment for 1 month was received.|[2,*] Your one payment covered :count months. Each month\'s receipt is attached.', $count, ['count' => $count]),
            __('Payment received'),
            'mpesa',
            'Paid',
            (float) $settledOrders->sum('amount'),
            'RentBundle',
            $bundle
        );
    }
}
