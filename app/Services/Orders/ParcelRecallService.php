<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderTrackingLog;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Sms\OrderNotificationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * An admin recalls a parcel that is already with the courier: the buyer and seller are told it is coming back and the
 * parcel is flagged until it is recorded Returned or Delivered. A recall moves no stock, money or status itself, that
 * all happens through the existing Returned and Delivered paths.
 */
class ParcelRecallService
{
    /**
     * @throws DomainException
     */
    public function request(SubOrder $subOrder, User $admin, string $reason): void
    {
        DB::transaction(function () use ($subOrder, $admin, $reason): void {
            $locked = $this->lockParcel($subOrder);
            $slug = $locked->fulfillmentStatus?->slug;

            if ($locked->hasOpenRecall()) {
                throw new DomainException("Consignment #{$locked->sub_order_number} is already recalled.");
            }
            if (! in_array($slug, SubOrder::RECALLABLE_STATUSES, true)) {
                throw new DomainException("Consignment #{$locked->sub_order_number} is {$slug} and can't be recalled. Only a parcel that is with the courier can be.");
            }

            $locked->update([
                'recall_requested_at' => now(),
                'recall_requested_by_user_id' => $admin->id,
                'recall_reason' => mb_substr($reason, 0, 255),
                'recall_closed_at' => null,
                'recall_outcome' => null,
            ]);

            OrderTrackingLog::create([
                'sub_order_id' => $locked->id,
                'fulfillment_status_id' => $locked->fulfillment_status_id,
                'title' => 'Recall requested by B2Bhaat',
                'description' => "B2Bhaat asked for this parcel to be sent back to the seller: {$reason}",
                'hub_location' => 'B2Bhaat Support',
                'logged_at' => now(),
            ]);

            $this->tellAfterCommit($locked, $reason);
        });
    }

    /**
     * The parcel isn't coming back after all: close the recall with nothing else changed.
     *
     * @throws DomainException
     */
    public function withdraw(SubOrder $subOrder, User $admin, string $reason): void
    {
        DB::transaction(function () use ($subOrder, $reason): void {
            $locked = $this->lockParcel($subOrder);

            if (! $locked->hasOpenRecall()) {
                throw new DomainException("Consignment #{$locked->sub_order_number} has no open recall.");
            }

            $this->closeIfOpen($locked, SubOrder::RECALL_WITHDRAWN);

            OrderTrackingLog::create([
                'sub_order_id' => $locked->id,
                'fulfillment_status_id' => $locked->fulfillment_status_id,
                'title' => 'Recall withdrawn by B2Bhaat',
                'description' => "The recall was withdrawn: {$reason}",
                'hub_location' => 'B2Bhaat Support',
                'logged_at' => now(),
            ]);
        });
    }

    /**
     * Close the open recall with its outcome. The caller already holds the parcel lock inside a transaction.
     *
     * @param  string  $outcome  one of the SubOrder::RECALL_* outcomes
     */
    public function closeIfOpen(SubOrder $lockedSubOrder, string $outcome): void
    {
        if (! $lockedSubOrder->hasOpenRecall()) {
            return;
        }

        $lockedSubOrder->update([
            'recall_closed_at' => now(),
            'recall_outcome' => $outcome,
        ]);
    }

    /**
     * Order before parcel, as everywhere else, so two admins can't deadlock; the checks run on the locked row.
     */
    private function lockParcel(SubOrder $subOrder): SubOrder
    {
        Order::whereKey($subOrder->parent_order_id)->lockForUpdate()->first();

        return SubOrder::whereKey($subOrder->getKey())->lockForUpdate()->with('fulfillmentStatus')->firstOrFail();
    }

    private function tellAfterCommit(SubOrder $subOrder, string $reason): void
    {
        DB::afterCommit(function () use ($subOrder, $reason): void {
            try {
                $notifications = app(OrderNotificationService::class);
                $store = $subOrder->seller?->sellerProfile?->store_name ?? 'the seller';

                $order = $subOrder->order()->first();
                if ($order) {
                    $notifications->sendOrderStatusUpdate($order, "your parcel from {$store} was cancelled by B2Bhaat ({$reason}) and is being returned to the seller");
                }
                $notifications->sendParcelRecallToSeller($subOrder);
            } catch (\Throwable $exception) {
                Log::warning('Parcel recall SMS not sent: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
            }
        });
    }
}
