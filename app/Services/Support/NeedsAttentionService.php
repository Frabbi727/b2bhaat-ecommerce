<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Console\Commands\AlertUnshippedParcelsCommand;
use App\Console\Commands\ExpireUnverifiedPaymentsCommand;
use App\Console\Commands\ReleaseDeliveredEscrowCommand;
use App\Jobs\SendSmsJob;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Refund;
use App\Models\SubOrder;
use App\Services\Orders\OrderStatusReconciler;
use App\Services\Settings\StoreConfigurationService;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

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

    /** Cache key the scheduler heartbeat (routes/console.php) writes every minute. */
    public const HEARTBEAT_KEY = 'scheduler:last-run';

    /** Minutes the scheduler may stay silent, or the oldest queued job may wait, before it is flagged. */
    public const STALE_MINUTES = 10;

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
     * How long the scheduler has been silent, or null while it is healthy. A heartbeat that was never written counts as
     * silent for 999 days.
     */
    public function schedulerSilentFor(): ?CarbonInterval
    {
        $lastRun = Cache::get(self::HEARTBEAT_KEY);

        if (! is_string($lastRun)) {
            return CarbonInterval::days(999);
        }

        try {
            $since = Carbon::parse($lastRun);
        } catch (Throwable) {
            return CarbonInterval::days(999);
        }

        return $since->lte(now()->subMinutes(self::STALE_MINUTES))
            ? CarbonInterval::seconds((int) $since->diffInSeconds(now()))->cascade()
            : null;
    }

    /**
     * Age of the oldest waiting job, or null when the queue is empty or moving.
     */
    public function oldestQueuedJobAge(): ?CarbonInterval
    {
        $oldest = DB::table('jobs')->min('created_at');

        if ($oldest === null) {
            return null;
        }

        $since = Carbon::createFromTimestamp((int) $oldest);

        return $since->lte(now()->subMinutes(self::STALE_MINUTES))
            ? CarbonInterval::seconds((int) $since->diffInSeconds(now()))->cascade()
            : null;
    }

    /**
     * @return Collection<int, array{uuid: string, job: string, failed_at: Carbon, error: string, retryable: bool}>
     */
    public function failedJobs(?int $limit = null): Collection
    {
        return DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get(['uuid', 'payload', 'exception', 'failed_at'])
            ->map(function (object $row): array {
                $payload = json_decode((string) $row->payload, true);
                $payload = is_array($payload) ? $payload : null;

                return [
                    'uuid' => $row->uuid,
                    'job' => is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'Unreadable job',
                    'failed_at' => Carbon::parse($row->failed_at),
                    'error' => strtok((string) $row->exception, "\n") ?: 'Unknown error',
                    'retryable' => $payload !== null && $this->isRetryable($payload),
                ];
            });
    }

    /**
     * @throws DomainException when the job is unknown or must not be replayed.
     */
    public function retryFailedJob(string $uuid): void
    {
        $failed = $this->failedJobs()->firstWhere('uuid', $uuid);

        if ($failed === null) {
            throw new DomainException('That failed job no longer exists.');
        }

        if (! $failed['retryable']) {
            throw new DomainException('This job cannot be retried: a login code would arrive long after it expired.');
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);
    }

    public function forgetFailedJob(string $uuid): void
    {
        Artisan::call('queue:forget', ['id' => $uuid]);
    }

    /**
     * A one-time-password SMS is never replayed, and a payload that cannot be read is not trusted. Only SendSmsJob is
     * unserialized, because the payload comes from the database.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isRetryable(array $payload): bool
    {
        if (($payload['displayName'] ?? null) !== SendSmsJob::class) {
            return true;
        }

        $command = $payload['data']['command'] ?? null;
        if (! is_string($command)) {
            return false;
        }

        try {
            $job = unserialize($command, ['allowed_classes' => [SendSmsJob::class]]);
        } catch (Throwable) {
            return false;
        }

        return $job instanceof SendSmsJob && isset($job->purpose) && ! str_starts_with($job->purpose, 'otp_');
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
