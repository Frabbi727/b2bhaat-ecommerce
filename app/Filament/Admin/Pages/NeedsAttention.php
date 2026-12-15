<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\CourierParcels\CourierParcelResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Refunds\RefundResource;
use App\Filament\Admin\Resources\SelfDeliveries\SelfDeliveryResource;
use App\Models\Order;
use App\Services\Orders\OrderStatusReconciler;
use App\Services\Support\NeedsAttentionService;
use BackedEnum;
use Carbon\CarbonInterval;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class NeedsAttention extends Page
{
    public const BADGE_CACHE_KEY = 'needs-attention:badge';

    public const FAILED_JOBS_SHOWN = 50;

    protected static ?string $slug = 'needs-attention';

    protected static ?string $title = 'Needs Attention';

    protected static ?int $navigationSort = 0;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected string $view = 'filament.admin.pages.needs-attention';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && in_array($user->role?->slug, ['super_admin', 'admin'], true));
    }

    /**
     * Cached for five minutes: counting runs every check, so it must not run on every admin request.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = Cache::remember(self::BADGE_CACHE_KEY, 300, function (): int {
            $service = app(NeedsAttentionService::class);

            return $service->count() + count(self::failingSystemChecks($service));
        });

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    /**
     * @return list<string>
     */
    private static function failingSystemChecks(NeedsAttentionService $service): array
    {
        return array_keys(array_filter([
            'scheduler' => $service->schedulerSilentFor() !== null,
            'queue' => $service->oldestQueuedJobAge() !== null,
            'failed_jobs' => $service->failedJobs(1)->isNotEmpty(),
        ]));
    }

    public function fixStatus(int $orderId): void
    {
        try {
            DB::transaction(fn () => app(OrderStatusReconciler::class)->reconcile(Order::findOrFail($orderId)));
        } catch (ModelNotFoundException) {
            Notification::make()->title('Status not re-synced')->body('That order no longer exists.')->danger()->send();

            return;
        } catch (DomainException $exception) {
            Notification::make()->title('Status not re-synced')->body($exception->getMessage())->danger()->send();

            return;
        }

        Cache::forget(self::BADGE_CACHE_KEY);
        Notification::make()->title('Order status re-synced')->success()->send();
    }

    public function retryJob(string $uuid): void
    {
        try {
            app(NeedsAttentionService::class)->retryFailedJob($uuid);
        } catch (DomainException $exception) {
            Notification::make()->title('Job not retried')->body($exception->getMessage())->danger()->send();

            return;
        }

        Cache::forget(self::BADGE_CACHE_KEY);
        Notification::make()->title('Job queued again')->success()->send();
    }

    public function forgetJob(string $uuid): void
    {
        try {
            app(NeedsAttentionService::class)->forgetFailedJob($uuid);
        } catch (DomainException $exception) {
            Notification::make()->title('Job not forgotten')->body($exception->getMessage())->danger()->send();

            return;
        }

        Cache::forget(self::BADGE_CACHE_KEY);
        Notification::make()->title('Failed job forgotten')->success()->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $service = app(NeedsAttentionService::class);

        $schedulerSilentFor = $service->schedulerSilentFor();
        $queueStalledFor = $service->oldestQueuedJobAge();
        $failedJobs = $service->failedJobs(self::FAILED_JOBS_SHOWN);
        $stuckItems = $service->stuckItems()->map(function (array $item): array {
            $item['url'] = $this->actionUrl($item['action'], $item['order_id']);

            return $item;
        });

        return [
            'stuckItems' => $stuckItems,
            'schedulerMessage' => $schedulerSilentFor === null ? null : $this->schedulerMessage($schedulerSilentFor),
            'queueStalled' => $queueStalledFor !== null,
            'failedJobs' => $failedJobs,
            'isAllClear' => $stuckItems->isEmpty() && $schedulerSilentFor === null && $queueStalledFor === null && $failedJobs->isEmpty(),
        ];
    }

    private function schedulerMessage(CarbonInterval $silentFor): string
    {
        if ($silentFor->totalDays >= 999) {
            return 'Scheduler has never run: check the cron job on the host.';
        }

        return "Scheduler hasn't run for ".$silentFor->forHumans(short: false, parts: 1).': check the cron job on the host.';
    }

    private function actionUrl(string $action, int $orderId): ?string
    {
        return match ($action) {
            'open_order' => OrderResource::getUrl('view', ['record' => $orderId]),
            'open_courier' => CourierParcelResource::getUrl('index', ['filters' => ['recall_requested' => ['isActive' => true]]]),
            'open_self_delivery' => SelfDeliveryResource::getUrl('index', ['filters' => ['recall_requested' => ['isActive' => true]]]),
            'open_refunds' => RefundResource::getUrl('index'),
            default => null,
        };
    }
}
