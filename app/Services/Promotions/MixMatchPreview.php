<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Enums\MixMatchApprovalStatus;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\User;
use Carbon\Carbon;
use Throwable;

/**
 * Builds plain-English status summaries and detailed taka (৳) pricing previews for Mix & Match offers,
 * shared by the seller form, seller view, and admin review view.
 */
class MixMatchPreview
{
    public const PREVIEW_LIMIT = 8;

    public function __construct(
        private MixMatchOfferService $offerService,
        private MixMatchPricing $pricing,
    ) {}

    /**
     * Build preview data from live Filament form state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function fromForm(int $sellerId, array $data): array
    {
        $scope = (string) ($data['scope'] ?? '');
        $isCategory = $scope === MixMatchOffer::SCOPE_CATEGORY;
        $categoryId = $isCategory && filled($data['category_id'] ?? null) ? (int) $data['category_id'] : null;
        $productIds = array_values(array_map('intval', (array) ($isCategory ? ($data['excluded_product_ids'] ?? []) : ($data['included_product_ids'] ?? []))));

        $rawTiers = collect((array) ($data['tiers'] ?? []))
            ->filter(fn ($tier): bool => is_array($tier) && is_numeric($tier['min_quantity'] ?? null) && is_numeric($tier['discount_percent'] ?? null))
            ->map(fn (array $tier): array => [
                'min_quantity' => (int) $tier['min_quantity'],
                'discount_percent' => (float) $tier['discount_percent'],
            ])
            ->values()
            ->all();

        $categoryName = $categoryId !== null
            ? (Category::query()->whereKey($categoryId)->value('name') ?? 'Selected category')
            : null;

        return $this->build(
            sellerId: $sellerId,
            name: filled($data['name'] ?? null) ? (string) $data['name'] : 'Untitled offer',
            description: filled($data['description'] ?? null) ? (string) $data['description'] : null,
            scope: $scope,
            categoryId: $categoryId,
            categoryName: $categoryName,
            productIds: $productIds,
            rawTiers: $rawTiers,
            startsAt: $this->parseDate($data['starts_at'] ?? null),
            endsAt: $this->parseDate($data['ends_at'] ?? null),
            isActive: (bool) ($data['is_active'] ?? true),
        );
    }

    /**
     * Build preview data from a saved MixMatchOffer record.
     *
     * @return array<string, mixed>
     */
    public function fromRecord(MixMatchOffer $offer): array
    {
        $offer->loadMissing(['tiers', 'productRules', 'category']);

        $isCategory = $offer->scope === MixMatchOffer::SCOPE_CATEGORY;
        $mode = $isCategory ? MixMatchOfferProduct::MODE_EXCLUDE : MixMatchOfferProduct::MODE_INCLUDE;
        $productIds = $offer->productRules
            ->where('mode', $mode)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $rawTiers = $offer->tiers
            ->map(fn ($tier): array => [
                'min_quantity' => (int) $tier->min_quantity,
                'discount_percent' => (float) $tier->discount_percent,
            ])
            ->values()
            ->all();

        return $this->build(
            sellerId: (int) $offer->seller_id,
            name: $offer->name,
            description: $offer->description,
            scope: (string) $offer->scope,
            categoryId: $offer->category_id !== null ? (int) $offer->category_id : null,
            categoryName: $offer->category?->name,
            productIds: $productIds,
            rawTiers: $rawTiers,
            startsAt: $offer->starts_at,
            endsAt: $offer->ends_at,
            isActive: (bool) $offer->is_active,
        );
    }

    /**
     * Status banner summary for the seller's Edit and View pages.
     *
     * @return array{tone: string, icon: string, heading: string, body: string, status: string, statusColor: string, points: array<string, string>}
     */
    public function sellerBannerSummary(MixMatchOffer $offer): array
    {
        $status = self::statusLabel($offer);
        $statusColor = self::statusColor($status);
        $starts = $offer->starts_at?->format('d M Y, g:i A') ?? '—';
        $ends = $offer->ends_at?->format('d M Y, g:i A') ?? 'Until you switch it off';

        return match ($status) {
            'Live' => [
                'tone' => 'success',
                'icon' => 'heroicon-o-check-badge',
                'heading' => 'Live on B2B Haat',
                'body' => 'Buyers are getting this discount right now. Switching "Offer is on" off pauses it immediately. Changing products, discount steps, or dates sends it back for review.',
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Schedule' => "{$starts} → {$ends}",
                    'Next step' => 'Watch performance or pause anytime.',
                ],
            ],
            'Pending' => [
                'tone' => 'warning',
                'icon' => 'heroicon-o-clock',
                'heading' => 'Waiting for review',
                'body' => 'Our team checks every Mix & Match offer before buyers see it. You can still update the details while it is waiting.',
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Planned schedule' => "{$starts} → {$ends}",
                    'Next step' => 'Wait for approval — we will notify you.',
                ],
            ],
            'Rejected' => [
                'tone' => 'danger',
                'icon' => 'heroicon-o-x-circle',
                'heading' => 'Not approved',
                'body' => filled($offer->rejection_reason)
                    ? 'Reason: '.$offer->rejection_reason
                    : 'Our team did not approve this offer.',
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Next step' => 'Adjust the discount steps or products and save to send it for review again.',
                ],
            ],
            'Suspended' => [
                'tone' => 'danger',
                'icon' => 'heroicon-o-pause-circle',
                'heading' => 'Suspended by admin',
                'body' => filled($offer->suspension_reason)
                    ? 'Reason: '.$offer->suspension_reason
                    : 'Buyers cannot use this offer while it is suspended.',
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Next step' => 'Contact B2B Haat support if you need help.',
                ],
            ],
            'Scheduled' => [
                'tone' => 'info',
                'icon' => 'heroicon-o-calendar',
                'heading' => 'Approved and scheduled',
                'body' => "This offer is approved and will start automatically on {$starts}.",
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Schedule' => "{$starts} → {$ends}",
                ],
            ],
            'Ended' => [
                'tone' => 'primary',
                'icon' => 'heroicon-o-flag',
                'heading' => 'Offer ended',
                'body' => "This offer finished on {$ends}. Extend the end date and save if you want to run it again.",
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Ran' => "{$starts} → {$ends}",
                ],
            ],
            default => [
                'tone' => 'primary',
                'icon' => 'heroicon-o-pause',
                'heading' => 'Approved, switched off',
                'body' => 'This offer is approved, but "Offer is on" is switched off so buyers do not see it.',
                'status' => $status,
                'statusColor' => $statusColor,
                'points' => [
                    'Next step' => 'Turn "Offer is on" back on when you want it live.',
                ],
            ],
        };
    }

    /**
     * Status banner summary for the admin's View / Review page.
     *
     * @return array{tone: string, icon: string, heading: string, body: string, status: string, statusColor: string, points: array<string, string>}
     */
    public function adminBannerSummary(MixMatchOffer $offer): array
    {
        $offer->loadMissing(['seller.sellerProfile', 'tiers']);
        $status = self::statusLabel($offer);
        $statusColor = self::statusColor($status);
        $sellerName = $offer->seller?->sellerProfile?->store_name ?? $offer->seller?->name ?? 'Unknown seller';
        $starts = $offer->starts_at?->format('d M Y, g:i A') ?? '—';
        $ends = $offer->ends_at?->format('d M Y, g:i A') ?? 'No end date';
        $tiersSummary = $offer->tiers
            ->map(fn ($tier): string => (int) $tier->min_quantity.'+ '.MixMatchPricing::formatPercent((float) $tier->discount_percent).'%')
            ->implode(' · ');

        $reviewedText = $offer->reviewed_at === null
            ? 'Not reviewed yet'
            : $offer->reviewed_at->format('d M Y, g:i A').' by '.(User::query()->whereKey($offer->reviewed_by)->value('name') ?? 'an admin');

        $tone = match ($status) {
            'Live' => 'success',
            'Pending' => 'warning',
            'Rejected', 'Suspended' => 'danger',
            'Scheduled' => 'info',
            default => 'primary',
        };

        $icon = match ($status) {
            'Live' => 'heroicon-o-check-badge',
            'Pending' => 'heroicon-o-clock',
            'Rejected' => 'heroicon-o-x-circle',
            'Suspended' => 'heroicon-o-pause-circle',
            'Scheduled' => 'heroicon-o-calendar',
            default => 'heroicon-o-information-circle',
        };

        $body = match ($status) {
            'Pending' => "Submitted by {$sellerName}. Check the discount steps and product prices below before approving.",
            'Rejected' => filled($offer->rejection_reason) ? 'Rejection reason: '.$offer->rejection_reason : "Rejected offer from {$sellerName}.",
            'Suspended' => filled($offer->suspension_reason) ? 'Suspension reason: '.$offer->suspension_reason : "Suspended offer from {$sellerName}.",
            'Live' => "Live offer from {$sellerName}. Buyers are receiving these discounts now.",
            default => "Offer from {$sellerName}. Seller switch is ".($offer->is_active ? 'On' : 'Off').'.',
        };

        return [
            'tone' => $tone,
            'icon' => $icon,
            'heading' => "{$offer->name} — {$status}",
            'body' => $body,
            'status' => $status,
            'statusColor' => $statusColor,
            'points' => [
                'Seller' => $sellerName,
                'Discount steps' => $tiersSummary !== '' ? $tiersSummary : '—',
                'Schedule' => "{$starts} → {$ends}",
                'Reviewed' => $reviewedText,
                'Seller switch' => $offer->is_active ? 'On' : 'Off',
            ],
        ];
    }

    public static function statusLabel(MixMatchOffer $offer): string
    {
        if ($offer->approval_status === MixMatchApprovalStatus::Pending) {
            return 'Pending';
        }

        if ($offer->approval_status === MixMatchApprovalStatus::Rejected) {
            return 'Rejected';
        }

        if ($offer->suspended_at !== null) {
            return 'Suspended';
        }

        if ($offer->ends_at !== null && $offer->ends_at->lte(now())) {
            return 'Ended';
        }

        if (! $offer->is_active) {
            return 'Approved';
        }

        return $offer->starts_at !== null && $offer->starts_at->gt(now()) ? 'Scheduled' : 'Live';
    }

    public static function statusColor(string $label): string
    {
        return match ($label) {
            'Live' => 'success',
            'Pending' => 'warning',
            'Rejected', 'Suspended' => 'danger',
            'Scheduled' => 'info',
            default => 'gray',
        };
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<array{min_quantity: int, discount_percent: float}>  $rawTiers
     * @return array<string, mixed>
     */
    private function build(
        int $sellerId,
        string $name,
        ?string $description,
        string $scope,
        ?int $categoryId,
        ?string $categoryName,
        array $productIds,
        array $rawTiers,
        ?Carbon $startsAt,
        ?Carbon $endsAt,
        bool $isActive,
    ): array {
        $isCategory = $scope === MixMatchOffer::SCOPE_CATEGORY;
        $hasScope = in_array($scope, [MixMatchOffer::SCOPE_CATEGORY, MixMatchOffer::SCOPE_PRODUCTS], true)
            && (($isCategory && $categoryId !== null) || (! $isCategory && $productIds !== []));

        // Sort tiers by quantity ascending so the preview is always easy to scan
        usort($rawTiers, fn (array $a, array $b): int => $a['min_quantity'] <=> $b['min_quantity']);

        $tierWarning = $this->detectTierWarning($rawTiers);
        $tiers = $this->formatTiers($rawTiers);

        $scheduleWarning = ($startsAt !== null && $endsAt !== null && $endsAt->lte($startsAt))
            ? 'End date must be after start date.'
            : null;

        $scopeLabel = match (true) {
            ! $hasScope => 'Not chosen yet',
            $isCategory => 'Category: '.($categoryName ?? 'Selected category').(count($productIds) > 0 ? ' ('.count($productIds).' excluded)' : ''),
            default => count($productIds).' chosen '.(count($productIds) === 1 ? 'product' : 'products'),
        };

        $eligibleCount = 0;
        $hiddenCount = 0;
        $products = [];

        if ($hasScope) {
            $baseQuery = $this->offerService->eligibleProducts($sellerId, $scope, $categoryId, $productIds);
            $matchingCount = (clone $baseQuery)->count();
            $sellableQuery = (clone $baseQuery)->sellable();
            $eligibleCount = (clone $sellableQuery)->count();
            $hiddenCount = max(0, $matchingCount - $eligibleCount);

            $records = $sellableQuery
                ->with(['primaryImage', 'unit', 'salesChannel', 'retailPrice', 'wholesalePrice'])
                ->orderBy('title')
                ->limit(self::PREVIEW_LIMIT)
                ->get();

            $products = $records->map(fn (Product $product): array => $this->formatProduct($product, $tiers))->all();
        }

        return [
            'name' => $name,
            'description' => $description,
            'hasScope' => $hasScope,
            'hasTiers' => $tiers !== [],
            'scopeLabel' => $scopeLabel,
            'isActive' => $isActive,
            'startsAt' => $startsAt?->format('d M Y, g:i A') ?? 'Not set',
            'endsAt' => $endsAt?->format('d M Y, g:i A') ?? 'Runs until switched off',
            'timingNote' => $this->timingNote($startsAt, $endsAt, $isActive),
            'scheduleWarning' => $scheduleWarning,
            'tierWarning' => $tierWarning,
            'tiers' => $tiers,
            'eligibleCount' => $eligibleCount,
            'hiddenCount' => $hiddenCount,
            'products' => $products,
            'previewLimit' => self::PREVIEW_LIMIT,
        ];
    }

    /**
     * @param  list<array{min_quantity: int, discount_percent: float}>  $sortedTiers
     * @return list<array{min_quantity: int, discount_percent: float, percent_label: string, range_label: string}>
     */
    private function formatTiers(array $sortedTiers): array
    {
        $count = count($sortedTiers);
        $formatted = [];

        foreach ($sortedTiers as $index => $tier) {
            $min = $tier['min_quantity'];
            $nextMin = $sortedTiers[$index + 1]['min_quantity'] ?? null;

            if ($nextMin !== null && $nextMin > $min + 1) {
                $rangeLabel = $min.'–'.($nextMin - 1).' pcs';
            } elseif ($nextMin !== null && $nextMin === $min + 1) {
                $rangeLabel = $min.' pcs';
            } else {
                $rangeLabel = $min.'+ pcs';
            }

            $formatted[] = [
                'min_quantity' => $min,
                'discount_percent' => $tier['discount_percent'],
                'percent_label' => MixMatchPricing::formatPercent($tier['discount_percent']).'%',
                'range_label' => $rangeLabel,
            ];
        }

        return $formatted;
    }

    /**
     * @param  list<array{min_quantity: int, discount_percent: float}>  $sortedTiers
     */
    private function detectTierWarning(array $sortedTiers): ?string
    {
        $prevQty = null;
        $prevPct = null;

        foreach ($sortedTiers as $tier) {
            if ($tier['min_quantity'] < 1) {
                return 'Minimum quantity must be at least 1 pc.';
            }

            if ($tier['discount_percent'] <= 0 || $tier['discount_percent'] > MixMatchOfferService::MAX_PERCENT) {
                return 'Discount must be between 0.01% and '.MixMatchOfferService::MAX_PERCENT.'%.';
            }

            if ($prevQty !== null && ($tier['min_quantity'] <= $prevQty || $tier['discount_percent'] <= $prevPct)) {
                return 'Each step needs both a higher quantity and a higher discount % than the step before it.';
            }

            $prevQty = $tier['min_quantity'];
            $prevPct = $tier['discount_percent'];
        }

        return null;
    }

    /**
     * @param  list<array{min_quantity: int, discount_percent: float, percent_label: string, range_label: string}>  $tiers
     * @return array<string, mixed>
     */
    private function formatProduct(Product $product, array $tiers): array
    {
        $basePrice = (float) ($product->retailPrice?->unit_price ?? $product->wholesalePrice?->unit_price ?? $product->regular_price ?? 0);
        $channelSlug = $product->salesChannel?->slug;

        $channelLabel = match ($channelSlug) {
            SalesChannel::WHOLESALE => 'Wholesale',
            SalesChannel::BOTH => 'Retail & Wholesale',
            default => 'Retail',
        };

        $tierPrices = [];
        foreach ($tiers as $tier) {
            $minQty = $tier['min_quantity'];
            $unitPrice = $this->pricing->discountedPrice($basePrice, $tier['discount_percent']);
            $savedPerUnit = round($basePrice - $unitPrice, 2);
            $bundleRegular = round($basePrice * $minQty, 2);
            $bundleTotal = round($unitPrice * $minQty, 2);
            $bundleSaved = round($bundleRegular - $bundleTotal, 2);

            $tierPrices[] = [
                'min_quantity' => $minQty,
                'percent_label' => $tier['percent_label'],
                'range_label' => $tier['range_label'],
                'unit_price' => $unitPrice,
                'saved_per_unit' => $savedPerUnit,
                'bundle_regular' => $bundleRegular,
                'bundle_total' => $bundleTotal,
                'bundle_saved' => $bundleSaved,
            ];
        }

        return [
            'id' => $product->id,
            'title' => $product->title,
            'image_url' => $product->primaryImage?->public_url,
            'unit_symbol' => $product->unit?->symbol ?? 'pc',
            'channel_label' => $channelLabel,
            'base_price' => $basePrice,
            'tier_prices' => $tierPrices,
        ];
    }

    private function timingNote(?Carbon $startsAt, ?Carbon $endsAt, bool $isActive): string
    {
        if (! $isActive) {
            return 'Switched off — buyers will not see this until you turn it on';
        }

        if ($startsAt === null) {
            return 'Pick a start date and time';
        }

        $now = now();

        if ($endsAt !== null && $endsAt->lte($now)) {
            return 'Ended '.$endsAt->diffForHumans();
        }

        if ($startsAt->gt($now)) {
            return 'Scheduled to start '.$startsAt->diffForHumans();
        }

        return $endsAt !== null
            ? 'Active window · ends '.$endsAt->diffForHumans()
            : 'Active window · no end date';
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
