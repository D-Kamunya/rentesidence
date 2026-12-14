<?php

namespace App\Services\Payment\Reconcile\Sources;

use App\Models\OwnerCreditTransaction;
use App\Services\Credit\CreditService;
use App\Services\Payment\Reconcile\PendingPayment;
use App\Services\Payment\Reconcile\ReconcileSource;
use App\Services\Payment\Status\PaymentStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Prepaid credit top-ups (SMS, agreements, …). CreditService::addCredits with the pending row's id
 * credits only on the pending→success transition, exactly as the callback does.
 */
class CreditTopUpSource implements ReconcileSource
{
    public function key(): string
    {
        return 'credit';
    }

    public function pending(CarbonInterface $since, CarbonInterface $until, int $limit): Collection
    {
        return OwnerCreditTransaction::query()
            ->where('status', 'pending')
            ->whereNotNull('reference')
            ->whereBetween('created_at', [$since, $until])
            ->orderBy('created_at')
            ->limit($limit)
            ->get(['id', 'bucket', 'reference', 'created_at'])
            ->map(fn ($t) => new PendingPayment(
                $this->key(), (int) $t->id, 'mpesa', (string) $t->reference,
                Carbon::parse($t->created_at), ucfirst((string) $t->bucket) . ' credit top-up #' . $t->id
            ));
    }

    public function settlePaid(PendingPayment $payment, PaymentStatus $status): bool
    {
        $row = OwnerCreditTransaction::find($payment->id);
        if (! $row || $row->status !== 'pending') {
            return false;
        }

        CreditService::config($row->bucket); // reject an unknown bucket
        CreditService::addCredits($row->bucket, (int) $row->owner_user_id, (int) $row->quantity, [
            'type'                    => 'purchase',
            'amount_paid'             => (float) $row->amount_paid,
            'reference'               => $row->reference,
            'payment_id'              => $row->payment_id,
            'description'             => $row->description,
            'existing_transaction_id' => $row->id,
        ]);

        return $row->fresh()->status === 'success';
    }

    public function markFailed(PendingPayment $payment, PaymentStatus $status): bool
    {
        return OwnerCreditTransaction::where('id', $payment->id)
            ->where('status', 'pending')
            ->update(['status' => 'failed', 'updated_at' => now()]) === 1;
    }
}
