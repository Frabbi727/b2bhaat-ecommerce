<?php

namespace App\Console\Commands;

use App\Models\FulfillmentStatus;
use App\Models\ReturnRequest;
use App\Models\SubOrder;
use App\Models\WalletTransaction;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Settings\StoreConfigurationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReleaseDeliveredEscrowCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'escrow:release-delivered {--hours= : Minimum hours post-delivery required to release (defaults to dynamic store setting)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically releases held escrow funds to seller available balance for orders delivered >= holding threshold.';

    /**
     * Execute the console command.
     */
    public function handle(EscrowLedgerService $escrowService): int
    {
        $hoursOption = $this->option('hours');
        $hours = ($hoursOption !== null && $hoursOption !== '')
            ? (int) $hoursOption
            : app(StoreConfigurationService::class)->getEscrowHoldingPeriodHours();
        $thresholdTime = Carbon::now()->subHours($hours);

        $deliveredStatus = FulfillmentStatus::where('slug', 'delivered')->first();
        if (! $deliveredStatus) {
            $this->error('Fulfillment status "delivered" not found in database.');

            return self::FAILURE;
        }

        $releasedCount = 0;
        $totalReleasedAmount = 0.0;

        self::releasableParcels($deliveredStatus->id)
            ->chunkById(100, function ($subOrders) use ($escrowService, $thresholdTime, &$releasedCount, &$totalReleasedAmount): void {
                foreach ($subOrders as $subOrder) {
                    if ($subOrder->has_open_return) {
                        $this->warn("Skipped Sub-Order #{$subOrder->sub_order_number}: a return is open or can still be sent to B2Bhaat for review.");

                        continue;
                    }

                    if (self::hasUndeliveredReplacement($subOrder)) {
                        $this->warn("Skipped Sub-Order #{$subOrder->sub_order_number}: its replacement has not been delivered yet.");

                        continue;
                    }

                    if (self::isDueForRelease($subOrder, $thresholdTime)) {
                        $tx = $escrowService->releaseFromEscrow($subOrder);
                        if (! $tx) {
                            $this->warn("Skipped Sub-Order #{$subOrder->sub_order_number}: no escrow hold to release.");

                            continue;
                        }

                        $releasedCount++;
                        $totalReleasedAmount += (float) $tx->amount;

                        $this->info("Released ৳{$tx->amount} for Sub-Order #{$subOrder->sub_order_number} to Seller #{$subOrder->seller_id}");
                    }
                }
            });

        $this->info("Escrow release cycle completed: {$releasedCount} package(s) processed. Total released: ৳".number_format($totalReleasedAmount, 2));

        return self::SUCCESS;
    }

    /**
     * 4.1: only parcels that can still release money (a hold, no release, no refund), with just the delivery log each
     * one needs. The old version loaded every delivered parcel ever, every hour.
     *
     * @return Builder<SubOrder>
     */
    public static function releasableParcels(int $deliveredStatusId): Builder
    {
        $holdTypes = [WalletTransaction::TYPE_ESCROW_HOLD, WalletTransaction::TYPE_ESCROW_HOLD_ADJUSTMENT];
        $doneTypes = [WalletTransaction::TYPE_ESCROW_RELEASE, WalletTransaction::TYPE_ESCROW_REFUND];
        $walletRows = fn (array $types) => fn ($query) => $query->select(DB::raw(1))
            ->from('wallet_transactions')
            ->whereColumn('wallet_transactions.sub_order_id', 'sub_orders.id')
            ->whereIn('wallet_transactions.transaction_type', $types);

        return SubOrder::query()
            ->where('fulfillment_status_id', $deliveredStatusId)
            ->whereExists($walletRows($holdTypes))
            ->whereNotExists($walletRows($doneTypes))
            // 3.4: a return waiting for the seller or an admin, or a rejection the buyer can still escalate, keeps the money on hold
            ->withExists(['returnRequests as has_open_return' => fn ($query) => $query->where(fn ($open) => $open
                ->whereIn('status', ReturnRequest::OPEN_STATUSES)
                ->orWhere(fn ($rejected) => $rejected
                    ->where('status', ReturnRequest::STATUS_REJECTED)
                    ->whereNull('escalated_at')
                    ->where('resolved_at', '>', now()->subHours(ReturnRequest::escalationWindowHours()))))])
            ->with([
                // The first delivered entry after any admin reopening is the delivery; later notes must not restart the clock
                'trackingLogs' => fn ($query) => $query->where(fn ($logs) => $logs->where('fulfillment_status_id', $deliveredStatusId)->orWhereIn('title', SubOrder::DELIVERY_CLOCK_RESET_LOG_TITLES))->reorder('logged_at', 'asc')->orderBy('id'),
                'replacements.fulfillmentStatus',
                'replacements.trackingLogs' => fn ($query) => $query->where(fn ($logs) => $logs->where('fulfillment_status_id', $deliveredStatusId)->orWhereIn('title', SubOrder::DELIVERY_CLOCK_RESET_LOG_TITLES))->reorder('logged_at', 'asc')->orderBy('id'),
            ]);
    }

    /**
     * Whether a parcel from releasableParcels() may release now: no open return, every replacement delivered, and
     * delivered at or before the threshold.
     */
    public static function isDueForRelease(SubOrder $subOrder, Carbon $threshold): bool
    {
        return ! $subOrder->has_open_return
            && ! self::hasUndeliveredReplacement($subOrder)
            && self::deliveredAt($subOrder)->lte($threshold);
    }

    /** When the release clock started: the first delivery, or the latest replacement's delivery if that came later. */
    public static function deliveredAt(SubOrder $subOrder): Carbon
    {
        $deliveredStatusId = (int) FulfillmentStatus::where('slug', 'delivered')->value('id');
        $deliveredAt = SubOrder::deliveryLoggedAt($subOrder->trackingLogs, $deliveredStatusId) ?? $subOrder->updated_at;

        foreach ($subOrder->replacements as $replacement) {
            $replacementDeliveredAt = SubOrder::deliveryLoggedAt($replacement->trackingLogs, $deliveredStatusId) ?? $replacement->updated_at;
            if ($replacementDeliveredAt->gt($deliveredAt)) {
                $deliveredAt = $replacementDeliveredAt;
            }
        }

        return $deliveredAt;
    }

    /** WA-ORD-03: a free replacement must reach the buyer first, and the buyer gets the usual window to check it. */
    private static function hasUndeliveredReplacement(SubOrder $subOrder): bool
    {
        return $subOrder->replacements->contains(fn (SubOrder $replacement): bool => $replacement->fulfillmentStatus?->slug !== 'delivered');
    }
}
