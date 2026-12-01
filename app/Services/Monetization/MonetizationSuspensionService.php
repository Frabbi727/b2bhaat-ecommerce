<?php

declare(strict_types=1);

namespace App\Services\Monetization;

use App\Models\Product;
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerSubscription;
use App\Models\SellerSuspensionEvent;
use App\Models\User;
use App\Services\Sellers\SellerNoteRecorder;
use App\Services\Settings\StoreConfigurationService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

class MonetizationSuspensionService
{
    public function __construct(
        protected MonetizationEngineService $monetizationEngine,
        protected StoreConfigurationService $config,
        protected SellerNoteRecorder $noteRecorder,
    ) {}

    /**
     * Suspend a seller's selling privileges, snapshot active products, and hide them from the storefront.
     *
     * @throws DomainException when the seller is already suspended: a second suspension would snapshot no active
     *                         products, and restoring from it would bring nothing back
     */
    public function suspendSeller(User $seller, string $reason, ?User $actor = null): SellerSuspensionEvent
    {
        return DB::transaction(function () use ($seller, $reason, $actor): SellerSuspensionEvent {
            if ($this->isSuspended($seller)) {
                throw new DomainException('This seller is already suspended.');
            }

            $activeProductIds = Product::where('seller_id', $seller->id)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->toArray();

            // 1. Record immutable suspension event snapshot
            $event = SellerSuspensionEvent::create([
                'seller_id' => $seller->id,
                'trigger_type' => $actor ? SellerSuspensionEvent::TRIGGER_ADMIN_MANUAL : SellerSuspensionEvent::TRIGGER_AUTOMATED_BILLING,
                'snapshot_active_product_ids' => $activeProductIds,
                'suspended_at' => now(),
                'reason' => $reason,
                'action_by_user_id' => $actor?->id,
            ]);

            // 2. Mark snapshot products with flag and turn off active
            if (! empty($activeProductIds)) {
                Product::whereIn('id', $activeProductIds)->update(['was_active_before_suspension' => true]);
            }
            Product::where('seller_id', $seller->id)->update(['is_active' => false]);

            // 3. Update seller profile monetization status
            $seller->sellerProfile?->update(['monetization_status' => 'suspended']);

            // 4. Update subscription status if exists
            $subscription = $this->monetizationEngine->getActiveSubscription($seller);
            if ($subscription) {
                $subscription->update(['status' => SellerSubscription::STATUS_SUSPENDED]);
            }

            $this->noteRecorder->record($seller->id, SellerAdminNote::KIND_SUSPENDED, "Suspended: {$reason}", $actor);

            return $event;
        });
    }

    /**
     * Whether the seller is suspended now. The store's status decides, not an open suspension event: suspending
     * makes both, restoring clears both, and an old event left open must not stop a later suspension.
     */
    public function isSuspended(User $seller): bool
    {
        return $seller->sellerProfile()->value('monetization_status') === 'suspended';
    }

    /**
     * After a bill is paid, put the store back to normal (MON-1): a store in its grace period returns to
     * active, and a store suspended *for non-payment* gets its products back. Nothing changes while another
     * subscription or COD commission bill is still unpaid, and a suspension an admin imposed is only lifted by an admin.
     */
    public function restoreAfterPayment(User $seller, ?User $actor = null): void
    {
        $status = $seller->sellerProfile()->value('monetization_status');

        if (! in_array($status, ['suspended', 'grace_period'], true)) {
            return;
        }

        $stillOwesSubscription = SellerInvoice::where('seller_id', $seller->id)
            ->where('invoice_type', SellerInvoice::TYPE_SUBSCRIPTION_FEE)
            ->where('status', SellerInvoice::STATUS_UNPAID)
            ->whereHas('subscription', fn ($query) => $query->where('status', '!=', SellerSubscription::STATUS_PAYMENT_DUE))
            ->exists();

        // A COD commission bill unpaid past its due date and grace days keeps the store suspended until it is settled
        $stillOwesCodDeficit = $this->hasOverdueCodDeficitBill($seller);

        if ($stillOwesSubscription || $stillOwesCodDeficit) {
            return;
        }

        if ($status === 'grace_period') {
            $seller->sellerProfile?->update(['monetization_status' => 'active']);

            return;
        }

        $openSuspension = SellerSuspensionEvent::where('seller_id', $seller->id)
            ->whereNull('restored_at')
            ->latest('id')
            ->first();

        if ($openSuspension && $openSuspension->trigger_type !== SellerSuspensionEvent::TRIGGER_AUTOMATED_BILLING) {
            return;
        }

        $this->restoreSeller($seller, $actor);
    }

    /**
     * Safely restore seller products that were previously active and are not blocked by admin moderation.
     *
     * @return array<int> IDs of restored products
     */
    public function restoreSeller(User $seller, ?User $actor = null): array
    {
        return DB::transaction(function () use ($seller, $actor): array {
            $lastEvent = SellerSuspensionEvent::where('seller_id', $seller->id)
                ->whereNull('restored_at')
                ->latest('id')
                ->first();

            $snapshotIds = $lastEvent ? ($lastEvent->snapshot_active_product_ids ?? []) : [];

            // Eligible products: must have been active in snapshot, and NOT blocked by admin moderation
            $eligibleProductsQuery = Product::where('seller_id', $seller->id)
                ->whereIn('id', $snapshotIds)
                ->whereNull('blocked_at');

            // Put the suspended plan back first, so the quota below is that plan's and not the free plan's (MON-3)
            $suspendedSub = SellerSubscription::where('seller_id', $seller->id)
                ->where('status', SellerSubscription::STATUS_SUSPENDED)
                ->latest('id')
                ->first();

            if ($suspendedSub) {
                $suspendedSub->update(['status' => SellerSubscription::STATUS_ACTIVE]);
            }

            // Quota limit respect
            $quota = $this->monetizationEngine->getAllowedProductCount($seller);
            if ($quota !== null) {
                $eligibleProductsQuery->limit($quota);
            }

            $productsToRestore = $eligibleProductsQuery->pluck('id')->map(fn ($id) => (int) $id)->toArray();

            // 1. Activate eligible products
            if (! empty($productsToRestore)) {
                Product::whereIn('id', $productsToRestore)->update([
                    'is_active' => true,
                    'was_active_before_suspension' => false,
                ]);
            }

            // 2. Clean flags on remaining products
            Product::where('seller_id', $seller->id)->update(['was_active_before_suspension' => false]);

            // 3. Update seller profile monetization status
            $seller->sellerProfile?->update(['monetization_status' => 'active']);

            // 5. Update event audit log
            if ($lastEvent) {
                $lastEvent->update([
                    'restored_at' => now(),
                    'restored_product_ids' => $productsToRestore,
                ]);
            }

            $this->noteRecorder->record(
                $seller->id,
                SellerAdminNote::KIND_RESTORED,
                'Restored. '.count($productsToRestore).' products reactivated.',
                $actor,
            );

            return $productsToRestore;
        });
    }

    /**
     * Give a seller in a grace period more days before suspension, counted from the later of today and the current
     * grace end, and note it in their history.
     *
     * @throws DomainException when the seller has no active subscription or the days are outside 1 to 30
     */
    public function extendGrace(User $seller, int $days, ?User $actor = null): CarbonInterface
    {
        if ($days < 1 || $days > 30) {
            throw new DomainException('Choose between 1 and 30 extra grace days.');
        }

        return DB::transaction(function () use ($seller, $days, $actor): CarbonInterface {
            $subscription = $seller->activeSellerSubscription()->lockForUpdate()->first();

            if (! $subscription) {
                throw new DomainException('This seller has no active subscription to extend.');
            }

            // An expired grace extends from today, not from the day it ended
            $graceEndsAt = $subscription->grace_period_ends_at;
            $endsAt = ($graceEndsAt !== null && $graceEndsAt->isFuture() ? $graceEndsAt->copy() : now())->addDays($days);

            $subscription->update([
                'grace_period_ends_at' => $endsAt,
                'status' => SellerSubscription::STATUS_GRACE_PERIOD,
            ]);
            $seller->sellerProfile?->update(['monetization_status' => 'grace_period']);

            $this->noteRecorder->record(
                $seller->id,
                SellerAdminNote::KIND_GRACE_EXTENDED,
                "Grace extended by {$days} days, now ends ".$endsAt->timezone(config('app.display_timezone'))->format('d M Y'),
                $actor,
            );

            return $endsAt;
        });
    }

    /**
     * Whether the seller has a COD commission bill still unpaid more than the grace days after its Dhaka due date:
     * the bills that suspend a store (CodDeficitBillingService).
     */
    public function hasOverdueCodDeficitBill(User $seller): bool
    {
        return SellerInvoice::where('seller_id', $seller->id)
            ->where('invoice_type', SellerInvoice::TYPE_COD_COMMISSION_DEFICIT)
            ->where('status', SellerInvoice::STATUS_UNPAID)
            ->whereDate('due_date', '<', $this->lastAllowedCodDeficitDueDate())
            ->exists();
    }

    /**
     * A COD commission bill due before this Dhaka date is overdue past its grace days.
     */
    public function lastAllowedCodDeficitDueDate(): string
    {
        return now()->timezone(config('app.display_timezone'))->startOfDay()
            ->subDays($this->config->getMonetizationGracePeriodDays())
            ->toDateString();
    }
}
