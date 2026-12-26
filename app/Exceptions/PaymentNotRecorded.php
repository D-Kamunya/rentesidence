<?php

namespace App\Exceptions;

/**
 * M-Pesa confirmed a payment, but recording it failed and was rolled back whole (nothing saved; the attempt
 * stays pending for the callback or payments:reconcile to settle again). Thrown by the settlers AFTER they
 * raised their own specific alert, so the callback doesn't raise a second, generic one for the same failure.
 */
class PaymentNotRecorded extends \RuntimeException
{
    public function __construct(\Throwable $cause)
    {
        parent::__construct($cause->getMessage(), 0, $cause);
    }
}
