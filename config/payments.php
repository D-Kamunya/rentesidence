<?php

/*
 * Payment confirmation and reconciliation.
 *
 * status_checkers — one class per payment provider (PaymentStatusChecker). The first that
 *   supports a payment answers for it. Add a provider here when we add one.
 * reconcile.sources — one class per kind of thing a customer pays for (ReconcileSource). Each
 *   lists its own pending payments and settles / fails them through its exactly-once settler.
 *   A new kind of payment = one more source here.
 */
return [
    'status_checkers' => [
        \App\Services\Payment\Status\MpesaStkStatusChecker::class,
    ],

    'reconcile' => [
        // Leave the provider's own callback this long to arrive before we go and ask.
        'after_minutes' => (int) env('PAYMENT_RECONCILE_AFTER_MINUTES', 5),
        // Keep asking this long; after that an admin alert is raised once and we stop.
        'give_up_hours' => (int) env('PAYMENT_RECONCILE_GIVE_UP_HOURS', 24),
        // Per source, per run (provider rate limits).
        'batch' => (int) env('PAYMENT_RECONCILE_BATCH', 40),

        'sources' => [
            \App\Services\Payment\Reconcile\Sources\RentOrderSource::class,
            \App\Services\Payment\Reconcile\Sources\RentBundleSource::class,
            \App\Services\Payment\Reconcile\Sources\ProductOrderSource::class,
            \App\Services\Payment\Reconcile\Sources\SubscriptionOrderSource::class,
            \App\Services\Payment\Reconcile\Sources\CreditTopUpSource::class,
        ],
    ],
];
