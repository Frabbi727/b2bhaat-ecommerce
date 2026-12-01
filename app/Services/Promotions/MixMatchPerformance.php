<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\FlashSaleProduct;
use App\Models\MixMatchOffer;
use App\Models\ReturnRequest;
use Illuminate\Support\Facades\DB;

/**
 * What a Mix & Match offer has sold so far. Returned units are those on approved refund returns, as PartialReturnService counts them. Parcels that were cancelled are left out, the same way flash sale
 * units are counted.
 */
class MixMatchPerformance
{
    /**
     * @return array{orders: int, units: int, discount: float, net_sales: float, returned_units: int}
     */
    public function for(MixMatchOffer $offer): array
    {
        $lines = DB::table('order_items')
            ->join('sub_orders', 'sub_orders.id', '=', 'order_items.sub_order_id')
            ->join('fulfillment_statuses', 'fulfillment_statuses.id', '=', 'sub_orders.fulfillment_status_id')
            ->where('order_items.mix_match_offer_id', $offer->id)
            ->where('fulfillment_statuses.slug', '!=', FlashSaleProduct::CANCELLED_FULFILLMENT_SLUG);

        $totals = (clone $lines)
            ->selectRaw('COUNT(DISTINCT sub_orders.parent_order_id) as orders')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units')
            ->selectRaw('COALESCE(SUM(order_items.unit_price * order_items.quantity), 0) as net_sales')
            ->selectRaw('COALESCE(SUM(CASE WHEN order_items.mix_match_percent IS NOT NULL AND order_items.original_unit_price IS NOT NULL THEN (order_items.original_unit_price - order_items.unit_price) * order_items.quantity ELSE 0 END), 0) as discount')
            ->first();

        $returnedUnits = (clone $lines)
            ->join('return_request_items', 'return_request_items.order_item_id', '=', 'order_items.id')
            ->join('return_requests', 'return_requests.id', '=', 'return_request_items.return_request_id')
            ->where('return_requests.status', ReturnRequest::STATUS_APPROVED)
            ->where('return_requests.requested_action', 'refund')
            ->sum('return_request_items.quantity');

        return [
            'orders' => (int) ($totals->orders ?? 0),
            'units' => (int) ($totals->units ?? 0),
            'discount' => round((float) ($totals->discount ?? 0), 2),
            'net_sales' => round((float) ($totals->net_sales ?? 0), 2),
            'returned_units' => (int) $returnedUnits,
        ];
    }
}
