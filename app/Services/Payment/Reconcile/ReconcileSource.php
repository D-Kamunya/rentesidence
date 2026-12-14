<?php

namespace App\Services\Payment\Reconcile;

use App\Services\Payment\Status\PaymentStatus;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One kind of thing a customer pays for (rent, a bundle, a shop order, a plan, credits…).
 *
 * The reconciler asks each source for payments still pending, asks the provider about each, and
 * hands the answer back. A source MUST settle and fail through the same exactly-once path its
 * live callback uses, so the reconciler racing a late callback can never count money twice.
 */
interface ReconcileSource
{
    /** Short stable key stored with each check ('rent', 'bundle', …). */
    public function key(): string;

    /**
     * Payments still pending that started between $since and $until, oldest first.
     *
     * @return Collection<int, PendingPayment>
     */
    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection;

    /** The provider says paid. @return bool true when THIS call settled it (false: already settled). */
    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool;

    /** The provider says final failure (no money moved). @return bool true when THIS call closed it. */
    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool;
}
