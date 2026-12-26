<?php

namespace App\Services;

use App\Models\ProductOrder;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

class TenantProductOrderService
{
    use ResponseTrait;

    private function tenantOrdersQuery()
    {
        return ProductOrder::where('user_id', auth()->id());
    }

    public function getAllProductOrders(Request $request)
    {
        $status  = $request->input('status', 'all');
        $search  = $request->input('search', '');
        $perPage = 15;
    
        $query = $this->tenantOrdersQuery()
            ->with(['orderItems.product'])
            ->latest();
    
        // 🔹 Status filter (dual-scope)
        $statusMap = [
            'order_pending'   => 'orderPending',
            'order_completed' => 'orderCompleted',
            'order_cancelled' => 'orderCancelled',
            'payment_pending' => 'paymentPending',
            'payment_paid'    => 'paymentPaid',
            'payment_cancelled' => 'paymentCancelled',
        ];
    
        if (isset($statusMap[$status])) {
            $scope = $statusMap[$status];
            $query->$scope();
        }
    
        // Search — order ID or product name
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_id', 'like', "%{$search}%")
                ->orWhereHas('orderItems.product', function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%");
                });
            });
        }
    
        $response['pageTitle']     = __('All Product Orders');
        $response['productOrders'] = $query->paginate($perPage)->withQueryString();
        $response['activeStatus']  = $status;
        $response['search']        = $search;
    
        // Summary counts (always unfiltered)
        $response['totalProductOrders']          = $this->tenantOrdersQuery()->count();
        $response['totalPendingProductOrders']   = $this->tenantOrdersQuery()->orderpending()->count();
        $response['totalCompleteProductOrders']  = $this->tenantOrdersQuery()->orderCompleted()->count();
        $response['totalCancelledProductOrders'] = $this->tenantOrdersQuery()->ordercancelled()->count();
        $response['totalPaidProductOrders']      = $this->tenantOrdersQuery()->paymentpaid()->count();
        $response['totalBankPendingProductOrders'] = $this->tenantOrdersQuery()
            ->join('gateways', 'product_orders.gateway_id', '=', 'gateways.id')
            ->where('gateways.slug', 'bank')
            ->where('product_orders.payment_status', PRODUCT_ORDER_STATUS_PENDING)
            ->count();
    
        return $response;
    }
}
