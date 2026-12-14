<?php

namespace App\Services\Payment\Reconcile;

use Carbon\CarbonInterface;

/** One payment still waiting for its provider's answer, as a ReconcileSource lists it. */
final class PendingPayment
{
    public function __construct(
        public readonly string $source,      // the ReconcileSource key, e.g. 'rent'
        public readonly int $id,             // the row's id in that source's table
        public readonly string $gateway,     // provider slug, e.g. 'mpesa'
        public readonly string $reference,   // the provider's id for this payment (STK CheckoutRequestID)
        public readonly CarbonInterface $startedAt,
        public readonly string $label,       // human description for an admin alert (no tenant personal data)
    ) {
    }
}
