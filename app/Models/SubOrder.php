<?php

namespace App\Models;

use App\Events\Orders\ConsignmentStatusUpdatedEvent;
use App\Models\Traits\Auditable;
use App\Services\Sms\OrderNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubOrder extends Model
{
    use Auditable;

    /** The buyer's secret; never serialised (final review C1). */
    protected $hidden = [
        'handover_code',
    ];

    protected $fillable = [
        'parent_order_id',
        'seller_id',
        'replaces_sub_order_id',
        'replaces_return_request_id',
        'sub_order_number',
        'fulfillment_status_id',
        'cancelled_by',
        'cancelled_by_user_id',
        'cancel_reason',
        'cancelled_at',
        'unshipped_alerted_at',
        'courier_name',
        'tracking_number',
        'subtotal',
        'commission_amount',
        'shipping_amount',
        'is_self_delivered',
        'handover_code',
        'handover_confirmed_at',
        'delivery_confirmed_by',
        'self_delivery_reminded_at',
        'auto_confirm_after',
        'delivery_request_type',
        'delivery_request_at',
        'delivery_request_note',
        'delivery_request_decision',
        'delivery_request_decided_at',
        'delivery_request_decided_by',
        'delivery_request_decision_note',
        'recall_requested_at',
        'recall_requested_by_user_id',
        'recall_reason',
        'recall_closed_at',
        'recall_outcome',
    ];

    /** Self-delivered parcel states still with the seller's driver: not yet delivered or returned. */
    public const OPEN_SELF_DELIVERY_STATUSES = ['shipped', 'in_transit', 'out_for_delivery'];

    /** How a self-delivered parcel was confirmed as delivered. Null on parcels delivered before 2026-12-15. */
    public const CONFIRMED_BY_CODE = 'code';

    public const CONFIRMED_BY_BUYER = 'buyer';

    public const CONFIRMED_BY_AUTO = 'auto';

    public const CONFIRMED_BY_ADMIN = 'admin';

    /** A delivery request waiting for an admin decision. */
    public const REQUEST_BUYER_NOT_RECEIVED = 'buyer_not_received';

    public const REQUEST_SELLER_BUYER_REFUSED = 'seller_buyer_refused';

    public const DECISION_APPROVED = 'approved';

    public const DECISION_REJECTED = 'rejected';

    public const DECISION_CLOSED_BY_BUYER = 'closed_by_buyer';

    /**
     * Tracking-log titles of an admin correcting a mistaken status; the delivery clock restarts after either one.
     * These titles drive escrow timing (they are matched by text), so don't reword them.
     */
    public const REOPENED_LOG_TITLE = 'Corrected by admin: not delivered yet';

    public const REOPENED_RETURNED_LOG_TITLE = 'Corrected by admin: never came back';

    /** @var list<string> */
    public const DELIVERY_CLOCK_RESET_LOG_TITLES = [self::REOPENED_LOG_TITLE, self::REOPENED_RETURNED_LOG_TITLE];

    /** Dispatched parcel states an admin can recall. */
    public const RECALLABLE_STATUSES = ['shipped', 'in_transit', 'out_for_delivery'];

    /** How a recall ended. */
    public const RECALL_RETURNED = 'returned';

    public const RECALL_DELIVERED = 'delivered';

    public const RECALL_WITHDRAWN = 'withdrawn';

    protected static function booted(): void
    {
        static::updated(function (SubOrder $subOrder): void {
            if (! $subOrder->wasChanged('fulfillment_status_id')) {
                return;
            }

            DB::afterCommit(function () use ($subOrder): void {
                $slug = (string) FulfillmentStatus::whereKey($subOrder->fulfillment_status_id)->value('slug');

                try {
                    app(OrderNotificationService::class)->sendParcelStatusUpdate($subOrder, $slug);
                } catch (\Throwable $exception) {
                    Log::warning('Parcel status SMS not sent: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
                }

                try {
                    event(new ConsignmentStatusUpdatedEvent($subOrder, $slug));
                } catch (\Throwable $exception) {
                    Log::warning('Parcel status email event not sent: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
                }
            });
        });
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'shipping_amount' => 'decimal:2',
            'is_self_delivered' => 'boolean',
            'handover_confirmed_at' => 'datetime',
            'courier_settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'unshipped_alerted_at' => 'datetime',
            'cancelled_by_user_id' => 'integer',
            'self_delivery_reminded_at' => 'datetime',
            'auto_confirm_after' => 'datetime',
            'delivery_request_at' => 'datetime',
            'delivery_request_decided_at' => 'datetime',
            'delivery_request_decided_by' => 'integer',
            'recall_requested_at' => 'datetime',
            'recall_closed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function fulfillmentStatus(): BelongsTo
    {
        return $this->belongsTo(FulfillmentStatus::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function trackingLogs(): HasMany
    {
        return $this->hasMany(OrderTrackingLog::class)->orderBy('logged_at', 'desc');
    }

    public function recallRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recall_requested_by_user_id');
    }

    /** A recall was requested and the parcel has not yet come back (or the recall been withdrawn). */
    public function hasOpenRecall(): bool
    {
        return $this->recall_requested_at !== null && $this->recall_closed_at === null;
    }

    /**
     * @param  Builder<SubOrder>  $query
     * @return Builder<SubOrder>
     */
    public function scopeWithOpenRecall(Builder $query): Builder
    {
        return $query->whereNotNull('recall_requested_at')->whereNull('recall_closed_at');
    }

    /**
     * @param  Builder<SubOrder>  $query
     * @return Builder<SubOrder>
     */
    public function scopeWithoutOpenRecall(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $inner) => $inner->withOpenRecall());
    }

    /** A self-delivered parcel still on its way: the buyer, the seller or the admin can still close it. */
    public function isOpenSelfDelivery(): bool
    {
        return $this->is_self_delivered
            && in_array($this->fulfillmentStatus?->slug, self::OPEN_SELF_DELIVERY_STATUSES, true);
    }

    /** When the parcel left the seller: its first shipped / in-transit / out-for-delivery tracking entry. */
    public function dispatchedAt(): ?Carbon
    {
        $loggedAt = $this->trackingLogs()
            ->whereHas('fulfillmentStatus', fn ($status) => $status->whereIn('slug', self::OPEN_SELF_DELIVERY_STATUSES))
            ->reorder('logged_at', 'asc')
            ->value('logged_at');

        return $loggedAt !== null ? Carbon::parse($loggedAt) : null;
    }

    /** A buyer or seller delivery request is waiting for an admin decision (it pauses the automatic close). */
    public function hasWaitingDeliveryRequest(): bool
    {
        return $this->delivery_request_type !== null && $this->delivery_request_decision === null;
    }

    public function deliveryRequestLabel(): ?string
    {
        return match ($this->delivery_request_type) {
            self::REQUEST_BUYER_NOT_RECEIVED => 'Buyer: not received',
            self::REQUEST_SELLER_BUYER_REFUSED => 'Seller: buyer refused',
            default => null,
        };
    }

    /**
     * The delivery moment among logs sorted oldest first: the first "delivered" entry after the latest admin reopening
     * (later notes logged while delivered must not restart the clock; a reopened parcel's earlier delivery doesn't count).
     *
     * @param  iterable<OrderTrackingLog>  $logs  delivered entries and reopening entries, oldest first
     */
    public static function deliveryLoggedAt(iterable $logs, int $deliveredStatusId): ?Carbon
    {
        $deliveredAt = null;
        foreach ($logs as $log) {
            if (in_array($log->title, self::DELIVERY_CLOCK_RESET_LOG_TITLES, true)) {
                $deliveredAt = null;
            } elseif ($deliveredAt === null && (int) $log->fulfillment_status_id === $deliveredStatusId) {
                $deliveredAt = Carbon::parse($log->logged_at);
            }
        }

        return $deliveredAt;
    }

    /**
     * When the consignment was delivered: the first "delivered" tracking log after any admin reopening, falling back to
     * the last update. The escrow release and the return window both count from this moment.
     */
    public function deliveredAt(): ?Carbon
    {
        $deliveredStatusId = FulfillmentStatus::where('slug', 'delivered')->value('id');

        $loggedAt = self::deliveryLoggedAt(
            $this->trackingLogs()->where(fn ($logs) => $logs->where('fulfillment_status_id', $deliveredStatusId)->orWhereIn('title', self::DELIVERY_CLOCK_RESET_LOG_TITLES))
                ->reorder('logged_at', 'asc')->orderBy('id')->get(),
            (int) $deliveredStatusId,
        );

        return $loggedAt !== null ? Carbon::parse($loggedAt) : $this->updated_at;
    }

    /** The parcel this free replacement was sent for (WA-ORD-03) */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(SubOrder::class, 'replaces_sub_order_id');
    }

    public function replacements(): HasMany
    {
        return $this->hasMany(SubOrder::class, 'replaces_sub_order_id');
    }

    public function isReplacement(): bool
    {
        return $this->replaces_sub_order_id !== null;
    }

    public function returnRequests(): HasMany
    {
        return $this->hasMany(ReturnRequest::class);
    }

    /** Money owed back to the buyer for this parcel, and whether it has been paid (PRA-027, roadmap 5.7) */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Goods may leave the warehouse only for COD orders or orders whose payment has been verified (PRA-006).
     */
    public function isClearedForDispatch(): bool
    {
        $order = $this->order;

        return $order !== null
            && ($order->paymentMethod?->slug === 'cod' || in_array($order->paymentStatus?->slug, PaymentStatus::MONEY_RECEIVED, true));
    }

    /**
     * What the platform owes the seller for this sub-order: net earnings, plus the delivery fee when the seller
     * delivered it themselves (D6: whoever delivers keeps the fee).
     */
    public function sellerPayableAmount(): float
    {
        return round($this->net_earnings + ($this->is_self_delivered ? (float) $this->shipping_amount : 0.0), 2);
    }

    /**
     * This consignment's share of the order coupon: discount × (subtotal / Σ sibling subtotals), rounded to 2 places.
     * The rounding remainder goes to the sub-order with the largest subtotal (lowest id on a tie), so shares sum exactly.
     */
    public function allocatedDiscount(): float
    {
        $order = $this->order;
        $discount = round((float) ($order?->discount_amount ?? 0), 2);
        if ($order === null || $discount <= 0) {
            return 0.0;
        }

        $siblings = $order->subOrders()->orderBy('id')->get(['id', 'subtotal']);
        $totalSubtotal = (float) $siblings->sum('subtotal');
        if ($totalSubtotal <= 0) {
            return 0.0;
        }

        $remainderHolder = $siblings
            ->sort(fn (SubOrder $x, SubOrder $y): int => [(float) $y->subtotal, $x->id] <=> [(float) $x->subtotal, $y->id])
            ->first();
        $share = fn (SubOrder $sibling): float => round($discount * (float) $sibling->subtotal / $totalSubtotal, 2);

        if ($remainderHolder->id !== $this->id) {
            return $share($siblings->firstWhere('id', $this->id) ?? $this);
        }

        $othersTotal = $siblings->where('id', '!=', $this->id)->sum(fn (SubOrder $sibling) => $share($sibling));

        return round($discount - $othersTotal, 2);
    }

    /**
     * What the buyer pays for this consignment: goods + delivery fee − allocated coupon share.
     */
    public function paidAmount(): float
    {
        return round((float) $this->subtotal + (float) $this->shipping_amount - $this->allocatedDiscount(), 2);
    }

    /**
     * Cash the deliverer must collect: the paid amount for COD orders, nothing for prepaid orders.
     */
    public function codCollectAmount(): float
    {
        return $this->order?->paymentMethod?->slug === 'cod' ? $this->paidAmount() : 0.0;
    }

    public function getNetEarningsAttribute(): float
    {
        return (float) ($this->subtotal - $this->commission_amount);
    }

    public function getTrackingUrlAttribute(): ?string
    {
        if (empty($this->tracking_number)) {
            return null;
        }

        $courier = strtolower($this->courier_name ?? '');

        if (str_contains($courier, 'steadfast')) {
            return "https://steadfast.com.bd/t/{$this->tracking_number}";
        }

        if (str_contains($courier, 'pathao')) {
            return "https://merchant.pathao.com/tracking?consignment_id={$this->tracking_number}";
        }

        if (str_contains($courier, 'redx')) {
            return "https://redx.com.bd/track?trackingId={$this->tracking_number}";
        }

        if (str_contains($courier, 'paperfly')) {
            return "https://paperfly.com.bd/tracking?id={$this->tracking_number}";
        }

        if (str_contains($courier, 'sundarban')) {
            return "https://sundarbancourierltd.com/track/{$this->tracking_number}";
        }

        return null;
    }
}
