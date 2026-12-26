<?php

namespace App\Services;

use App\Models\OwnerPackage;
use App\Models\Package;
use App\Models\SubscriptionOrder;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\DB;

class OwnerSubscriptionOrderService
{
    use ResponseTrait;

    /**
     * The owner label for an order row. ESCAPED (this column is rendered raw by DataTables, so an
     * owner-set name/email must never inject markup into the admin table) and graceful: a missing or
     * blank user — e.g. an orphaned order whose user was hard-deleted — shows a traceable
     * "Unknown owner (#id)" instead of a bare "()".
     */
    private function ownerLabel($order): string
    {
        $name  = trim((string) ($order->first_name ?? '') . ' ' . (string) ($order->last_name ?? ''));
        $email = trim((string) ($order->email ?? ''));

        if ($name !== '' && $email !== '') {
            return e($name) . ' <span class="text-muted">(' . e($email) . ')</span>';
        }
        if ($name !== '') {
            return e($name);
        }
        if ($email !== '') {
            return e($email);
        }

        return '<span class="text-muted">' . __('Unknown owner') . ' (#' . (int) ($order->user_id ?? 0) . ')</span>';
    }

    public function getAllData($request)
    {
        $orders = SubscriptionOrder::query()
            ->leftJoin('packages', 'subscription_orders.package_id', '=', 'packages.id')
            ->leftJoin('gateways', 'subscription_orders.gateway_id', '=', 'gateways.id')
            ->leftJoin('users', 'subscription_orders.user_id', '=', 'users.id')
            ->leftJoin('file_managers', ['subscription_orders.deposit_slip_id' => 'file_managers.id', 'file_managers.origin_type' => (DB::raw("'App\\\Models\\\Order'"))])
            ->select(['subscription_orders.*', 'packages.name as packageName', 'gateways.title as gatewayTitle', 'gateways.slug as gatewaySlug', 'file_managers.file_name', 'file_managers.folder_name', 'users.first_name', 'users.last_name', 'users.email'])
            ->orderByDesc('subscription_orders.id');

        return datatables($orders)
            ->addIndexColumn()
            ->addColumn('package', function ($order) {
                return '<h6>' . $order->packageName . '</h6>';
            })
            ->addColumn('name', function ($order) {
                return $this->ownerLabel($order);
            })
            ->addColumn('date', function ($order) {
                return $order->created_at->format('Y-m-d h:i');
            })
            ->addColumn('amount', function ($order) {
                return currencyPrice($order->total);
            })
            ->addColumn('gateway', function ($order) {
                if ($order->change_type === \App\Services\Subscription\PlanChangeQuote::GIFT) {
                    return '<p>' . __('Gift (assigned by admin)') . '</p>';
                }
                if ($order->gatewaySlug == 'bank') {
                    return '<a href="' . getFileUrl($order->folder_name, $order->file_name) . '" title="Bank slip download" download>' . $order->gatewayTitle . '</a>';
                }
                if ($order->gatewaySlug == 'mpesa') {
                    if ($order->mpesa_transaction_code !== null) {
                        return '<p> Mpesa Transaction Code</p>';
                    }else{
                        return '<p> Mpesa STK</p>';
                    }
                }
                return $order->gatewayTitle;
            })
            ->addColumn('mpesa_transaction_code', function ($order) {
                // STK-paid orders now carry the real receipt (saved from the callback); show a
                // dash when there genuinely is none (bank/manual/free/pending) instead of blank.
                return $order->mpesa_transaction_code ?: '—';
            })
            ->addColumn('status', function ($order) {
                if ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
                    return '<div class="status-btn status-btn-blue font-13 radius-4">Paid</div>';
                } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                    return '<div class="status-btn status-btn-red font-13 radius-4">Pending</div>';
                } else {
                    return '<div class="status-btn status-btn-orange font-13 radius-4">Cancelled</div>';
                }
            })
            ->addColumn('action', function ($order) {
                $html = '<div class="tbl-action-btns d-inline-flex">';
                if ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                    $html .= '<button type="button" class="p-1 tbl-action-btn view" data-id="' . $order->id . '" title="View"><span class="iconify" data-icon="carbon:view-filled"></span></button>';
                    if ($order->gatewaySlug == 'bank') {
                        $html .= '<a href="' . getFileUrl($order->folder_name, $order->file_name) . '"  class="p-1 tbl-action-btn" title="' . __('Bank slip download') . '" download><span class="iconify" data-icon="fa6-solid:download"></span></a>';
                    }
                    if ($order->gatewaySlug == 'bank' || $order->gatewaySlug == 'cash' || ($order->gatewaySlug == 'mpesa' && $order->mpesa_transaction_code != null)){
                        $html .= '<button type="button" class="p-1 tbl-action-btn orderPayStatus" data-id="' . $order->id . '" title="' . __('Payment Status Change') . '"><span class="iconify" data-icon="fluent:text-change-previous-20-filled"></span></button>';
                    }
                } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
                    $html .= '<button type="button" class="p-1 tbl-action-btn view" data-id="' . $order->id . '" title="' . __('View') . '"><span class="iconify" data-icon="carbon:view-filled"></span></button>';
                }
                $html .= '</div>';
                return $html;
            })
            ->rawColumns(['package', 'name', 'status', 'gateway', 'action'])
            ->make(true);
    }

    public function getByStatus($request)
    {
        $status = 0;
        if ($request->status == 'paid') {
            $status = ORDER_PAYMENT_STATUS_PAID;
        } else if ($request->status == 'pending') {
            $status = ORDER_PAYMENT_STATUS_PENDING;
        } else if ($request->status == 'bank') {
            $status = ORDER_PAYMENT_STATUS_PENDING;
        } else if ($request->status == 'cancelled') {
            $status = ORDER_PAYMENT_STATUS_CANCELLED;
        }
        $orders = SubscriptionOrder::query()
            ->leftJoin('packages', 'subscription_orders.package_id', '=', 'packages.id')
            ->leftJoin('gateways', 'subscription_orders.gateway_id', '=', 'gateways.id')
            ->leftJoin('users', 'subscription_orders.user_id', '=', 'users.id')
            ->leftJoin('file_managers', ['subscription_orders.deposit_slip_id' => 'file_managers.id', 'file_managers.origin_type' => (DB::raw("'App\\\Models\\\Order'"))])
            ->orderByDesc('subscription_orders.id');

        if ($request->status == 'bank') {
            $orders->whereNotNull('subscription_orders.deposit_slip_id');
        }
        $orders = $orders->select(['subscription_orders.*', 'packages.name as packageName', 'gateways.title as gatewayTitle', 'gateways.slug as gatewaySlug', 'file_managers.file_name', 'file_managers.folder_name', 'users.first_name', 'users.last_name', 'users.email'])
            ->where('subscription_orders.payment_status', $status);

        return datatables($orders)
            ->addIndexColumn()
            ->addColumn('package', function ($order) {
                return '<h6>' . $order->packageName . '</h6>';
            })
            ->addColumn('name', function ($order) {
                return $this->ownerLabel($order);
            })
            ->addColumn('date', function ($order) {
                return $order->created_at->format('Y-m-d h:i');
            })
            ->addColumn('amount', function ($order) {
                return currencyPrice($order->total);
            })
            ->addColumn('gateway', function ($order) {
                if ($order->change_type === \App\Services\Subscription\PlanChangeQuote::GIFT) {
                    return '<p>' . __('Gift (assigned by admin)') . '</p>';
                }
                if ($order->gatewaySlug == 'bank') {
                    return '<a href="' . getFileUrl($order->folder_name, $order->file_name) . '" title="Bank slip download" download>' . $order->gatewayTitle . '</a>';
                }
                if ($order->gatewaySlug == 'mpesa') {
                    if ($order->mpesa_transaction_code !== null) {
                        return '<p> Mpesa Transaction Code</p>';
                    }else{
                        return '<p> Mpesa STK</p>';
                    }
                }
                return $order->gatewayTitle;
            })
            ->addColumn('mpesa_transaction_code', function ($order) {
                // STK-paid orders now carry the real receipt (saved from the callback); show a
                // dash when there genuinely is none (bank/manual/free/pending) instead of blank.
                return $order->mpesa_transaction_code ?: '—';
            })
            ->addColumn('status', function ($order) {
                if ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
                    return '<div class="status-btn status-btn-blue font-13 radius-4">Paid</div>';
                } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                    return '<div class="status-btn status-btn-red font-13 radius-4">Pending</div>';
                } else {
                    return '<div class="status-btn status-btn-orange font-13 radius-4">Cancelled</div>';
                }
            })
            ->addColumn('action', function ($order) {
                $html = '<div class="tbl-action-btns d-inline-flex">';
                if ($order->payment_status == ORDER_PAYMENT_STATUS_PENDING) {
                    $html .= '<button type="button" class="p-1 tbl-action-btn view" data-id="' . $order->id . '" title="' . __('View') . '"><span class="iconify" data-icon="carbon:view-filled"></span></button>';
                    if ($order->gatewaySlug == 'bank') {
                        $html .= '<a href="' . getFileUrl($order->folder_name, $order->file_name) . '"  class="p-1 tbl-action-btn" title="' . __('Bank slip download') . '" download><span class="iconify" data-icon="fa6-solid:download"></span></a>';
                    } 
                    if ($order->gatewaySlug == 'bank' || $order->gatewaySlug == 'cash' || ($order->gatewaySlug == 'mpesa' && $order->mpesa_transaction_code != null)){
                        $html .= '<button type="button" class="p-1 tbl-action-btn orderPayStatus" data-id="' . $order->id . '" title="' . __('Payment Status Change') . '"><span class="iconify" data-icon="fluent:text-change-previous-20-filled"></span></button>';
                    }
                } elseif ($order->payment_status == ORDER_PAYMENT_STATUS_PAID) {
                    $html .= '<button type="button" class="p-1 tbl-action-btn view" data-id="' . $order->id . '" title="' . __('View') . '"><span class="iconify" data-icon="carbon:view-filled"></span></button>';
                }
                $html .= '</div>';
                return $html;
            })
            ->rawColumns(['package', 'name', 'status', 'gateway', 'action'])
            ->make(true);
    }

    public function orderGetInfo($id)
    {
        try {
            return SubscriptionOrder::query()
                ->join('gateways', 'subscription_orders.gateway_id', '=', 'gateways.id')
                ->select(['subscription_orders.*', 'gateways.title as gatewayTitle'])
                ->where('subscription_orders.id', $id)
                ->first();
        } catch (Exception $e) {
            $message = getErrorMessage($e, $e->getMessage());
            return $this->error([], $message);
        }
    }

    /**
     * Admin confirms (or cancels) a plan payment made by hand: bank slip, cash, or a typed-in M-Pesa code.
     *
     * Money sweep round 3 (trusting the wrong fact), 2026-12-27. The screen only offers this on those orders,
     * but the server took any status for any order:
     *  - a PAID order could go back to pending or cancelled while its plan stayed active; set back to pending,
     *    an M-Pesa prompt order was picked up again by payments:reconcile (Safaricom still says paid) and the
     *    plan was activated a second time, and pending → paid again extended it again for the same payment;
     *  - an M-Pesa PROMPT order (no typed code) could be marked paid with no receipt at all, or cancelled
     *    while its prompt was still open (a late payment then had no pending order to land on);
     *  - one typed-in M-Pesa code could pay for two plans.
     * Now: a paid order is final; prompt orders are settled or closed only by M-Pesa's answer (callback,
     * page fallback, reconcile); a typed code must match and must not already pay for something else; and
     * "paid" goes through SubscriptionOrderSettler, the same activation as every M-Pesa path (affiliate
     * commission, landlord-referral confirmation and the owner's notice included).
     */
    public function orderPaymentStatusChange($request)
    {
        $status = (string) $request->status;
        if (! in_array($status, [(string) ORDER_PAYMENT_STATUS_PENDING, (string) ORDER_PAYMENT_STATUS_PAID, (string) ORDER_PAYMENT_STATUS_CANCELLED], true)) {
            return $this->error([], __('Choose Pending, Paid or Cancelled.'));
        }
        $status = (int) $status;

        DB::beginTransaction();
        try {
            // Locked first, then read: a double tap's second request sees what the first one did.
            $order = SubscriptionOrder::where('id', $request->id)->lockForUpdate()->firstOrFail();

            if ((int) $order->payment_status === ORDER_PAYMENT_STATUS_PAID) {
                DB::rollBack();

                return $status === ORDER_PAYMENT_STATUS_PAID
                    ? $this->success([], __('This order has already been processed.'))
                    : $this->error([], __('A paid order can\'t be changed: the plan it paid for is active.'));
            }

            $slug      = (string) \App\Models\Gateway::where('id', $order->gateway_id)->value('slug');
            $typedCode = strtoupper(trim((string) $order->mpesa_transaction_code));
            $byHand    = in_array($slug, ['bank', 'cash'], true)
                || ($slug === 'mpesa' && $typedCode !== '' && empty($order->payment_id));
            if (! $byHand) {
                DB::rollBack();

                return $this->error([], __('This order is paid through an M-Pesa prompt: only M-Pesa\'s answer can mark it paid or close it. It is checked with M-Pesa automatically every few minutes.'));
            }

            // Marking a typed-code order paid: the admin retypes the code from the statement, and it must not have
            // paid for anything already. Cancelling one (a wrong or fake code) needs neither.
            if ($typedCode !== '' && $status === ORDER_PAYMENT_STATUS_PAID) {
                if (! hash_equals($typedCode, strtoupper(trim((string) $request->input('mpesa_transaction_code'))))) {
                    DB::rollBack();

                    return $this->error([], __('The submitted Mpesa transaction code does not match the order'));
                }
                if ($usedBy = self::paidReceiptInUse($typedCode)) {
                    DB::rollBack();

                    return $this->error([], __('This M-Pesa code has already paid for :what. One payment can\'t pay twice.', ['what' => $usedBy]));
                }
            }

            if ($status === ORDER_PAYMENT_STATUS_PAID) {
                // The same exactly-once activation as the M-Pesa paths (renewal continues from the current end, a
                // prorated upgrade keeps its renewal date; commission, referral and the owner's notice inside).
                app(\App\Services\Payment\SubscriptionOrderSettler::class)->settle($order);
            } else {
                $order->payment_status = $status;
                $order->save();
            }
            DB::commit();

            return $this->success([], __(UPDATED_SUCCESSFULLY));
        } catch (Exception $e) {
            DB::rollBack();
            $message = getErrorMessage($e, $e->getMessage());

            return $this->error([], $message);
        }
    }

    /**
     * Where a receipt code already paid for something (a PAID record of any kind), or null. Called only for an
     * order that is not paid itself. Typed-in codes are compared without case or surrounding spaces.
     */
    public static function paidReceiptInUse(string $code): ?string
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }
        $tables = [
            'orders'              => ['payment_status', ORDER_PAYMENT_STATUS_PAID, 'rent payment'],
            'payment_bundles'     => ['status', \App\Models\PaymentBundle::STATUS_PAID, 'combined rent payment'],
            'product_orders'      => ['payment_status', ORDER_PAYMENT_STATUS_PAID, 'shop order'],
            'subscription_orders' => ['payment_status', ORDER_PAYMENT_STATUS_PAID, 'plan order'],
        ];
        foreach ($tables as $table => [$statusColumn, $paid, $label]) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table) || ! \Illuminate\Support\Facades\Schema::hasColumn($table, 'mpesa_transaction_code')) {
                continue;
            }
            $hit = DB::table($table)
                ->whereRaw('UPPER(TRIM(mpesa_transaction_code)) = ?', [$code])
                ->where($statusColumn, $paid)
                ->value('id');
            if ($hit) {
                return $label . ' #' . $hit;
            }
        }

        return null;
    }

    public function getAllUserPackageByUser($userId = null)
    {
        $userId = !is_null($userId) ? $userId : auth()->id();
        $orders = OwnerPackage::query()
            ->join('packages', 'owner_packages.package_id', '=', 'packages.id')
            ->join('orders', 'subscription_orders.id', '=', 'owner_packages.order_id')
            ->where('owner_packages.user_id', $userId)
            ->select(['owner_packages.*', 'packages.name as packageName', 'subscription_orders.total'])
            ->get();
        return $this->success($orders);
    }

    public function getPendingOrderByUser($userId = null)
    {
        $userId = !is_null($userId) ? $userId : auth()->id();
        return SubscriptionOrder::query()
            ->leftJoin('packages', 'subscription_orders.package_id', '=', 'packages.id')
            ->leftJoin('gateways', 'subscription_orders.gateway_id', '=', 'gateways.id')
            ->leftJoin('users', 'subscription_orders.user_id', '=', 'users.id')
            ->leftJoin('file_managers', ['subscription_orders.deposit_slip_id' => 'file_managers.id', 'file_managers.origin_type' => (DB::raw("'App\\\Models\\\Order'"))])
            ->select(['subscription_orders.*', 'packages.name as packageName', 'gateways.title as gatewayTitle', 'gateways.slug as gatewaySlug', 'file_managers.file_name', 'file_managers.folder_name'])
            ->where('subscription_orders.user_id', $userId)
            ->get();
    }
}
