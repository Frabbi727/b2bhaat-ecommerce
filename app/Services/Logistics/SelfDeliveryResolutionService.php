<?php

declare(strict_types=1);

namespace App\Services\Logistics;

use App\Exceptions\InsufficientStockException;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderTrackingLog;
use App\Models\StockMovement;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Inventory\StockMovementContext;
use App\Services\Inventory\StockReservationService;
use App\Services\Orders\OrderStatusReconciler;
use App\Services\Promotions\FlashSaleAllocationService;
use App\Services\Settings\StoreConfigurationService;
use App\Services\Sms\OrderNotificationService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every way a self-delivered parcel is closed when the seller didn't enter the handover code: the buyer confirms,
 * the buyer or seller raises a request the admin decides, the daily job closes a silent parcel, or an admin acts.
 *
 * Closing as delivered goes through the same status change as the handover code, so the self-collected COD
 * commission is charged once (settlement is idempotent). Every path locks the order, then the parcel, and re-checks
 * its state, so a buyer tap, a seller code and the daily job can't close one parcel twice.
 */
class SelfDeliveryResolutionService
{
    public function __construct(
        protected CourierStatusService $courierStatusService,
        protected StoreConfigurationService $config,
        protected OrderNotificationService $notifications,
        protected StockReservationService $stockReservationService,
    ) {}

    /** The buyer says the parcel arrived. Also settles any waiting request: the buyer's word is the evidence. */
    public function confirmByBuyer(SubOrder $subOrder): void
    {
        $this->closeAsDelivered($subOrder, SubOrder::CONFIRMED_BY_BUYER, 'Delivery confirmed by buyer',
            'The buyer confirmed on their tracking page that the parcel arrived.', decision: SubOrder::DECISION_CLOSED_BY_BUYER);
    }

    /** The buyer says the parcel never came. Pauses the automatic close until an admin decides. */
    public function reportNotReceivedByBuyer(SubOrder $subOrder, ?string $note = null): void
    {
        $this->openRequest($subOrder, SubOrder::REQUEST_BUYER_NOT_RECEIVED, $note);
    }

    /**
     * The seller says the buyer refused the parcel at the door. The parcel stays open: an admin decides, and the
     * buyer is texted so they can say they did receive it.
     */
    public function reportRefusedBySeller(SubOrder $subOrder, string $note): void
    {
        $this->openRequest($subOrder, SubOrder::REQUEST_SELLER_BUYER_REFUSED, $note);

        DB::afterCommit(fn () => $this->safely(fn () => $this->notifications->sendSellerReportedRefusal($subOrder->fresh() ?? $subOrder), $subOrder));
    }

    /** Admin approves the request: the parcel was not delivered. */
    public function approveRequest(SubOrder $subOrder, User $admin, string $note): void
    {
        $this->returnAsNotDelivered($subOrder, $admin, $note, 'Request approved by admin', requireRequest: true);
    }

    /** Admin rejects the request: the parcel was delivered and the commission is charged. */
    public function rejectRequest(SubOrder $subOrder, User $admin, string $note): void
    {
        $this->closeAsDelivered($subOrder, SubOrder::CONFIRMED_BY_ADMIN, 'Delivery confirmed by admin',
            "Request rejected after review: {$note}", decision: SubOrder::DECISION_REJECTED, admin: $admin, decisionNote: $note, requireRequest: true);
    }

    /** Admin closes an open parcel with no request as delivered. */
    public function markDeliveredByAdmin(SubOrder $subOrder, User $admin, string $note): void
    {
        $this->closeAsDelivered($subOrder, SubOrder::CONFIRMED_BY_ADMIN, 'Delivery confirmed by admin', $note, admin: $admin, decisionNote: $note);
    }

    /** Admin closes an open parcel with no request as returned. */
    public function markReturnedByAdmin(SubOrder $subOrder, User $admin, string $note): void
    {
        $this->returnAsNotDelivered($subOrder, $admin, $note, 'Marked returned by admin');
    }

    /** Admin pushes this parcel's automatic close back by some days. */
    public function extendDeadline(SubOrder $subOrder, int $days): void
    {
        DB::transaction(function () use ($subOrder, $days): void {
            $subOrder = $this->lockOpen($subOrder);
            $currentDeadline = $subOrder->auto_confirm_after
                ?? $subOrder->dispatchedAt()?->copy()->addDays($this->config->getSelfDeliveryAutoConfirmDays())
                ?? now();

            $subOrder->update(['auto_confirm_after' => $this->later($currentDeadline, now())->copy()->addDays(max(1, $days))]);
        });
    }

    /**
     * Admin undoes a delivery that the daily job or an admin recorded, when it turns out the parcel never came.
     * No time limit. COD: the commission charge is reversed and nobody is refunded (no cash changed hands).
     * Prepaid: the buyer is refunded as for any return. Not for code- or buyer-confirmed deliveries, or parcels with
     * item returns (those reached the buyer).
     */
    public function undoDelivered(SubOrder $subOrder, User $admin, string $note): void
    {
        DB::transaction(function () use ($subOrder, $admin, $note): void {
            $order = Order::whereKey($subOrder->parent_order_id)->lockForUpdate()->with('paymentMethod')->firstOrFail();
            $subOrder = SubOrder::whereKey($subOrder->getKey())->lockForUpdate()->with('fulfillmentStatus')->firstOrFail();

            if (! self::canUndoDelivered($subOrder)) {
                throw new DomainException('Only a self-delivered parcel closed automatically or by an admin, with no item returns, can be undone.');
            }

            $subOrder->update([
                'delivery_request_decided_by' => $admin->id,
                'delivery_request_decision_note' => $note,
            ]);

            $this->courierStatusService->updateStatus(
                subOrder: $subOrder,
                statusSlug: 'returned',
                hubLocation: 'Admin review',
                title: 'Delivery undone by admin: never delivered',
                description: $note,
                adminOverride: true,
                buyerPaidForParcel: $order->paymentMethod?->slug !== 'cod',
            );
        });

        DB::afterCommit(fn () => $this->safely(fn () => $this->notifications->sendDeliveryRequestDecision($subOrder->fresh() ?? $subOrder, false), $subOrder));
    }

    /**
     * Admin reverses an earlier "not delivered" decision (approved request or Mark returned): the parcel did reach
     * the buyer. COD only, and only if it was never charged: the database allows one commission charge and one
     * reversal per parcel, so an Undo is final. The items leave stock again; if sold meanwhile, adjust stock first.
     */
    public function reverseToDelivered(SubOrder $subOrder, User $admin, string $note): void
    {
        DB::transaction(function () use ($subOrder, $admin, $note): void {
            $subOrder = SubOrder::whereKey($subOrder->getKey())->with(['fulfillmentStatus', 'order.paymentMethod'])->firstOrFail();
            if (! self::canReverseToDelivered($subOrder)) {
                throw new DomainException('Only a cash-on-delivery parcel an admin returned before it was ever counted as delivered can be changed to delivered. A parcel whose delivery was undone stays returned.');
            }

            $this->courierStatusService->redeliverReturnedSelfDelivery($subOrder, 'Changed to delivered by admin', $note);

            SubOrder::whereKey($subOrder->id)->update([
                'handover_confirmed_at' => now(),
                'delivery_confirmed_by' => SubOrder::CONFIRMED_BY_ADMIN,
                'delivery_request_decided_by' => $admin->id,
                'delivery_request_decision_note' => $note,
            ]);
        });

        DB::afterCommit(fn () => $this->safely(fn () => $this->notifications->sendDeliveryRequestDecision($subOrder->fresh() ?? $subOrder, true), $subOrder));
    }

    /**
     * Admin takes back a wrongly closed "delivered": the parcel goes back out for delivery with a fresh clock.
     * No money moves: the original charge stays, and settles once when the parcel is next closed.
     */
    public function reopenDelivered(SubOrder $subOrder, User $admin, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new DomainException('A reason of up to 255 characters is required.');
        }

        DB::transaction(function () use ($subOrder, $reason): void {
            $order = Order::whereKey($subOrder->parent_order_id)->lockForUpdate()->firstOrFail();
            $locked = SubOrder::whereKey($subOrder->getKey())->lockForUpdate()->with('fulfillmentStatus')->firstOrFail();

            $blockReason = self::reopenDeliveredBlockReason($locked);
            if ($blockReason !== null) {
                throw new DomainException($blockReason);
            }

            $outForDelivery = FulfillmentStatus::where('slug', 'out_for_delivery')->firstOrFail();

            $after = ['fulfillment_status_id' => $outForDelivery->id, 'handover_confirmed_at' => null]
                + self::reopenedRecallFields($locked, SubOrder::RECALL_DELIVERED);
            $before = ['fulfillment_status_id' => $locked->fulfillment_status_id, 'handover_confirmed_at' => $locked->handover_confirmed_at?->toDateTimeString()]
                + array_intersect_key(self::recallFields($locked), $after);

            // Without model events: the buyer gets no "out for delivery" text or email for a correction
            SubOrder::withoutEvents(fn () => $locked->update($after));
            $locked->recordAuditActivity('updated', $before, $after);
            $this->restartSelfDeliveryClock($locked);

            OrderTrackingLog::create([
                'sub_order_id' => $locked->id,
                'fulfillment_status_id' => $outForDelivery->id,
                'title' => SubOrder::REOPENED_LOG_TITLE,
                'description' => $reason,
                'hub_location' => 'Admin review',
                'logged_at' => now(),
            ]);

            app(OrderStatusReconciler::class)->reconcile($order);
        });
    }

    /**
     * Admin takes back a wrongly recorded "returned": the parcel goes back out for delivery with a fresh clock and
     * its items leave stock again. Only a parcel that never settled any money. No money moves.
     *
     * @throws InsufficientStockException when the items were sold meanwhile
     */
    public function reopenReturned(SubOrder $subOrder, User $admin, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new DomainException('A reason of up to 255 characters is required.');
        }

        DB::transaction(function () use ($subOrder, $reason): void {
            $order = Order::whereKey($subOrder->parent_order_id)->lockForUpdate()->firstOrFail();
            $locked = SubOrder::whereKey($subOrder->getKey())->lockForUpdate()->with(['fulfillmentStatus', 'items'])->firstOrFail();

            $blockReason = self::reopenReturnedBlockReason($locked);
            if ($blockReason !== null) {
                throw new DomainException($blockReason);
            }

            // Offers before stock, the same lock order checkout uses
            app(FlashSaleAllocationService::class)->reclaim($locked->items);

            $stockItems = $locked->items->filter(fn ($item) => $item->variation_id)
                ->map(fn ($item): array => ['variation_id' => $item->variation_id, 'quantity' => $item->quantity])->values()->all();
            if ($stockItems !== []) {
                StockMovementContext::run(StockMovement::REASON_ADJUSTMENT, $locked, fn () => $this->stockReservationService->reserveStock($stockItems), 'Return undone by admin: '.$reason);
            }

            $outForDelivery = FulfillmentStatus::where('slug', 'out_for_delivery')->firstOrFail();
            $after = ['fulfillment_status_id' => $outForDelivery->id] + self::reopenedRecallFields($locked, SubOrder::RECALL_RETURNED);
            $before = ['fulfillment_status_id' => $locked->fulfillment_status_id] + array_intersect_key(self::recallFields($locked), $after);

            // Without model events: the buyer gets no "out for delivery" text or email for a correction
            SubOrder::withoutEvents(fn () => $locked->update($after));
            $locked->recordAuditActivity('updated', $before, $after);
            $this->restartSelfDeliveryClock($locked);

            OrderTrackingLog::create([
                'sub_order_id' => $locked->id,
                'fulfillment_status_id' => $outForDelivery->id,
                'title' => SubOrder::REOPENED_RETURNED_LOG_TITLE,
                'description' => $reason,
                'hub_location' => 'Admin review',
                'logged_at' => now(),
            ]);

            app(OrderStatusReconciler::class)->reconcile($order);
        });
    }

    /**
     * Why "Never came back" is not allowed for this parcel: the first failing condition, or null when it is allowed.
     */
    public static function reopenReturnedBlockReason(SubOrder $subOrder): ?string
    {
        return match (true) {
            ! $subOrder->is_self_delivered => 'Only a parcel the seller delivers themselves can be reopened.',
            $subOrder->fulfillmentStatus?->slug !== 'returned' => 'This parcel is not marked as returned.',
            WalletTransaction::where('sub_order_id', $subOrder->id)->exists() => 'Money was already recorded for this parcel.',
            $subOrder->returnRequests()->exists() => 'This parcel has a return request.',
            default => null,
        };
    }

    public static function canReopenReturned(SubOrder $subOrder): bool
    {
        return self::reopenReturnedBlockReason($subOrder) === null;
    }

    /**
     * Why "Not delivered yet" is not allowed for this parcel: the first failing condition, or null when it is allowed.
     */
    public static function reopenDeliveredBlockReason(SubOrder $subOrder): ?string
    {
        return match (true) {
            ! $subOrder->is_self_delivered => 'Only a parcel the seller delivers themselves can be reopened.',
            $subOrder->fulfillmentStatus?->slug !== 'delivered' => 'This parcel is not marked as delivered.',
            $subOrder->delivery_confirmed_by === SubOrder::CONFIRMED_BY_BUYER => 'The buyer confirmed receipt, so this delivery stands.',
            ! in_array($subOrder->delivery_confirmed_by, [SubOrder::CONFIRMED_BY_AUTO, SubOrder::CONFIRMED_BY_ADMIN], true) => 'Only a delivery closed automatically or by an admin can be reopened.',
            $subOrder->returnRequests()->exists() => 'This parcel has a return request.',
            WalletTransaction::where('sub_order_id', $subOrder->id)->where('transaction_type', WalletTransaction::TYPE_ESCROW_RELEASE)->exists() => 'The seller has already been paid for this parcel.',
            default => null,
        };
    }

    public static function canReopenDelivered(SubOrder $subOrder): bool
    {
        return self::reopenDeliveredBlockReason($subOrder) === null;
    }

    /**
     * @return array{recall_closed_at: ?string, recall_outcome: ?string}
     */
    private static function recallFields(SubOrder $subOrder): array
    {
        return ['recall_closed_at' => $subOrder->recall_closed_at?->toDateTimeString(), 'recall_outcome' => $subOrder->recall_outcome];
    }

    /**
     * A recall the mistaken status had closed becomes open again.
     *
     * @return array{recall_closed_at?: null, recall_outcome?: null}
     */
    private static function reopenedRecallFields(SubOrder $subOrder, string $closedWithOutcome): array
    {
        return $subOrder->recall_outcome === $closedWithOutcome ? ['recall_closed_at' => null, 'recall_outcome' => null] : [];
    }

    /** A reopened parcel gets the full wait again before the daily job may close it. */
    private function restartSelfDeliveryClock(SubOrder $locked): void
    {
        $locked->update([
            'auto_confirm_after' => now()->addDays($this->config->getSelfDeliveryAutoConfirmDays()),
            'self_delivery_reminded_at' => null,
            'delivery_confirmed_by' => null,
        ]);
    }

    public static function canUndoDelivered(SubOrder $subOrder): bool
    {
        return $subOrder->is_self_delivered
            && $subOrder->fulfillmentStatus?->slug === 'delivered'
            && in_array($subOrder->delivery_confirmed_by, [SubOrder::CONFIRMED_BY_AUTO, SubOrder::CONFIRMED_BY_ADMIN], true)
            && ! $subOrder->returnRequests()->exists();
    }

    public static function canReverseToDelivered(SubOrder $subOrder): bool
    {
        return $subOrder->is_self_delivered
            && $subOrder->fulfillmentStatus?->slug === 'returned'
            && $subOrder->order?->paymentMethod?->slug === 'cod'
            && $subOrder->delivery_request_decided_by !== null
            && ! WalletTransaction::where('sub_order_id', $subOrder->id)->where('transaction_type', WalletTransaction::TYPE_COD_SELF_COLLECTED)->exists();
    }

    /**
     * Daily: remind the buyers of silent parcels, then close the ones past their deadline as delivered.
     *
     * @return array{reminded: int, closed: int, failed: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $result = ['reminded' => 0, 'closed' => 0, 'failed' => 0];
        $reminderDays = $this->config->getSelfDeliveryReminderDays();
        $autoConfirmDays = $this->config->getSelfDeliveryAutoConfirmDays();

        $this->silentOpenParcels()->whereNull('self_delivery_reminded_at')
            ->each(function (SubOrder $subOrder) use ($now, $reminderDays, $autoConfirmDays, &$result): void {
                $dispatchedAt = $subOrder->dispatchedAt();
                if ($dispatchedAt === null || $dispatchedAt->copy()->addDays($reminderDays)->greaterThan($now)) {
                    return;
                }

                // Parcels already late on the first run still get the full wait after their reminder
                $deadline = $this->later($dispatchedAt->copy()->addDays($autoConfirmDays), $now->copy()->addDays($autoConfirmDays - $reminderDays));
                $subOrder->update([
                    'self_delivery_reminded_at' => $now,
                    'auto_confirm_after' => $subOrder->auto_confirm_after ? $this->later($subOrder->auto_confirm_after, $deadline) : $deadline,
                ]);

                $this->safely(fn () => $this->notifications->sendSelfDeliveryArrivalCheck($subOrder, max(1, $autoConfirmDays - $reminderDays)), $subOrder);
                $result['reminded']++;
            });

        $this->silentOpenParcels()->whereNotNull('self_delivery_reminded_at')
            ->whereNotNull('auto_confirm_after')->where('auto_confirm_after', '<=', $now)
            ->each(function (SubOrder $subOrder) use (&$result): void {
                try {
                    $this->closeAsDelivered($subOrder, SubOrder::CONFIRMED_BY_AUTO, 'Counted as delivered',
                        'Nobody reported a problem with this parcel before the deadline, so it counts as delivered.');
                    $result['closed']++;
                } catch (Throwable $exception) {
                    // One bad parcel must not stop the others; it stays on the admin list
                    Log::warning('Self-delivery auto-close failed: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
                    $result['failed']++;
                }
            });

        return $result;
    }

    /** @return Builder<SubOrder> */
    private function silentOpenParcels()
    {
        return SubOrder::query()
            ->where('is_self_delivered', true)
            ->whereHas('fulfillmentStatus', fn ($status) => $status->whereIn('slug', SubOrder::OPEN_SELF_DELIVERY_STATUSES))
            ->where(fn ($query) => $query->whereNull('delivery_request_type')->orWhereNotNull('delivery_request_decision'))
            ->whereNot(fn ($query) => $query->withOpenRecall())
            ->with(['order', 'seller.sellerProfile', 'trackingLogs']);
    }

    private function later(CarbonInterface $first, CarbonInterface $second): CarbonInterface
    {
        return $first->greaterThan($second) ? $first : $second;
    }

    private function openRequest(SubOrder $subOrder, string $type, ?string $note): void
    {
        DB::transaction(function () use ($subOrder, $type, $note): void {
            $subOrder = $this->lockOpen($subOrder);

            if ($subOrder->hasWaitingDeliveryRequest()) {
                throw new DomainException('A request for this parcel is already waiting for an admin.');
            }

            $subOrder->update([
                'delivery_request_type' => $type,
                'delivery_request_at' => now(),
                'delivery_request_note' => filled($note) ? mb_substr(trim($note), 0, 500) : null,
                'delivery_request_decision' => null,
                'delivery_request_decided_at' => null,
                'delivery_request_decided_by' => null,
                'delivery_request_decision_note' => null,
            ]);
        });
    }

    private function closeAsDelivered(
        SubOrder $subOrder,
        string $confirmedBy,
        string $title,
        string $description,
        ?string $decision = null,
        ?User $admin = null,
        ?string $decisionNote = null,
        bool $requireRequest = false,
    ): void {
        $hadRequest = false;

        DB::transaction(function () use ($subOrder, $confirmedBy, $title, $description, $decision, $admin, $decisionNote, $requireRequest, &$hadRequest): void {
            $subOrder = $this->lockOpen($subOrder);
            $hadRequest = $subOrder->hasWaitingDeliveryRequest();

            if ($requireRequest && ! $hadRequest) {
                throw new DomainException('This parcel has no request waiting for a decision.');
            }

            // A waiting request is decided by this close; with no request, a decision isn't recorded (only the note)
            $subOrder->update(array_filter([
                'handover_confirmed_at' => now(),
                'delivery_confirmed_by' => $confirmedBy,
                'delivery_request_decision' => $hadRequest ? ($decision ?? SubOrder::DECISION_REJECTED) : null,
                'delivery_request_decided_at' => $hadRequest ? now() : null,
                'delivery_request_decided_by' => $admin?->id,
                'delivery_request_decision_note' => $decisionNote,
            ], fn ($value) => $value !== null));

            $this->courierStatusService->updateStatus(
                subOrder: $subOrder,
                statusSlug: 'delivered',
                hubLocation: 'Customer Destination',
                title: $title,
                description: $description,
            );
        });

        if ($admin !== null && $hadRequest) {
            DB::afterCommit(fn () => $this->safely(fn () => $this->notifications->sendDeliveryRequestDecision($subOrder->fresh() ?? $subOrder, true), $subOrder));
        }
    }

    private function returnAsNotDelivered(SubOrder $subOrder, User $admin, string $note, string $title, bool $requireRequest = false): void
    {
        $hadRequest = false;

        DB::transaction(function () use ($subOrder, $admin, $note, $title, $requireRequest, &$hadRequest): void {
            $subOrder = $this->lockOpen($subOrder);
            $hadRequest = $subOrder->hasWaitingDeliveryRequest();

            if ($requireRequest && ! $hadRequest) {
                throw new DomainException('This parcel has no request waiting for a decision.');
            }

            $subOrder->update(array_filter([
                'delivery_request_decision' => $hadRequest ? SubOrder::DECISION_APPROVED : null,
                'delivery_request_decided_at' => $hadRequest ? now() : null,
                'delivery_request_decided_by' => $admin->id,
                'delivery_request_decision_note' => $note,
            ], fn ($value) => $value !== null));

            $this->courierStatusService->updateStatus(
                subOrder: $subOrder,
                statusSlug: 'returned',
                hubLocation: 'Admin review',
                title: $title.': not delivered',
                description: $note,
                buyerPaidForParcel: $subOrder->order?->paymentMethod?->slug !== 'cod',
            );
        });

        DB::afterCommit(fn () => $this->safely(fn () => $this->notifications->sendDeliveryRequestDecision($subOrder->fresh() ?? $subOrder, false), $subOrder));
    }

    /**
     * Lock the order, then the parcel (the order everywhere else uses), and make sure it's still open.
     */
    private function lockOpen(SubOrder $subOrder): SubOrder
    {
        Order::whereKey($subOrder->parent_order_id)->lockForUpdate()->first();
        $locked = SubOrder::whereKey($subOrder->getKey())->lockForUpdate()->with(['fulfillmentStatus', 'order.paymentMethod'])->firstOrFail();

        if (! $locked->isOpenSelfDelivery()) {
            throw new DomainException("Parcel #{$locked->sub_order_number} is no longer waiting for delivery.");
        }

        return $locked;
    }

    /** A text that fails is logged; the money and status change it follows still stand. */
    private function safely(callable $send, SubOrder $subOrder): void
    {
        try {
            $send();
        } catch (Throwable $exception) {
            Log::warning('Self-delivery SMS not sent: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
        }
    }
}
