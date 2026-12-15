<?php

namespace App\Livewire\Storefront;

use App\Models\Order;
use App\Models\ReturnRequest;
use App\Models\SubOrder;
use App\Services\Logistics\SelfDeliveryResolutionService;
use App\Services\Orders\OrderDisputeService;
use App\Services\Orders\PartialReturnService;
use App\Services\Settings\StoreConfigurationService;
use Exception;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.storefront')]
class OrderTracking extends Component
{
    /** SEC-6: order lookups allowed per network address in each window. */
    public const LOOKUPS_PER_WINDOW = 10;

    public const LOOKUP_WINDOW_SECONDS = 600;

    #[Url(as: 'order')]
    public string $orderNumber = '';

    #[Url(as: 'phone')]
    public string $phone = '';

    #[Url(as: 'token')]
    public string $token = '';

    public ?Order $order = null;

    /** Set only by a lookup that proved knowledge of the order (exact phone or secret tracking token). */
    #[Locked]
    public bool $verifiedAccess = false;

    /** The self-delivery handover code is shown only to the signed-in owner or the tracking-token holder (C1). */
    #[Locked]
    public bool $canSeeHandoverCode = false;

    public string $searchError = '';

    public string $actionFeedback = '';

    public string $actionError = '';

    // Return Modal State
    public bool $showReturnModal = false;

    public ?int $selectedSubOrderId = null;

    public string $returnReason = 'defective_item';

    public string $returnRequestedAction = 'refund';

    public string $returnDescription = '';

    /** @var array<int|string, int|string|null> PAY-4: order item id => units the buyer is sending back */
    public array $returnQuantities = [];

    /** Roadmap 3.4: the rejected return the buyer is asking B2Bhaat to review */
    public ?int $escalatingReturnId = null;

    public string $escalationNote = '';

    public function mount(?string $token = null): void
    {
        $tokenToUse = $token ?: $this->token;
        if (! empty($tokenToUse)) {
            $this->loadOrderByToken($tokenToUse);

            return;
        }

        if ($this->orderNumber) {
            $this->searchOrder();
        }
    }

    public function loadOrderByToken(string $token): void
    {
        $this->searchError = '';
        $this->actionFeedback = '';
        $this->actionError = '';
        $this->order = null;

        $found = Order::with([
            'orderStatus',
            'paymentStatus',
            'paymentMethod',
            'subOrders.seller.sellerProfile',
            'subOrders.fulfillmentStatus',
            'subOrders.trackingLogs.fulfillmentStatus',
            'subOrders.returnRequests.items.orderItem.product',
            'subOrders.refunds',
            'subOrders.items.product',
        ])->where('tracking_token', trim($token))->first();

        if ($found && $found->trackingLinkExpired()) {
            $this->searchError = 'This tracking link has expired. Sign in to your account, or search with your order number and phone number.';
        } elseif ($found) {
            $this->order = $found;
            $this->orderNumber = $found->order_number;
            $this->verifiedAccess = true;
            $this->canSeeHandoverCode = true;
        } else {
            $this->searchError = 'Invalid or expired tracking token.';
        }
    }

    public function searchOrder(): void
    {
        $this->searchError = '';
        $this->actionFeedback = '';
        $this->actionError = '';
        $this->order = null;
        $this->verifiedAccess = false;
        $this->canSeeHandoverCode = false;

        $trimmedOrderNumber = trim($this->orderNumber);
        if (! $trimmedOrderNumber) {
            $this->searchError = 'Please enter an order number.';

            return;
        }

        // SEC-6: order numbers and phones can't be guessed by trying again and again. Only lookups that find nothing
        // count, so refreshing a found order or reloading it after a cancel never uses up tries (Wave 1 review M-8).
        $throttleKey = 'order-lookup:'.(request()->ip() ?? 'unknown');
        if (RateLimiter::tooManyAttempts($throttleKey, self::LOOKUPS_PER_WINDOW)) {
            $minutes = (int) max(1, ceil(RateLimiter::availableIn($throttleKey) / 60));
            $this->searchError = "Too many lookups from your connection. Please try again in {$minutes} minute(s).";

            return;
        }

        $query = Order::with([
            'orderStatus',
            'paymentStatus',
            'paymentMethod',
            'subOrders.seller.sellerProfile',
            'subOrders.fulfillmentStatus',
            'subOrders.trackingLogs.fulfillmentStatus',
            'subOrders.returnRequests.items.orderItem.product',
            'subOrders.refunds',
            'subOrders.items.product',
        ])->where(function ($q) use ($trimmedOrderNumber) {
            $q->where('order_number', $trimmedOrderNumber)
                ->orWhereHas('subOrders', function ($sq) use ($trimmedOrderNumber) {
                    $sq->where('sub_order_number', $trimmedOrderNumber)
                        ->orWhere('tracking_number', $trimmedOrderNumber);
                });
        });

        // Guests must prove the exact phone; a signed-in customer may look up their own orders by number.
        if (trim($this->phone) !== '') {
            $query->matchingPhone(trim($this->phone));
        } elseif (auth()->check()) {
            $query->where('customer_id', auth()->id());
        } else {
            $this->searchError = 'Please enter the mobile number used for this order.';

            return;
        }

        $found = $query->first();

        if (! $found) {
            RateLimiter::hit($throttleKey, self::LOOKUP_WINDOW_SECONDS);
            $this->searchError = "No matching order found for #{$trimmedOrderNumber}. Please check details.";

            return;
        }

        $this->order = $found;
        $this->verifiedAccess = true;
        $this->canSeeHandoverCode = auth()->check() && auth()->id() === $found->customer_id;
    }

    /**
     * Cancel and return actions need the signed-in owner, or a lookup verified by exact phone or tracking token.
     */
    private function canModifyOrder(): bool
    {
        if (! $this->order) {
            return false;
        }

        if (auth()->check()) {
            return auth()->id() === $this->order->customer_id;
        }

        return $this->verifiedAccess;
    }

    public function cancelEntireOrder(OrderDisputeService $disputeService): void
    {
        if (! $this->canModifyOrder()) {
            $this->actionError = 'Please sign in or verify the order with its mobile number first.';

            return;
        }

        try {
            $result = $disputeService->cancelFullOrder($this->order, 'Customer requested cancellation via tracking portal');
            $this->actionFeedback = $result['kept'] > 0
                ? "{$result['cancelled']} parcel(s) cancelled. {$result['kept']} parcel(s) already on the way could not be cancelled; you can request a return after delivery."
                : 'Your order has been cancelled and reserved items restored to inventory.';
            $this->searchOrder();
        } catch (Exception $e) {
            $this->actionError = $e->getMessage();
        }
    }

    public function cancelSubOrderConsignment(int $subOrderId, OrderDisputeService $disputeService): void
    {
        if (! $this->canModifyOrder()) {
            $this->actionError = 'Please sign in or verify the order with its mobile number first.';

            return;
        }

        $subOrder = SubOrder::where('id', $subOrderId)->where('parent_order_id', $this->order?->id)->first();
        if (! $subOrder) {
            $this->actionError = 'Consignment not found.';

            return;
        }

        try {
            $disputeService->cancelSubOrder($subOrder, 'Customer cancelled consignment package');
            $this->actionFeedback = "Consignment #{$subOrder->sub_order_number} has been cancelled.";
            $this->searchOrder();
        } catch (Exception $e) {
            $this->actionError = $e->getMessage();
        }
    }

    /**
     * The buyer got a self-delivered parcel without giving the code. Only for the token link or the signed-in owner:
     * the seller knows the order number and phone, so a phone lookup must not be able to close or dispute it.
     */
    public function confirmSelfDeliveryReceived(int $subOrderId, SelfDeliveryResolutionService $resolution): void
    {
        $this->actOnOwnSelfDelivery($subOrderId, function (SubOrder $subOrder) use ($resolution): void {
            $resolution->confirmByBuyer($subOrder);
            $this->actionFeedback = "Thank you. Parcel #{$subOrder->sub_order_number} is marked as received.";
        });
    }

    public function reportSelfDeliveryNotReceived(int $subOrderId, SelfDeliveryResolutionService $resolution): void
    {
        $this->actOnOwnSelfDelivery($subOrderId, function (SubOrder $subOrder) use ($resolution): void {
            $resolution->reportNotReceivedByBuyer($subOrder);
            $this->actionFeedback = "Thank you. B2Bhaat will check parcel #{$subOrder->sub_order_number} and contact you.";
        });
    }

    /**
     * @param  callable(SubOrder): void  $action
     */
    private function actOnOwnSelfDelivery(int $subOrderId, callable $action): void
    {
        $this->actionFeedback = '';
        $this->actionError = '';

        $subOrder = $this->canSeeHandoverCode
            ? SubOrder::where('id', $subOrderId)->where('parent_order_id', $this->order?->id)->first()
            : null;
        if (! $subOrder) {
            $this->actionError = 'Please open your tracking link or sign in to your account first.';

            return;
        }

        try {
            $action($subOrder);
        } catch (Exception $e) {
            $this->actionError = $e->getMessage();
        }

        $this->order = $this->order?->fresh(['orderStatus', 'paymentStatus', 'paymentMethod', 'subOrders.seller.sellerProfile', 'subOrders.fulfillmentStatus',
            'subOrders.trackingLogs.fulfillmentStatus', 'subOrders.returnRequests.items.orderItem.product', 'subOrders.refunds', 'subOrders.items.product']);
    }

    public function openReturnModal(int $subOrderId): void
    {
        $this->selectedSubOrderId = $subOrderId;
        $this->returnQuantities = array_map(fn (array $line): int => $line['remaining'], $this->returnableItems());
        $this->showReturnModal = true;
        $this->returnDescription = '';
        $this->actionError = '';
    }

    public function openEscalation(int $returnRequestId): void
    {
        $this->escalatingReturnId = $returnRequestId;
        $this->escalationNote = '';
        $this->actionError = '';
    }

    public function cancelEscalation(): void
    {
        $this->escalatingReturnId = null;
        $this->escalationNote = '';
    }

    /**
     * Roadmap 3.4: send a return the seller rejected to B2Bhaat for review.
     */
    public function submitEscalation(OrderDisputeService $disputeService): void
    {
        $this->validate(
            ['escalationNote' => 'required|string|min:10|max:1000'],
            ['escalationNote.min' => 'Tell us in a few words why the seller\'s decision is wrong (at least 10 characters).'],
        );

        if (! $this->canModifyOrder()) {
            $this->actionError = 'Please sign in or verify the order with its mobile number first.';

            return;
        }

        $returnRequest = ReturnRequest::query()
            ->whereKey($this->escalatingReturnId)
            ->whereHas('subOrder', fn ($query) => $query->where('parent_order_id', $this->order->id))
            ->first();
        $user = auth()->user() ?? $this->order->customer;

        if (! $returnRequest || ! $user) {
            $this->actionError = 'That return could not be found.';

            return;
        }

        try {
            $disputeService->escalateReturnRequest($returnRequest, $user, $this->escalationNote);
            $this->cancelEscalation();
            $this->searchOrder();
            $this->actionFeedback = 'B2Bhaat will review this return. The seller is not paid for the parcel until we decide.';
        } catch (Exception $e) {
            $this->actionError = $e->getMessage();
        }
    }

    public function closeReturnModal(): void
    {
        $this->showReturnModal = false;
        $this->selectedSubOrderId = null;
        $this->returnQuantities = [];
    }

    /**
     * Items of the chosen parcel the buyer still has, for the return form.
     *
     * @return array<int, array{name: string, remaining: int, unit_price: float}>
     */
    public function returnableItems(): array
    {
        if ($this->order === null || $this->selectedSubOrderId === null) {
            return [];
        }

        $subOrder = SubOrder::with('items.product:id,title')
            ->where('parent_order_id', $this->order->id)
            ->find($this->selectedSubOrderId);
        if (! $subOrder) {
            return [];
        }

        $remaining = app(PartialReturnService::class)->remainingQuantities($subOrder);
        $items = [];
        foreach ($subOrder->items as $item) {
            if (($remaining[$item->id] ?? 0) > 0) {
                $items[$item->id] = [
                    'name' => $item->product?->title ?? 'Item',
                    'remaining' => $remaining[$item->id],
                    'unit_price' => (float) $item->unit_price,
                ];
            }
        }

        return $items;
    }

    /**
     * R4: what a refund of the chosen items would lose because the Mix & Match units kept drop to a lower tier, and
     * the refund left after it. Null when nothing valid is chosen or the buyer asks for a replacement.
     *
     * @return array{adjustment: float, refund: float}|null
     */
    public function returnRefundPreview(): ?array
    {
        if ($this->order === null || $this->selectedSubOrderId === null || $this->returnRequestedAction !== 'refund') {
            return null;
        }

        $subOrder = SubOrder::with('items')->where('parent_order_id', $this->order->id)->find($this->selectedSubOrderId);
        if (! $subOrder) {
            return null;
        }

        $partialReturns = app(PartialReturnService::class);

        try {
            $quantities = $partialReturns->validatedQuantities($subOrder, $this->returnQuantities);
        } catch (InvalidArgumentException) {
            return null;
        }

        $subtotal = (float) $subOrder->subtotal;
        $discount = $subOrder->allocatedDiscount();
        $refund = 0.0;
        foreach ($subOrder->items as $item) {
            $goods = round((float) $item->unit_price * ($quantities[$item->id] ?? 0), 2);
            $refund += $goods - PartialReturnService::couponShare($goods, $subtotal, $discount);
        }

        $adjustment = $partialReturns->previewOfferAdjustment($subOrder, $quantities);

        return ['adjustment' => $adjustment, 'refund' => round($refund - $adjustment, 2)];
    }

    public function submitReturnRequest(OrderDisputeService $disputeService): void
    {
        $this->validate([
            'returnReason' => 'required|string',
            'returnRequestedAction' => 'required|string|in:refund,replacement',
            'returnDescription' => 'required|string|min:10|max:1000',
            'returnQuantities' => 'array',
            'returnQuantities.*' => 'nullable|integer|min:0',
        ], [
            'returnDescription.min' => 'Please provide at least 10 characters explaining the issue.',
        ]);

        if (! $this->canModifyOrder()) {
            $this->actionError = 'Please sign in or verify the order with its mobile number first.';

            return;
        }

        $subOrder = SubOrder::with('order.customer')
            ->where('parent_order_id', $this->order->id)
            ->find($this->selectedSubOrderId);
        if (! $subOrder) {
            $this->actionError = 'Invalid consignment package.';

            return;
        }

        $user = auth()->user() ?? $this->order->customer;
        if (! $user) {
            $this->actionError = 'Please sign in or provide verified customer details to submit a return.';

            return;
        }

        try {
            $disputeService->submitReturnRequest($subOrder, $user, [
                'reason' => $this->returnReason,
                'requested_action' => $this->returnRequestedAction,
                'description' => $this->returnDescription,
            ] + ($this->returnQuantities !== [] ? ['items' => $this->returnQuantities] : []));

            $this->showReturnModal = false;
            $this->actionFeedback = "Return request initiated for #{$subOrder->sub_order_number}. Escrow payout held pending resolution.";
            $this->searchOrder();
        } catch (Exception $e) {
            $this->actionError = $e->getMessage();
        }
    }

    public function render()
    {
        return view('livewire.storefront.order-tracking', [
            'order' => $this->order,
            'returnWindowHours' => app(StoreConfigurationService::class)->getEscrowHoldingPeriodHours(),
            'returnableItems' => $this->showReturnModal ? $this->returnableItems() : [],
            'returnRefundPreview' => $this->showReturnModal ? $this->returnRefundPreview() : null,
        ]);
    }
}
