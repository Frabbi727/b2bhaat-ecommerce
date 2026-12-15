<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Cart\CouponService;
use Illuminate\Support\Collection;

/**
 * ORD-1: an order's status is worked out from its parcels (sub-orders), never set by hand.
 *
 * - Every parcel cancelled or returned → Cancelled (a paid order becomes Refunded).
 * - Every parcel finished and at least one delivered → Completed.
 * - Any parcel still waiting or on its way → the order stays open; an order wrongly marked Cancelled or Completed
 *   goes back to Processing.
 */
class OrderStatusReconciler
{
    /** Parcel states that end without the goods staying with the buyer. */
    public const UNDELIVERED_END_STATES = ['cancelled', 'returned'];

    /** Order states that are only correct once every parcel has finished. */
    public const CLOSED_ORDER_STATES = ['cancelled', 'completed'];

    public function reconcile(Order $order): void
    {
        // Two parcels finishing at the same moment must not both decide from a stale view of the order.
        $order = Order::whereKey($order->getKey())->lockForUpdate()->with(['orderStatus', 'paymentStatus'])->first();

        if (! $order) {
            return;
        }

        $parcelStates = $order->subOrders()->with('fulfillmentStatus')->get()
            ->map(fn ($subOrder): ?string => $subOrder->fulfillmentStatus?->slug);

        if ($parcelStates->isEmpty()) {
            return;
        }

        $currentState = $order->orderStatus?->slug;
        $expectedState = self::expectedStatusSlug($parcelStates, $currentState);

        if ($expectedState !== null) {
            $this->setStatus($order, $expectedState);
        }

        // Every parcel ended undelivered: settle the coupon and payment status even when the order already said Cancelled
        if (($expectedState ?? $currentState) !== 'cancelled') {
            return;
        }

        // AR-04: nothing was delivered or sent back, so the coupon use is given back (a return keeps it spent)
        if ($parcelStates->every(fn (?string $state): bool => $state === 'cancelled')) {
            app(CouponService::class)->releaseForOrder($order);
        }

        // AR-05: the payment status says "Refunded" only once the refunds are paid out (RefundService)
        app(RefundService::class)->syncPaymentStatus($order);
    }

    /**
     * The order status the parcels call for, or null when the order's status already fits them (or it has no parcels).
     *
     * @param  Collection<int, ?string>  $parcelStates  each parcel's fulfillment status slug
     */
    public static function expectedStatusSlug(Collection $parcelStates, ?string $currentSlug): ?string
    {
        if ($parcelStates->isEmpty()) {
            return null;
        }

        $stillOpen = $parcelStates->contains(
            fn (?string $state): bool => $state !== 'delivered' && ! in_array($state, self::UNDELIVERED_END_STATES, true)
        );

        if ($stillOpen) {
            $expected = in_array($currentSlug, self::CLOSED_ORDER_STATES, true) ? 'processing' : null;
        } else {
            $expected = $parcelStates->contains('delivered') ? 'completed' : 'cancelled';
        }

        return $expected !== $currentSlug ? $expected : null;
    }

    private function setStatus(Order $order, string $slug): void
    {
        $statusId = OrderStatus::where('slug', $slug)->value('id');

        if ($statusId && $order->order_status_id !== $statusId) {
            $order->update(['order_status_id' => $statusId]);
        }
    }
}
