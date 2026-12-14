<?php

namespace App\Services\Payment\Status;

/**
 * Asks ONE payment provider whether a payment went through. Add a provider by adding a class and
 * listing it in config('payments.status_checkers'); nothing else changes.
 */
interface PaymentStatusChecker
{
    /** Can this checker answer for a payment made through $gatewaySlug with this provider reference? */
    public function supports(string $gatewaySlug, string $reference): bool;

    /** Never throws: an unreachable provider is PaymentStatus::unknown(). */
    public function check(string $reference): PaymentStatus;
}
