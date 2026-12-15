<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Console\Commands\AlertUnshippedParcelsCommand;
use App\Console\Commands\ExpireUnverifiedPaymentsCommand;
use App\Console\Commands\ReleaseDeliveredEscrowCommand;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Refund;
use App\Models\SubOrder;
use App\Services\Orders\OrderStatusReconciler;
use App\Services\Settings\StoreConfigurationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The admin "Needs Attention" list: orders and parcels that a cron command or an admin should have dealt with by now.
 * Each check reuses the query of the command that should have handled it, so "overdue" means the same in both places.
 *
 * @phpstan-type StuckItem array{key: string, reference: string, reason: string, since: Carbon, order_id: int, action: 'fix_status'|'open_order'|'open_courier'|'open_self_delivery'|'open_refunds'}
 */
class NeedsAttentionService
{
    /** Days an open recall or an unpaid refund may wait before it is listed. */
    public const STALE_DAYS = 5;

    /** Hours past the escrow release window before a held parcel is listed: the hourly cron has had a full day to release it. */
    private const ESCROW_GRACE_HOURS = 24;

    /** Orders not updated for this many days are not checked for a status mismatch. */
    private const MISMATCH_LOOKBACK_DAYS = 180;

    public function __construct(private readonly StoreConfigurationService $config) {}

    /**
     * @return Collection<int, StuckItem>
     */
    public function stuckItems(): Collection
    {
        return collect()
            ->concat($this->staleRecalls())
            ->concat($this->statusMismatches())
            ->concat($this->heldEscrow())
            ->concat($this->unpaidRefunds())
            ->concat($this->overduePayments())
            ->concat($this->unshippedParcels())
            ->sortBy(fn (array $item): int => $item['since']->getTimestamp())
            ->values();
    }

    public function count(): int
    {
        return $this->stuckItems()->count();
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function staleRecalls(): Collection
    {
        return SubOrder::query()
            ->withOpenRecall()
            ->where('recall_requested_at', '<=', now()->subDays(self::STALE_DAYS))
            ->with('order')
            ->get()
            ->map(fn (SubOrder $parcel): array => $this->item(
                key: "recall:{$parcel->id}",
                parcel: $parcel,
                since: $parcel->recall_requested_at,
                reason: 'Recall requested '.$this->age($parcel->recall_requested_at).' ago, not back yet',
                action: $parcel->is_self_delivered ? 'open_self_delivery' : 'open_courier',
            ));
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function statusMismatches(): Collection
    {
        $statusNames = OrderStatus::pluck('name', 'slug');
        $items = collect();

        Order::query()
            ->where('updated_at', '>=', now()->subDays(self::MISMATCH_LOOKBACK_DAYS))
            ->has('subOrders')
            ->with(['orderStatus', 'subOrders.fulfillmentStatus'])
            ->chunkById(200, function (Collection $orders) use ($statusNames, $items): void {
                foreach ($orders as $order) {
                    $currentSlug = $order->orderStatus?->slug;
                    $expectedSlug = OrderStatusReconciler::expectedStatusSlug(
                        $order->subOrders->map(fn (SubOrder $parcel): ?string => $parcel->fulfillmentStatus?->slug),
                        $currentSlug,
                    );

                    if ($expectedSlug === null) {
                        continue;
                    }

                    $current = $statusNames[$currentSlug] ?? $currentSlug ?? 'no status';
                    $expected = $statusNames[$expectedSlug] ?? $expectedSlug;

                    $items->push($this->item(
                        key: "mismatch:{$order->id}",
                        order: $order,
                        since: $order->updated_at,
                        reason: "Order says {$current}, parcels say {$expected}",
                        action: 'fix_status',
                    ));
                }
            });

        return $items;
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function heldEscrow(): Collection
    {
        $deliveredStatusId = FulfillmentStatus::where('slug', 'delivered')->value('id');
        if ($deliveredStatusId === null) {
            return collect();
        }

        $threshold = Carbon::now()->subHours($this->config->getEscrowHoldingPeriodHours() + self::ESCROW_GRACE_HOURS);

        return ReleaseDeliveredEscrowCommand::releasableParcels($deliveredStatusId)
            ->with('order')
            ->get()
            ->filter(fn (SubOrder $parcel): bool => ReleaseDeliveredEscrowCommand::isDueForRelease($parcel, $threshold))
            ->map(function (SubOrder $parcel): array {
                $deliveredAt = ReleaseDeliveredEscrowCommand::deliveredAt($parcel);

                return $this->item(
                    key: "escrow:{$parcel->id}",
                    parcel: $parcel,
                    since: $deliveredAt,
                    reason: 'Delivered '.$this->age($deliveredAt).' ago, escrow still held',
                    action: 'open_order',
                );
            })
            ->values();
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function unpaidRefunds(): Collection
    {
        return Refund::query()
            ->where('status', Refund::STATUS_PENDING)
            ->where('created_at', '<=', now()->subDays(self::STALE_DAYS))
            ->with(['order', 'subOrder'])
            ->get()
            ->map(fn (Refund $refund): array => $this->item(
                key: "refund:{$refund->id}",
                order: $refund->order,
                parcel: $refund->subOrder,
                since: $refund->created_at,
                reason: 'Refund owed for '.$this->age($refund->created_at).', not paid',
                action: 'open_refunds',
            ));
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function overduePayments(): Collection
    {
        return ExpireUnverifiedPaymentsCommand::overdueOrders(ExpireUnverifiedPaymentsCommand::timeoutHours($this->config))
            ->get()
            ->map(fn (Order $order): array => $this->item(
                key: "payment:{$order->id}",
                order: $order,
                since: $order->created_at,
                reason: 'Payment waiting for verification for '.$this->age($order->created_at),
                action: 'open_order',
            ));
    }

    /**
     * @return Collection<int, StuckItem>
     */
    private function unshippedParcels(): Collection
    {
        return AlertUnshippedParcelsCommand::unshippedParcels($this->config->getUnshippedParcelAlertDays())
            ->with('order')
            ->get()
            ->map(fn (SubOrder $parcel): array => $this->item(
                key: "unshipped:{$parcel->id}",
                parcel: $parcel,
                since: $parcel->created_at,
                reason: 'Not shipped '.$this->age($parcel->created_at).' after the order',
                action: 'open_order',
            ));
    }

    /**
     * One row; the reference is the order number, plus the parcel number when the row is about a parcel.
     *
     * @param  'fix_status'|'open_order'|'open_courier'|'open_self_delivery'|'open_refunds'  $action
     * @return StuckItem
     */
    private function item(string $key, CarbonInterface $since, string $reason, string $action, ?Order $order = null, ?SubOrder $parcel = null): array
    {
        $order ??= $parcel?->order;

        return [
            'key' => $key,
            'reference' => $parcel !== null ? "{$order->order_number} #{$parcel->sub_order_number}" : $order->order_number,
            'reason' => $reason,
            'since' => Carbon::instance($since),
            'order_id' => $order->id,
            'action' => $action,
        ];
    }

    private function age(CarbonInterface $since): string
    {
        return $since->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE);
    }
}
